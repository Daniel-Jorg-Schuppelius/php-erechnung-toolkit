<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebXml.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use CommonToolkit\Enums\CurrencyCode;

/**
 * What the readers of GAEB DA XML share: element names without a prefix and the
 * currency of a document.
 *
 * @internal
 */
final class GaebXml {
    private function __construct() {
        // Static helper.
    }

    /**
     * Some programs bind the GAEB namespace to a prefix (`<g:GAEB xmlns:g="…">`).
     * The readers look elements up by their name, so the prefix goes.
     */
    public static function withoutPrefix(string $xml): string {
        if (preg_match('#<([A-Za-z_][\w.-]*):GAEB[\s>/]#', substr($xml, 0, 1 << 16), $match) !== 1) {
            return $xml;
        }

        return (string) preg_replace('#<(/?)' . preg_quote($match[1], '#') . ':#', '<$1', $xml);
    }

    /** Without the namespace declarations, so that SimpleXML finds the elements. */
    public static function withoutNamespaces(string $xml): string {
        return (string) preg_replace('/\sxmlns(:[\w.-]+)?="[^"]*"/', '', self::withoutPrefix($xml));
    }

    /**
     * Currency from the `Cur` of a document. An unknown code falls back to the
     * euro and is reported; a missing one only where the document states amounts -
     * a tender without prices needs none.
     *
     * @param list<string> $warnings
     */
    public static function currency(?string $code, bool $hasAmounts, array &$warnings): CurrencyCode {
        $code = strtoupper(trim((string) $code));
        $currency = CurrencyCode::tryFrom($code);
        if ($currency === null && ($code !== '' || $hasAmounts)) {
            $warnings[] = 'Die Währung ' . ($code === '' ? 'fehlt' : 'ist kein bekannter Code') . ', Beträge als EUR gelesen.';
        }

        return $currency ?? CurrencyCode::Euro;
    }
}
