<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XmlLoader.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper;

use DOMDocument;
use ERechnungToolkit\Exceptions\MalformedXmlException;

/**
 * Einziger Ladeweg für fremdes XML (Mail, Peppol, Kataloge, Warenkörbe): ohne
 * Netzzugriff und ohne Dokumenttypdeklaration, denn nur dort lassen sich
 * Entitäten vereinbaren.
 *
 * Geprüft wird das geladene Dokument, nicht der Text: so greift die Sperre auch
 * in UTF-16, und ein „<!DOCTYPE html>“ in einem CDATA-Abschnitt stört nicht.
 */
final class XmlLoader {
    private function __construct() {
        // Statischer Helfer.
    }

    /**
     * @param DOMDocument|null $document Ziel mit eigenen Einstellungen; sonst ein neues Dokument
     * @param bool $externalDtdAllowed Verweis auf eine DTD dulden (BMEcat 1.2 ist so spezifiziert);
     *                                 geladen wird sie nicht, eigene Deklarationen bleiben gesperrt
     * @throws MalformedXmlException bei ungültigem XML oder unzulässiger Dokumenttypdeklaration. Fehler
     *                               von libxml bleiben abrufbar, wenn der Aufrufer sie intern sammelt.
     */
    public static function load(string $xml, ?DOMDocument $document = null, bool $externalDtdAllowed = false): DOMDocument {
        $document ??= new DOMDocument;
        $collecting = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            if (trim($xml) === '' || !$document->loadXML($xml, LIBXML_NONET)) {
                // Neuere Fassungen von libxml2 brechen bei vielen Entitäten schon das Laden ab; der Grund bleibt die Deklaration.
                throw self::declaresDocumentType($xml, $externalDtdAllowed) ? MalformedXmlException::documentType() : MalformedXmlException::fromLibxml(libxml_get_errors());
            }
            $doctype = $document->doctype;
            if ($doctype !== null && (!$externalDtdAllowed || trim((string) $doctype->internalSubset) !== '')) {
                throw MalformedXmlException::documentType();
            }
        } finally {
            if (!$collecting) {
                libxml_clear_errors();
            }
            libxml_use_internal_errors($collecting);
        }

        return $document;
    }

    /** Trägt der Vorspann eine unzulässige Dokumenttypdeklaration? Begründet nur, warum das Laden scheiterte. */
    private static function declaresDocumentType(string $xml, bool $externalDtdAllowed): bool {
        $start = str_replace("\0", '', substr($xml, 0, 1 << 16));
        $literal = '"[^"]*+"|\'[^\']*+\'';
        $prolog = '(?:\s++|<\?(?:.*?\?>|.*+\z)|<!--(?:.*?-->|.*+\z))*+';

        return preg_match("~^(?:\\xEF\\xBB\\xBF|\\xFF\\xFE|\\xFE\\xFF)?+$prolog<!DOCTYPE(?:[^\\[>\"']++|$literal)*+(\\[(?!\\s*+\\]))?+~s", $start, $match) === 1
            && (!$externalDtdAllowed || isset($match[1]));
    }
}
