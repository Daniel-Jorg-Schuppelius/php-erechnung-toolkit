<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LineAmountCalculator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\{Decimal, Money};
use InvalidArgumentException;

/**
 * Rechenregeln einer Position nach EN 16931.
 *
 * Der Einzelpreis (BT-146) trägt so viele Nachkommastellen wie nötig, der
 * Positionsbetrag (BT-131) und alle anderen Beträge nur die der Währung.
 * Gerundet wird deshalb genau einmal, am Produkt - 40 x 1,659 sind 66,36.
 */
final class LineAmountCalculator {
    /** Stellen, mit denen ein Preistext erfasst wird; danach zählen nur die besetzten. */
    private const CAPTURE_SCALE = 20;

    private function __construct() {
        // Statischer Helfer.
    }

    /**
     * Einzelpreis mit seinen eigenen Stellen, mindestens denen der Währung.
     *
     * @throws InvalidArgumentException wenn der Preis keine Zahl ist
     */
    public static function unitPrice(Money|string|float|int $price, CurrencyCode $currency): Money {
        if ($price instanceof Money) {
            return $price;
        }

        return self::withOwnScale(
            is_string($price) ? Money::of($price, $currency, self::CAPTURE_SCALE) : self::money(DecimalText::decimal($price), $currency)
        );
    }

    /** Wie {@see unitPrice()} für gelesenen Text; null, wenn dort keine Zahl steht. */
    public static function unitPriceOrNull(?string $price, CurrencyCode $currency): ?Money {
        $money = Money::ofNullable($price, $currency, self::CAPTURE_SCALE);

        return $money === null ? null : self::withOwnScale($money);
    }

    /**
     * Positionsbetrag (BT-131): Menge x Einzelpreis / Preisbasismenge (BT-149),
     * kaufmännisch gerundet auf die Stellen der Währung.
     *
     * @param float|int|string $quantity Menge; ein String ist ein kanonischer Dezimaltext
     * @throws InvalidArgumentException bei einer Preisbasismenge, die nicht größer als 0 ist
     */
    public static function netAmount(Money $unitPrice, float|int|string $quantity, ?float $baseQuantity = null): Money {
        $currency = $unitPrice->getCurrency();
        $scale = $currency->getDefaultFractionDigits();
        $product = $unitPrice->getDecimal()->times(is_string($quantity) ? Decimal::of($quantity) : DecimalText::decimal($quantity));

        if ($baseQuantity === null) {
            return self::money($product->withScale($scale), $currency);
        }

        $base = DecimalText::decimal($baseQuantity);
        if (!$base->isPositive()) {
            throw new InvalidArgumentException('Die Preisbasismenge (BT-149) muss größer als 0 sein.');
        }

        return self::money($product->dividedBy($base, $scale), $currency);
    }

    /** Betrag in höchstens den Stellen der Währung (BR-DEC-*). */
    public static function amount(Money $amount): Money {
        $scale = $amount->getCurrency()->getDefaultFractionDigits();

        return $amount->getScale() > $scale ? $amount->withScale($scale) : $amount;
    }

    /**
     * Summe des Belegs (BT-106 bis BT-117) in höchstens den Stellen der Währung.
     * Unbesetzte Stellen entfallen; ein feinerer Betrag wird abgelehnt und nicht
     * gerundet: Einzeln gerundete Summen gingen untereinander nicht mehr auf
     * (BR-CO-10 bis BR-CO-16).
     *
     * @throws InvalidArgumentException wenn der Betrag feiner ist als die Währung
     */
    public static function total(Money $amount, string $term): Money {
        $rounded = self::amount($amount);
        if (!$rounded->getDecimal()->equals($amount->getDecimal())) {
            throw new InvalidArgumentException("$term: {$amount->getAmount()} {$amount->getCurrency()->value} hat mehr Nachkommastellen als die Währung.");
        }

        return $rounded;
    }

    private static function withOwnScale(Money $price): Money {
        $currency = $price->getCurrency();

        return self::money(DecimalText::trimmed($price->getDecimal(), $currency->getDefaultFractionDigits()), $currency);
    }

    private static function money(Decimal $value, CurrencyCode $currency): Money {
        return Money::of($value->getValue(), $currency, $value->getScale());
    }
}
