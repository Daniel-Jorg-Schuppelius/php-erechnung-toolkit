<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DecimalText.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper;

use CommonToolkit\Helper\Data\NumberHelper;
use CommonToolkit\ValueObjects\Decimal;

/**
 * Mengen, Preisbasismengen und Sätze mit ihrer eigenen Stellenzahl.
 *
 * EN 16931 begrenzt nur Beträge auf zwei Nachkommastellen; eine Menge von
 * 0,125 oder ein Satz von 8,875 darf nicht auf zwei Stellen gerundet werden.
 */
final class DecimalText {
    private function __construct() {
        // Statischer Helfer.
    }

    /**
     * Float ohne Binärrauschen: 15 gültige Ziffern übersteht jede Dezimalzahl
     * unverändert, 0.1 + 0.2 wird wieder 0.3.
     *
     * @throws \InvalidArgumentException bei INF und NAN
     */
    public static function decimal(float|int $value): Decimal {
        // H statt G: unabhängig von der Locale.
        return Decimal::of(is_int($value) ? $value : sprintf('%.15H', $value));
    }

    /** Gelesene Menge; null, wenn der Text keine Zahl ist (statt still 0 oder abgeschnitten). */
    public static function parse(?string $text): ?float {
        $canonical = NumberHelper::normalizeDecimalStringOrNull($text);

        return $canonical === null ? null : (float) $canonical;
    }

    /** Gelesene Preisbasismenge (BT-149); null, wenn sie fehlt oder nicht größer als 0 ist (PEPPOL-EN16931-R121). */
    public static function parseBaseQuantity(?string $text): ?float {
        $value = self::parse($text);

        return $value !== null && $value > 0.0 ? $value : null;
    }

    /**
     * Dezimaltext mit Punkt, mindestens $minDecimals Stellen, darüber hinaus
     * nur die besetzten: 40 -> "40.00", 0.125 -> "0.125".
     *
     * @throws \InvalidArgumentException bei INF und NAN
     */
    public static function format(float|int $value, int $minDecimals = 2): string {
        return self::trimmed(self::decimal($value), $minDecimals)->getValue();
    }

    /** Anzeigeform mit Dezimalkomma und Tausenderpunkt: 1234.5 -> "1.234,5". */
    public static function german(float|int $value, int $minDecimals = 0): string {
        return self::trimmed(self::decimal($value), $minDecimals)->format();
    }

    /** Gleicher Wert ohne nachlaufende Nullen jenseits von $minDecimals Stellen. */
    public static function trimmed(Decimal $value, int $minDecimals): Decimal {
        $plain = NumberHelper::trimTrailingZeros($value->getValue());
        $dot = strpos($plain, '.');

        return $value->withScale(max($minDecimals, $dot === false ? 0 : strlen($plain) - $dot - 1));
    }
}
