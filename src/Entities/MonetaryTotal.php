<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : MonetaryTotal.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Entities;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Helper\LineAmountCalculator;
use InvalidArgumentException;

/**
 * Monetary Total for E-Rechnung (EN 16931).
 *
 * Represents the monetary totals of the invoice. Alle Beträge sind {@see Money};
 * die Belegwährung ergibt sich aus dem Zahlbetrag — kein getrenntes Feld mehr.
 * Sie tragen höchstens die Nachkommastellen der Währung (BR-DEC-09 bis BR-DEC-18).
 */
final class MonetaryTotal {
    private readonly Money $lineExtensionAmount;

    private readonly Money $taxExclusiveAmount;

    private readonly Money $taxInclusiveAmount;

    private readonly Money $payableAmount;

    private readonly Money $allowanceTotalAmount;

    private readonly Money $chargeTotalAmount;

    private readonly Money $prepaidAmount;

    private readonly Money $payableRoundingAmount;

    /**
     * @throws InvalidArgumentException wenn ein Betrag feiner ist als die Währung
     */
    public function __construct(
        Money $lineExtensionAmount,
        Money $taxExclusiveAmount,
        Money $taxInclusiveAmount,
        Money $payableAmount,
        ?Money $allowanceTotalAmount = null,
        ?Money $chargeTotalAmount = null,
        ?Money $prepaidAmount = null,
        ?Money $payableRoundingAmount = null
    ) {
        $zero = Money::zero($payableAmount->getCurrency());
        $this->lineExtensionAmount = LineAmountCalculator::total($lineExtensionAmount, 'Positionssumme (BT-106)');
        $this->taxExclusiveAmount = LineAmountCalculator::total($taxExclusiveAmount, 'Nettobetrag (BT-109)');
        $this->taxInclusiveAmount = LineAmountCalculator::total($taxInclusiveAmount, 'Bruttobetrag (BT-112)');
        $this->payableAmount = LineAmountCalculator::total($payableAmount, 'Zahlbetrag (BT-115)');
        $this->allowanceTotalAmount = LineAmountCalculator::total($allowanceTotalAmount ?? $zero, 'Summe der Nachlässe (BT-107)');
        $this->chargeTotalAmount = LineAmountCalculator::total($chargeTotalAmount ?? $zero, 'Summe der Zuschläge (BT-108)');
        $this->prepaidAmount = LineAmountCalculator::total($prepaidAmount ?? $zero, 'Vorauszahlung (BT-113)');
        $this->payableRoundingAmount = LineAmountCalculator::total($payableRoundingAmount ?? $zero, 'Rundungsbetrag (BT-114)');
    }

    /**
     * Sum of all invoice line net amounts.
     */
    public function getLineExtensionAmount(): Money {
        return $this->lineExtensionAmount;
    }

    /**
     * Total amount without VAT.
     */
    public function getTaxExclusiveAmount(): Money {
        return $this->taxExclusiveAmount;
    }

    /**
     * Total amount including VAT.
     */
    public function getTaxInclusiveAmount(): Money {
        return $this->taxInclusiveAmount;
    }

    /**
     * Amount to be paid.
     */
    public function getPayableAmount(): Money {
        return $this->payableAmount;
    }

    public function getCurrency(): CurrencyCode {
        return $this->payableAmount->getCurrency();
    }

    /**
     * Sum of all document level allowances.
     */
    public function getAllowanceTotalAmount(): Money {
        return $this->allowanceTotalAmount;
    }

    /**
     * Sum of all document level charges.
     */
    public function getChargeTotalAmount(): Money {
        return $this->chargeTotalAmount;
    }

    /**
     * Amount already paid (prepayments, deposits).
     */
    public function getPrepaidAmount(): Money {
        return $this->prepaidAmount;
    }

    /**
     * Rounding amount for the payable amount.
     */
    public function getPayableRoundingAmount(): Money {
        return $this->payableRoundingAmount;
    }

    /**
     * Returns the calculated tax amount.
     */
    public function getTaxAmount(): Money {
        return $this->taxInclusiveAmount->minus($this->taxExclusiveAmount);
    }

    /**
     * Returns the outstanding amount (payable minus prepaid).
     */
    public function getOutstandingAmount(): Money {
        return $this->payableAmount->minus($this->prepaidAmount);
    }

    /**
     * Calculates totals from invoice lines and document level allowances/charges.
     *
     * @param InvoiceLine[] $lines
     * @param AllowanceCharge[] $allowanceCharges
     * @param Money|null $prepaidAmount Vorauszahlung (BT-113), mindert den Zahlbetrag (BT-115)
     * @param Money|null $payableRoundingAmount Rundungsbetrag (BT-114), erhöht den Zahlbetrag
     */
    public static function calculate(
        array $lines,
        array $allowanceCharges,
        TaxTotal $taxTotal,
        CurrencyCode $currency,
        ?Money $prepaidAmount = null,
        ?Money $payableRoundingAmount = null
    ): self {
        $prepaidAmount ??= Money::zero($currency);
        $payableRoundingAmount ??= Money::zero($currency);

        // Sum of line net amounts
        $lineExtensionAmount = Money::sum(
            array_map(fn (InvoiceLine $line): Money => $line->getNetAmount(), $lines),
            $currency
        );

        // Document level allowances
        $allowanceTotalAmount = Money::sum(
            array_map(
                fn (AllowanceCharge $ac): Money => $ac->getAmount(),
                array_filter($allowanceCharges, fn (AllowanceCharge $ac): bool => $ac->isAllowance())
            ),
            $currency
        );

        // Document level charges
        $chargeTotalAmount = Money::sum(
            array_map(
                fn (AllowanceCharge $ac): Money => $ac->getAmount(),
                array_filter($allowanceCharges, fn (AllowanceCharge $ac): bool => $ac->isCharge())
            ),
            $currency
        );

        // Tax exclusive = lines - allowances + charges
        $taxExclusiveAmount = $lineExtensionAmount->minus($allowanceTotalAmount)->plus($chargeTotalAmount);

        // Tax inclusive = tax exclusive + tax
        $taxInclusiveAmount = $taxExclusiveAmount->plus($taxTotal->getTaxAmount());

        return new self(
            lineExtensionAmount: $lineExtensionAmount,
            taxExclusiveAmount: $taxExclusiveAmount,
            taxInclusiveAmount: $taxInclusiveAmount,
            payableAmount: $taxInclusiveAmount->minus($prepaidAmount)->plus($payableRoundingAmount),
            allowanceTotalAmount: $allowanceTotalAmount,
            chargeTotalAmount: $chargeTotalAmount,
            prepaidAmount: $prepaidAmount,
            payableRoundingAmount: $payableRoundingAmount
        );
    }

    /**
     * Creates a simple monetary total. Net and tax are rounded to the currency before they are added.
     */
    public static function simple(Money $netAmount, Money $taxAmount): self {
        $netAmount = LineAmountCalculator::amount($netAmount);
        $grossAmount = $netAmount->plus(LineAmountCalculator::amount($taxAmount));

        return new self(
            lineExtensionAmount: $netAmount,
            taxExclusiveAmount: $netAmount,
            taxInclusiveAmount: $grossAmount,
            payableAmount: $grossAmount
        );
    }
}
