<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZugferdPdfParser.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Parsers;

use CommonToolkit\Helper\FileSystem\File;
use ERechnungToolkit\Entities\Document;
use ERechnungToolkit\Exceptions\{MalformedXmlException, UnsupportedCodeException, UnsupportedFormatException};
use ERRORToolkit\Traits\ErrorLog;
use RuntimeException;
use Throwable;

/**
 * Parser für ZUGFeRD/Factur-X PDF-Rechnungen.
 *
 * Extrahiert die eingebettete XML-Rechnung aus PDF/A-3 Dokumenten
 * und parst sie zu einem E-Rechnung Document.
 *
 * Voraussetzung: daniel-jorg-schuppelius/php-pdf-toolkit muss installiert sein.
 *
 * Beispiel:
 * ```php
 * $parser = new ZugferdPdfParser();
 * $document = $parser->parseFile('/path/to/invoice.pdf');
 * echo $document->getId(); // Rechnungsnummer
 * ```
 */
final class ZugferdPdfParser {
    use ErrorLog;

    /** @var class-string<\PDFToolkit\Readers\ZugferdReader> */
    private const ZUGFERD_READER_CLASS = 'PDFToolkit\\Readers\\ZugferdReader';

    /** @var \PDFToolkit\Readers\ZugferdReader|null */
    private ?object $reader = null;

    /** @var list<string> */
    private array $notices = [];

    /**
     * @param int|null $maxAttachmentBytes Grenze je eingebettetem Anhang, siehe {@see ERechnungParser::__construct()}
     * @param int|null $maxAttachments Grenze der eingebetteten Anhänge
     */
    public function __construct(
        private readonly ?int $maxAttachmentBytes = ERechnungParser::DEFAULT_MAX_ATTACHMENT_BYTES,
        private readonly ?int $maxAttachments = ERechnungParser::DEFAULT_MAX_ATTACHMENTS,
    ) {}

    /**
     * Hinweise des letzten Laufs: die des {@see ERechnungParser::getNotices()}
     * und der Grund, wenn ein nicht abbildbarer Code oder ein fehlendes
     * Rechnungsdatum das Lesen verhindert hat.
     *
     * @return list<string>
     */
    public function getNotices(): array {
        return $this->notices;
    }

    /**
     * Prüft ob das PDF-Toolkit verfügbar ist.
     */
    public function isAvailable(): bool {
        if (!class_exists(self::ZUGFERD_READER_CLASS)) {
            return false;
        }

        try {
            $reader = $this->getReader();
            return $reader->isAvailable();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Prüft ob die PDF-Datei eine ZUGFeRD/Factur-X Rechnung enthält.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @return bool True wenn eine eingebettete Rechnung gefunden wurde
     */
    public function isZugferdPdf(string $pdfPath): bool {
        if (!$this->isAvailable()) {
            return $this->logErrorAndReturn(false, 'ZUGFeRD PDF parsing requires daniel-jorg-schuppelius/php-pdf-toolkit');
        }

        $reader = $this->getReader();
        return $reader->isZugferdPdf($pdfPath);
    }

    /**
     * Parst eine ZUGFeRD/Factur-X PDF und gibt ein Document zurück.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @return Document|null Das geparste Document oder null bei Fehler
     */
    public function parseFile(string $pdfPath): ?Document {
        $this->notices = [];
        $xml = $this->extractXml($pdfPath);

        if ($xml === null) {
            return null;
        }

        return $this->parseXml($xml);
    }

    /**
     * Extrahiert die XML-Rechnung aus der PDF (ohne zu parsen).
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @return string|null XML-Inhalt oder null bei Fehler
     */
    public function extractXml(string $pdfPath): ?string {
        if (!$this->isAvailable()) {
            return $this->logErrorAndReturn(null, 'ZUGFeRD PDF parsing requires daniel-jorg-schuppelius/php-pdf-toolkit. Install with: composer require daniel-jorg-schuppelius/php-pdf-toolkit');
        }

        $reader = $this->getReader();
        $xml = $reader->extractInvoiceXml($pdfPath);

        if ($xml === null) {
            return $this->logErrorAndReturn(null, 'No ZUGFeRD/Factur-X XML found in PDF', ['path' => $pdfPath]);
        }

        $this->logDebug('Extracted ZUGFeRD XML from PDF', [
            'path' => $pdfPath,
            'xmlSize' => strlen($xml),
        ]);

        return $xml;
    }

    /**
     * Prüft PDF-Inhalt aus dem Speicher (Mail-Anhang, Upload, API) auf eine
     * eingebettete Rechnung — die Temp-Datei, die der Reader braucht, bleibt
     * im Toolkit.
     *
     * @param string $pdfContent PDF-Bytes
     * @return bool True wenn eine eingebettete Rechnung gefunden wurde
     */
    public function isZugferdPdfContent(string $pdfContent): bool {
        if ($pdfContent === '' || !$this->isAvailable()) {
            return false;
        }

        return File::withTemp($pdfContent, fn (string $path): bool => $this->getReader()->isZugferdPdf($path), 'zugferd_', 'pdf');
    }

    /**
     * Extrahiert die XML-Rechnung aus PDF-Inhalt im Speicher.
     *
     * @param string $pdfContent PDF-Bytes
     * @return string|null XML-Inhalt oder null bei Fehler
     */
    public function extractXmlFromString(string $pdfContent): ?string {
        if ($pdfContent === '') {
            return $this->logErrorAndReturn(null, 'Empty PDF content');
        }
        if (!$this->isAvailable()) {
            return $this->logErrorAndReturn(null, 'ZUGFeRD PDF parsing requires daniel-jorg-schuppelius/php-pdf-toolkit. Install with: composer require daniel-jorg-schuppelius/php-pdf-toolkit');
        }

        return File::withTemp($pdfContent, fn (string $path): ?string => $this->extractXml($path), 'zugferd_', 'pdf');
    }

    /**
     * Parst PDF-Inhalt im Speicher zu einem Document.
     *
     * Anders als {@see parseFile()} ist ein PDF ohne eingebettete Rechnung
     * hier kein Fehler: dann kommt null ohne Fehlerprotokoll — eingehende
     * Kanäle liefern normale PDFs und ZUGFeRD-PDFs gemischt.
     *
     * @param string $pdfContent PDF-Bytes
     * @return Document|null Das geparste Document oder null
     */
    public function parseString(string $pdfContent): ?Document {
        $this->notices = [];
        if ($pdfContent === '' || !$this->isAvailable()) {
            return null;
        }

        return File::withTemp($pdfContent, function (string $path): ?Document {
            if (!$this->getReader()->isZugferdPdf($path)) {
                $this->logDebug('PDF enthält keine eingebettete Rechnung');
                return null;
            }

            return $this->parseFile($path);
        }, 'zugferd_', 'pdf');
    }

    /**
     * Parst die extrahierte XML zu einem Document.
     *
     * @param string $xml XML-Inhalt
     * @return Document|null Das geparste Document oder null bei Fehler
     */
    public function parseXml(string $xml): ?Document {
        $this->notices = [];
        $parser = new ERechnungParser($this->maxAttachmentBytes, $this->maxAttachments);

        try {
            $document = $parser->parse($xml);
            $this->notices = $parser->getNotices();

            return $document;
        } catch (UnsupportedCodeException $e) {
            $this->notices = [$e->getMessage()];

            return $this->logWarningAndReturn(null, 'Embedded invoice uses an unsupported code', ['error' => $e->getMessage()]);
        } catch (UnsupportedFormatException|MalformedXmlException $e) {
            // Eingangskanäle liefern auch PDFs mit fremder oder kaputter XML unter Rechnungs-Dateinamen — kein Fehler, kein Stacktrace.
            return $this->logWarningAndReturn(null, 'Embedded XML is not a supported E-Rechnung format', ['error' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            // Der Leser nennt die Stelle, an der eine Pflichtangabe fehlt.
            $this->notices = [$e->getMessage()];

            return $this->logWarningAndReturn(null, 'Embedded invoice lacks a mandatory value', ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            return $this->logErrorAndReturn(null, 'Failed to parse ZUGFeRD XML', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Listet alle eingebetteten Dateien in der PDF auf.
     *
     * @param string $pdfPath Pfad zur PDF-Datei
     * @return string[] Liste der Dateinamen
     */
    public function listAttachments(string $pdfPath): array {
        if (!$this->isAvailable()) {
            return [];
        }

        $reader = $this->getReader();
        return $reader->listAttachments($pdfPath);
    }

    /**
     * Gibt den ZugferdReader zurück (lazy loading).
     *
     * @return \PDFToolkit\Readers\ZugferdReader
     */
    private function getReader(): object {
        if ($this->reader === null) {
            $readerClass = self::ZUGFERD_READER_CLASS;
            $this->reader = new $readerClass;
        }
        return $this->reader;
    }
}
