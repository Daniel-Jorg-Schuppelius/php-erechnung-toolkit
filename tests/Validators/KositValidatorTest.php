<?php
/*
 * Created on   : Tue Jun 24 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : KositValidatorTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Validators;

use ERechnungToolkit\Enums\ValidationSeverity;
use ERechnungToolkit\Validators\KositValidator;
use ERRORToolkit\Factories\ConsoleLoggerFactory;
use ERRORToolkit\LoggerRegistry;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Tests\Contracts\BaseTestCase;
use ZipArchive;

/**
 * Tests für den KoSIT-basierten E-Rechnung-Validator.
 *
 * Der Validator nutzt standardmäßig das gebündelte tools/kosit/validator.jar.
 * Die Tests laufen nur, wenn eine Java-Laufzeit verfügbar ist - sonst werden
 * sie übersprungen.
 */
class KositValidatorTest extends BaseTestCase {
    private const SAMPLE_DIR = __DIR__ . '/../../.samples/E-Rechnung';

    private KositValidator $validator;

    protected function setUp(): void {
        parent::setUp();
        $this->validator = new KositValidator;
    }

    public function test_is_available_returns_bool(): void {
        $this->assertContains($this->validator->isAvailable(), [true, false]);
    }

    /**
     * Der Arbeitsordner enthält die Rechnung im Klartext: kein vorhersagbarer
     * Name, kein Zugriff für andere Konten, und auch nach einem Fehlschlag weg.
     */
    public function test_work_dir_is_private_unpredictable_and_removed_after_failure(): void {
        $pattern = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erechnung_kosit_*';
        $logger = new class($pattern, glob($pattern) ?: []) extends AbstractLogger {
            /** @var array<string, int> */
            public array $seen = [];

            /** @param list<string> $known */
            public function __construct(private readonly string $pattern, private readonly array $known) {}

            public function log($level, string|Stringable $message, array $context = []): void {
                foreach (array_diff(glob($this->pattern) ?: [], $this->known) as $dir) {
                    // Fremde Läufe legen daneben eigene Ordner an, daher am Inhalt erkennen.
                    if (is_file($dir . '/invoice.xml') && file_get_contents($dir . '/invoice.xml') === '<probe/>') {
                        $this->seen[$dir] = (int) fileperms($dir) & 0777;
                    }
                }
            }
        };

        LoggerRegistry::setLogger($logger);
        try {
            (new KositValidator('/nicht/vorhanden.jar'))->validate('<probe/>');
            $this->fail('Ohne Validator-Jar muss die Prüfung scheitern');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nicht verfügbar', $e->getMessage());
        } finally {
            LoggerRegistry::setLogger(ConsoleLoggerFactory::getLogger());
        }

        $this->assertCount(1, $logger->seen);
        $dir = (string) array_key_first($logger->seen);
        $this->assertSame(0700, $logger->seen[$dir]);
        $this->assertMatchesRegularExpression('/^erechnung_kosit_[0-9a-f]{16}$/', basename($dir));
        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_valid_xrechnung_is_accepted(): void {
        $this->requireValidator();

        $result = $this->validator->validateFile(self::SAMPLE_DIR . '/01.01a-INVOICE_ubl.xml');

        $this->assertTrue($result->isValid(), 'Gültige XRechnung sollte valide sein');
        $this->assertTrue($result->isAccepted(), 'Gültige XRechnung sollte zur Annahme empfohlen werden');
        $this->assertStringContainsString('XRechnung', (string) $result->getScenarioName());
        $this->assertTrue($result->isScenarioMatched());
        $this->assertSame([], $result->getErrors());
    }

    /**
     * ZUGFeRD 1.0 trifft kein Szenario der XRechnung-Konfiguration: abgelehnt,
     * aber ohne Regelmeldungen - und ohne Warnung über den Exit-Code 1.
     */
    public function test_document_without_matching_scenario_is_rejected_without_messages_or_warning(): void {
        $this->requireValidator();

        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        LoggerRegistry::setLogger($logger);
        try {
            $result = $this->validator->validateFile(__DIR__ . '/../resources/zugferd_1p0_comfort_einfach.xml');
        } finally {
            LoggerRegistry::setLogger(ConsoleLoggerFactory::getLogger());
        }

        $this->assertFalse($result->isScenarioMatched());
        $this->assertFalse($result->isValid());
        $this->assertFalse($result->isAccepted());
        $this->assertNull($result->getScenarioName());
        $this->assertSame([], $result->getMessages());
        $noise = array_values(array_filter($logger->records, static fn (array $r): bool => in_array($r[0], ['warning', 'error'], true)));
        $this->assertSame([], $noise, 'Exit-Code 1 ist das Urteil, keine Warnung');
    }

    public function test_invalid_invoice_is_rejected(): void {
        $this->requireValidator();

        $valid = file_get_contents(self::SAMPLE_DIR . '/01.01a-INVOICE_ubl.xml');
        // Pflichtfeld BT-1 (Rechnungsnummer) entfernen -> Schema-/Schematron-Verstoß.
        $broken = preg_replace('{<cbc:ID>.*?</cbc:ID>}s', '', (string) $valid, 1);

        $result = $this->validator->validate((string) $broken);

        $this->assertFalse($result->isValid(), 'Rechnung ohne BT-1 darf nicht valide sein');
        $this->assertFalse($result->isAccepted());
        $this->assertTrue($result->hasErrors());
        foreach ($result->getErrors() as $error) {
            $this->assertSame(ValidationSeverity::ERROR, $error->getSeverity());
            $this->assertNotSame('', $error->getText());
        }
    }

    public function test_raw_report_is_returned(): void {
        $this->requireValidator();

        $result = $this->validator->validateFile(self::SAMPLE_DIR . '/01.01a-INVOICE_ubl.xml');

        $this->assertStringContainsString('report', (string) $result->getRawReport());
    }

    /**
     * Die offiziellen XRechnung-Testsuite-Instanzen (UBL + CII, Standard +
     * Extension) müssen allesamt zur Annahme empfohlen werden. Alle Dateien
     * werden in einem einzigen Validator-Aufruf geprüft (Batch).
     */
    public function test_official_testsuite_instances_are_all_accepted(): void {
        $this->requireValidator();

        $instances = $this->loadTestsuiteInstances();
        if ($instances === []) {
            $this->markTestSkipped('XRechnung-Testsuite nicht verfügbar (ext-zip oder Bundle fehlt).');
        }

        $results = $this->validator->validateFiles($instances);
        $this->assertCount(count($instances), $results);

        $rejected = [];
        foreach ($results as $path => $result) {
            if (!$result->isAccepted()) {
                $codes = array_map(static fn ($e) => $e->getCode(), $result->getErrors());
                $rejected[] = basename($path) . ' (' . implode(', ', $codes) . ')';
            }
        }

        $this->assertSame([], $rejected, 'Abgelehnte Testsuite-Instanzen: ' . implode('; ', $rejected));
    }

    /**
     * Extrahiert die Instanz-Dateien aus dem mitgelieferten Testsuite-Bundle.
     *
     * @return string[]
     */
    private function loadTestsuiteInstances(): array {
        if (!class_exists(ZipArchive::class)) {
            return [];
        }

        $bundles = glob(__DIR__ . '/../../docs/XRechnung/xrechnung-*-testsuite-*.zip') ?: [];
        if ($bundles === []) {
            return [];
        }

        $target = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xrechnung_testsuite';
        $zip = new ZipArchive;
        if ($zip->open($bundles[0]) !== true) {
            return [];
        }
        $zip->extractTo($target);
        $zip->close();

        return glob($target . '/instances/*/*.xml') ?: [];
    }

    private function requireValidator(): void {
        if (!$this->validator->isAvailable()) {
            $this->markTestSkipped('KoSIT-Validator nicht verfügbar (Java-Laufzeit fehlt).');
        }
    }
}
