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
     *
     * Gekürzt wird erst danach: `mb_substr()` machte aus den ungültigen Bytes ab
     * PHP 8.3 Fragezeichen.
     *
     * @param int|null $length Zeichen, die das Feld fasst
     */
    public static function clean(string $value, ?int $length = null): string {
        return mb_substr(StringHelper::stripInvalidXmlChars(strtr(StringHelper::repairInvalidUtf8($value), "\v\f", '  ')), 0, $length, 'UTF-8');
    }

    /** Als Markup, für createElement() und createElementNS(): beide lesen ihren Wert als Markup. */
    public static function escape(string $value, ?int $length = null): string {
        return htmlspecialchars(self::clean($value, $length), ENT_XML1, 'UTF-8');
    }
}
