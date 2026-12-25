<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ForeignXmlTrait.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Traits;

use DOMDocument;
use ERechnungToolkit\Exceptions\MalformedXmlException;
use ERechnungToolkit\Helper\XmlLoader;

/**
 * Laden der Leser für Eingangskanäle; die nutzende Klasse braucht
 * {@see \ERRORToolkit\Traits\ErrorLog}.
 */
trait ForeignXmlTrait {
    /**
     * Kein XML ist für Eingangskanäle Alltag (PDF oder Text unter XML-Namen) -
     * der Aufrufer entscheidet über den Schweregrad.
     *
     * @throws MalformedXmlException
     */
    private function loadForeignXml(string $xml, bool $externalDtdAllowed = false): DOMDocument {
        try {
            return XmlLoader::load($xml, externalDtdAllowed: $externalDtdAllowed);
        } catch (MalformedXmlException $e) {
            $this->logInfo('Input is not usable as XML', ['error' => $e->getMessage()]);

            throw $e;
        }
    }
}
