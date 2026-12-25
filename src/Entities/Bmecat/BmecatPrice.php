<?php
/*
 * Created on   : Sun Aug 24 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : BmecatPrice.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Entities\Bmecat;

use CommonToolkit\Enums\{CurrencyCode, RoundingMode};
use CommonToolkit\Helper\Data\NumberHelper;
use CommonToolkit\ValueObjects\Money;

/**
 * Ein Preiselement eines BMEcat-Artikels (ARTICLE_PRICE in 1.2,
 * PRODUCT_PRICE in 2005).
 *
 * `lowerBound` ist die Mengen-Untergrenze der Staffel (LOWER_BOUND, Standard
 * 1). Ein Element mit Untergrenze ≤ 1 ist der Basispreis, alles darüber eine
 * Mengenstaffel ({@see isScalePrice()}). Der Betrag ist auf 4 Nachkommastellen
 * skaliert (kaufmännisch gerundet); nicht deutbare Beträge sind null.
 *
 * Der Betrag allein ist noch kein Stückpreis: PRICE_FACTOR wird laut
 * Spezifikation immer aufmultipliziert, und PRICE_QUANTITY sagt, für wie viele
 * Bestelleinheiten der Preis gilt (45,00 je 100). {@see getUnitPrice()} rechnet
 * beides ein.
 */
final class BmecatPrice {
    /**
     * @param  numeric-string|null  $priceFactor  null = nicht deutbar
     * @param  numeric-string|null  $priceQuantity  null = unbekannt
     */
    public function __construct(
        private readonly ?Money $amount,
        private readonly CurrencyCode $currency,
        private readonly ?string $priceType = null,
        private readonly float $lowerBound = 1.0,
        private readonly ?string $priceFactor = '1',
        private readonly ?string $priceQuantity = '1'
    ) {}

    /**
     * Betrag wie übertragen (Skala 4), null wenn kein deutbarer PRICE_AMOUNT
     * übertragen wurde - ohne Preisfaktor und ohne Preisbezugsmenge.
     */
    public function getAmount(): ?Money {
        return $this->amount;
    }

    /** Währung des Preiselements (PRICE_CURRENCY, sonst Katalogwährung, sonst EUR). */
    public function getCurrency(): CurrencyCode {
        return $this->currency;
    }

    /** Preisart aus dem `price_type`-Attribut (z. B. "net_list", "net_customer"). */
    public function getPriceType(): ?string {
        return $this->priceType;
    }

    /** Mengen-Untergrenze der Staffel (LOWER_BOUND, Standard 1). */
    public function getLowerBound(): float {
        return $this->lowerBound;
    }

    /**
     * Preisfaktor als Dezimalzahl (PRICE_FACTOR, sonst der des Katalogkopfs,
     * sonst "1"); null, wenn die Angabe nicht deutbar ist.
     *
     * @return numeric-string|null
     */
    public function getPriceFactor(): ?string {
        return $this->priceFactor;
    }

    /**
     * Preisbezugsmenge in Bestelleinheiten als Dezimalzahl (PRICE_QUANTITY,
     * Standard "1"). Null heißt unbekannt: die Angabe ist nicht deutbar, oder
     * die Transaktion überträgt sie nicht (T_UPDATE_PRICES).
     *
     * @return numeric-string|null
     */
    public function getPriceQuantity(): ?string {
        return $this->priceQuantity;
    }

    /** Endpreis für die Preisbezugsmenge: Betrag mal Preisfaktor. */
    public function getFinalAmount(int $scale = 4): ?Money {
        if ($this->amount === null || $this->priceFactor === null) {
            return null;
        }

        return Money::of(
            NumberHelper::multiplyPrecise($this->amount->getAmount(), $this->priceFactor, $scale, RoundingMode::HalfUp),
            $this->currency,
            $scale
        );
    }

    /**
     * Endpreis je Bestelleinheit. Null, solange Betrag, Faktor oder Bezugsmenge
     * unbekannt sind - ein geratener Bezug läge um den Faktor 100 daneben.
     */
    public function getUnitPrice(int $scale = 6): ?Money {
        if ($this->amount === null || $this->priceFactor === null || $this->priceQuantity === null) {
            return null;
        }

        // Erst multiplizieren, einmal runden: der Zwischenwert behält alle Stellen.
        $total = NumberHelper::multiplyPrecise($this->amount->getAmount(), $this->priceFactor, 16);

        return Money::of(NumberHelper::dividePrecise($total, $this->priceQuantity, $scale, RoundingMode::HalfUp), $this->currency, $scale);
    }

    /** True für eine echte Mengenstaffel: deutbarer Betrag und Untergrenze > 1. */
    public function isScalePrice(): bool {
        return $this->amount !== null && $this->lowerBound > 1.0;
    }
}
