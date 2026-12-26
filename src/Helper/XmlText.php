<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XmlText.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper;

use CommonToolkit\Helper\Data\StringHelper;

/**
 * Freitext für XML 1.0. Ungültiges UTF-8 leerte sonst das ganze Feld, ein
 * Steuerzeichen machte die Datei unlesbar.
 *
 * @internal
 */
final class XmlText {
    private function __construct() {
        // Static helper.
    }

    /**
     * Ungültige Bytes werden als Windows-1252 gelesen, Zeichen außerhalb von XML 1.0
     * entfallen. Der vertikale Tabulator ist in Word ein Umbruch und trennt Wörter.
     */
    public static function clean(string $value): string {
        return StringHelper::stripInvalidXmlChars(strtr(StringHelper::repairInvalidUtf8($value), "\v\f", '  '));
    }

    /** Als Markup, für createElement() und createElementNS(): beide lesen ihren Wert als Markup. */
    public static function escape(string $value): string {
        return htmlspecialchars(self::clean($value), ENT_XML1, 'UTF-8');
    }
}
