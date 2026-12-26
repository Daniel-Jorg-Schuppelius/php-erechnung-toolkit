<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : InvoiceType.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Enums;

/**
 * Invoice Type Code according to UNTDID 1001 (EN 16931).
 *
 * Defines the type of the invoice document (Rechnung, Gutschrift, etc.). The
 * cases hold every credit note code of EN 16931 and the invoice codes XRechnung
 * names (BR-DE-17); a reader keeps any other code as it stands
 * (`Document::getInvoiceTypeCode()`).
 *
 * @see https://docs.peppol.eu/poacc/billing/3.0/codelist/UNCL1001-inv/
 */
enum InvoiceType: string {
    /** Commercial invoice (Handelsrechnung) */
    case INVOICE = '380';

    /** Credit note (Gutschrift) */
    case CREDIT_NOTE = '381';

    /** Debit note (Belastungsanzeige) */
    case DEBIT_NOTE = '383';

    /** Corrected invoice (Korrekturrechnung) */
    case CORRECTED_INVOICE = '384';

    /** Self-billed invoice (Gutschriftverfahren, § 14 Abs. 2 UStG): an invoice the customer issues */
    case SELF_BILLED_INVOICE = '389';

    /** Prepayment invoice (Anzahlungsrechnung) */
    case PREPAYMENT_INVOICE = '386';

    /** Partial invoice (Teilrechnung) */
    case PARTIAL_INVOICE = '326';

    /** Invoice information for accounting purposes (Proforma-Rechnung) */
    case PROFORMA_INVOICE = '325';

    /** Partial construction invoice (Abschlagsrechnung Bau) */
    case PARTIAL_CONSTRUCTION_INVOICE = '875';

    /** Partial final construction invoice (Teilschlussrechnung Bau) */
    case PARTIAL_FINAL_CONSTRUCTION_INVOICE = '876';

    /** Final construction invoice (Schlussrechnung Bau) */
    case FINAL_CONSTRUCTION_INVOICE = '877';

    /** Credit note related to goods or services */
    case GOODS_CREDIT_NOTE = '81';

    /** Credit note related to financial adjustments */
    case FINANCIAL_CREDIT_NOTE = '83';

    /** Self-billed credit note (Gutschrift zu einer selbst ausgestellten Rechnung) */
    case SELF_BILLED_CREDIT_NOTE = '261';

    /** Consolidated credit note - goods and services (Sammelgutschrift) */
    case CONSOLIDATED_CREDIT_NOTE = '262';

    /** Credit note for price variation */
    case PRICE_VARIATION_CREDIT_NOTE = '296';

    /** Delcredere credit note */
    case DELCREDERE_CREDIT_NOTE = '308';

    /** Factored credit note */
    case FACTORED_CREDIT_NOTE = '396';

    /** Optical Character Reading (OCR) payment credit note */
    case OCR_CREDIT_NOTE = '420';

    /** Reversal of credit */
    case REVERSAL_OF_CREDIT = '458';

    /** Forwarder's credit note */
    case FORWARDER_CREDIT_NOTE = '532';

    /**
     * Returns the human-readable German name.
     */
    public function label(): string {
        return match ($this) {
            self::INVOICE => 'Rechnung',
            self::CREDIT_NOTE => 'Gutschrift',
            self::DEBIT_NOTE => 'Belastungsanzeige',
            self::CORRECTED_INVOICE => 'Korrekturrechnung',
            self::SELF_BILLED_INVOICE => 'Gutschrift (Eigenbeleg)',
            self::PREPAYMENT_INVOICE => 'Anzahlungsrechnung',
            self::PARTIAL_INVOICE => 'Teilrechnung',
            self::PROFORMA_INVOICE => 'Proforma-Rechnung',
            self::PARTIAL_CONSTRUCTION_INVOICE => 'Abschlagsrechnung (Bau)',
            self::PARTIAL_FINAL_CONSTRUCTION_INVOICE => 'Teilschlussrechnung (Bau)',
            self::FINAL_CONSTRUCTION_INVOICE => 'Schlussrechnung (Bau)',
            self::GOODS_CREDIT_NOTE => 'Gutschrift (Waren und Leistungen)',
            self::FINANCIAL_CREDIT_NOTE => 'Gutschrift (Finanzanpassung)',
            self::SELF_BILLED_CREDIT_NOTE => 'Selbst ausgestellte Gutschrift',
            self::CONSOLIDATED_CREDIT_NOTE => 'Sammelgutschrift',
            self::PRICE_VARIATION_CREDIT_NOTE => 'Gutschrift (Preisänderung)',
            self::DELCREDERE_CREDIT_NOTE => 'Delkredere-Gutschrift',
            self::FACTORED_CREDIT_NOTE => 'Gutschrift (Factoring)',
            self::OCR_CREDIT_NOTE => 'Gutschrift (OCR-Zahlschein)',
            self::REVERSAL_OF_CREDIT => 'Storno einer Gutschrift',
            self::FORWARDER_CREDIT_NOTE => 'Gutschrift des Spediteurs',
        };
    }

    /**
     * Checks if this is a credit type document, which UBL writes as `CreditNote`.
     *
     * The self-billed invoice (389) is none: the customer writes it, but it is
     * paid like any invoice, and the credit note code list does not know it.
     */
    public function isCredit(): bool {
        return match ($this) {
            self::CREDIT_NOTE,
            self::GOODS_CREDIT_NOTE,
            self::FINANCIAL_CREDIT_NOTE,
            self::SELF_BILLED_CREDIT_NOTE,
            self::CONSOLIDATED_CREDIT_NOTE,
            self::PRICE_VARIATION_CREDIT_NOTE,
            self::DELCREDERE_CREDIT_NOTE,
            self::FACTORED_CREDIT_NOTE,
            self::OCR_CREDIT_NOTE,
            self::REVERSAL_OF_CREDIT,
            self::FORWARDER_CREDIT_NOTE => true,
            default => false,
        };
    }

    /**
     * Checks if the customer issues the document in place of the supplier.
     */
    public function isSelfBilled(): bool {
        return $this === self::SELF_BILLED_INVOICE || $this === self::SELF_BILLED_CREDIT_NOTE;
    }

    /**
     * Creates from UNTDID 1001 code string.
     */
    public static function fromCode(string $code): ?self {
        return self::tryFrom($code);
    }
}
