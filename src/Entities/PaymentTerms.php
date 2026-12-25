<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : PaymentTerms.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Entities;

use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use ERechnungToolkit\Helper\DecimalText;

/**
 * Payment Terms for E-Rechnung (EN 16931).
 *
 * Represents payment conditions and due date information.
 */
final class PaymentTerms {
    public function __construct(
        private ?string $note = null,
        private ?DateTimeImmutable $dueDate = null,
        private ?string $mandateReference = null,
        private ?int $netPaymentDays = null,
        private ?float $discountPercent = null,
        private ?int $discountDays = null
    ) {}

    public function getNote(): ?string {
        return $this->note;
    }

    public function getDueDate(): ?DateTimeImmutable {
        return $this->dueDate;
    }

    public function getMandateReference(): ?string {
        return $this->mandateReference;
    }

    public function getNetPaymentDays(): ?int {
        return $this->netPaymentDays;
    }

    public function getDiscountPercent(): ?float {
        return $this->discountPercent;
    }

    public function getDiscountDays(): ?int {
        return $this->discountDays;
    }

    /**
     * Calculates the due date from invoice date.
     */
    public function calculateDueDate(DateTimeImmutable $invoiceDate): DateTimeImmutable {
        if ($this->dueDate !== null) {
            return $this->dueDate;
        }

        $days = $this->netPaymentDays ?? 30;
        return $invoiceDate->modify("+{$days} days");
    }

    /**
     * Calculates the discount deadline from invoice date.
     */
    public function calculateDiscountDeadline(DateTimeImmutable $invoiceDate): ?DateTimeImmutable {
        if ($this->discountDays === null || $this->discountPercent === null) {
            return null;
        }

        return $invoiceDate->modify("+{$this->discountDays} days");
    }

    /**
     * Calculates the discounted amount.
     */
    public function calculateDiscountedAmount(Money $amount): Money {
        if ($this->discountPercent === null) {
            return $amount;
        }

        return $amount->minusPercentage($this->discountPercent);
    }

    /**
     * Generates a German payment terms note.
     */
    public function generateNote(Money $amount, DateTimeImmutable $invoiceDate): string {
        $parts = [];

        $discountDeadline = $this->calculateDiscountDeadline($invoiceDate);
        if ($this->discountPercent !== null && $discountDeadline !== null) {
            $discountedAmount = $this->calculateDiscountedAmount($amount);
            $parts[] = sprintf(
                "Bei Zahlung bis zum %s: %.2f%% Skonto (%s %s)",
                $discountDeadline->format('d.m.Y'),
                $this->discountPercent,
                $discountedAmount->getAmount(),
                $discountedAmount->getCurrency()->value
            );
        }

        $dueDate = $this->calculateDueDate($invoiceDate);
        $parts[] = sprintf(
            "Zahlbar bis zum %s (%s %s)",
            $dueDate->format('d.m.Y'),
            $amount->getAmount(),
            $amount->getCurrency()->value
        );

        return implode('. ', $parts) . '.';
    }

    /**
     * Creates standard 30-day payment terms.
     */
    public static function net30(): self {
        return new self(
            note: 'Zahlbar innerhalb von 30 Tagen ohne Abzug.',
            netPaymentDays: 30
        );
    }

    /**
     * Creates payment terms with skonto.
     */
    public static function withSkonto(
        int $skontoDays,
        float $skontoPercent,
        int $netDays = 30
    ): self {
        return new self(
            note: sprintf(
                '%d Tage %s%% Skonto, %d Tage netto.',
                $skontoDays,
                DecimalText::german($skontoPercent, 1),
                $netDays
            ),
            netPaymentDays: $netDays,
            discountPercent: $skontoPercent,
            discountDays: $skontoDays
        );
    }

    /**
     * Creates immediate payment terms.
     */
    public static function immediate(): self {
        return new self(
            note: 'Zahlbar sofort ohne Abzug.',
            netPaymentDays: 0
        );
    }

    /**
     * Creates SEPA direct debit terms.
     */
    public static function sepaDirectDebit(string $mandateReference): self {
        return new self(
            note: 'Der Rechnungsbetrag wird per SEPA-Lastschrift eingezogen.',
            mandateReference: $mandateReference
        );
    }
}
