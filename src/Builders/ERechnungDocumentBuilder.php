<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ERechnungDocumentBuilder.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Builders;

use Closure;
use CommonToolkit\Enums\{CountryCode, CurrencyCode};
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use ERechnungToolkit\Entities\{AllowanceCharge, DirectDebit, Document, InvoiceLine, LeitwegId, Party, PaymentTerms, Period, PostalAddress, SupportingDocument};
use ERechnungToolkit\Enums\{ERechnungProfile, InvoiceType, NoteSubjectCode, PaymentMeansCode, TaxCategory, UnitCode};
use ERechnungToolkit\Helper\LineAmountCalculator;
use ERechnungToolkit\Traits\MoneyInputTrait;
use ERRORToolkit\Traits\ErrorLog;

/**
 * Fluent builder for E-Rechnung documents.
 *
 * Provides a convenient API for creating XRechnung/ZUGFeRD invoices.
 *
 * Example:
 * ```php
 * $invoice = ERechnungDocumentBuilder::create('INV-2026-001')
 *     ->withIssueDate(new DateTimeImmutable())
 *     ->withSeller('Muster GmbH', 'DE123456789')
 *     ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
 *     ->withBuyer('Kunde AG')
 *     ->withBuyerAddress('Kundenweg 2', '54321', 'München')
 *     ->addLine('Beratungsleistung', 10, 150.00, 19.0)
 *     ->build();
 * ```
 */
final class ERechnungDocumentBuilder {
    use ErrorLog;

    use MoneyInputTrait;
    private string $id;
    private DateTimeImmutable $issueDate;
    private InvoiceType $invoiceType = InvoiceType::INVOICE;
    private CurrencyCode $currency = CurrencyCode::Euro;
    private ERechnungProfile $profile = ERechnungProfile::EN16931;

    private ?string $sellerName = null;
    private ?string $sellerVatId = null;
    private ?string $sellerTaxId = null;
    private ?PostalAddress $sellerAddress = null;
    private ?string $sellerContactName = null;
    private ?string $sellerContactPhone = null;
    private ?string $sellerContactEmail = null;
    private ?string $sellerIban = null;
    private ?string $sellerBic = null;
    private ?string $sellerBankName = null;
    private ?string $sellerAccountHolderName = null;
    private ?string $sellerEndpointId = null;
    private ?string $sellerEndpointScheme = null;
    private ?string $sellerIdentifier = null;
    private ?string $sellerIdentifierScheme = null;
    private ?string $sellerLegalRegistrationId = null;
    private ?string $sellerLegalRegistrationScheme = null;

    private ?string $buyerName = null;
    private ?string $buyerVatId = null;
    private ?PostalAddress $buyerAddress = null;
    private ?string $buyerEndpointId = null;
    private ?string $buyerEndpointScheme = null;
    private ?string $buyerLegalRegistrationId = null;
    private ?string $buyerLegalRegistrationScheme = null;

    private ?Party $deliveryParty = null;
    private ?Party $payee = null;

    private ?DateTimeImmutable $dueDate = null;
    private ?DateTimeImmutable $taxPointDate = null;
    private ?DateTimeImmutable $deliveryDate = null;
    private ?string $buyerReference = null;
    private ?string $orderReference = null;
    private ?string $contractReference = null;
    private ?string $projectReference = null;
    private ?PaymentMeansCode $paymentMeansCode = null;
    private ?PaymentTerms $paymentTerms = null;
    private ?DirectDebit $directDebit = null;
    private ?Money $prepaidAmount = null;
    private ?string $precedingInvoiceReference = null;
    private ?string $remittanceInformation = null;
    private ?string $taxExemptionReason = null;
    private ?string $taxExemptionReasonCode = null;

    /** @var array<string, array{category: TaxCategory, reason: string, code: ?string}> */
    private array $categoryTaxExemptions = [];

    /** @var InvoiceLine[] */
    private array $lines = [];

    /**
     * Nachlässe und Zuschläge; Kategorie, Satz und Prozentbasis stehen erst mit allen Positionen fest.
     *
     * @var list<array{label: string, category: ?TaxCategory, percent: ?float, create: Closure(TaxCategory, float, Money): AllowanceCharge}>
     */
    private array $allowanceCharges = [];

    /** @var string[] */
    private array $notes = [];

    /** @var SupportingDocument[] */
    private array $supportingDocuments = [];

    private ?Period $invoicingPeriod = null;
    private ?string $invoicedObjectIdentifier = null;
    private ?string $invoicedObjectScheme = null;

    private int $lineCounter = 0;

    private function __construct(string $id) {
        $this->id = $id;
        $this->issueDate = new DateTimeImmutable;
    }

    /**
     * Creates a new builder for an invoice.
     */
    public static function create(string $id): self {
        return new self($id);
    }

    /**
     * Creates a builder for an XRechnung invoice; the Leitweg-ID (BT-10) is
     * normalized by {@see LeitwegId::normalize()}, not checked.
     */
    public static function xrechnung(string $id, string $leitwegId): self {
        return (new self($id))
            ->withProfile(ERechnungProfile::XRECHNUNG)
            ->withBuyerReference(LeitwegId::normalize($leitwegId));
    }

    /**
     * Creates a builder for a ZUGFeRD invoice.
     */
    public static function zugferd(string $id, ERechnungProfile $profile = ERechnungProfile::EN16931): self {
        return (new self($id))->withProfile($profile);
    }

    /**
     * Creates a builder for a credit note.
     */
    public static function creditNote(string $id, string $precedingInvoiceReference): self {
        return (new self($id))
            ->withInvoiceType(InvoiceType::CREDIT_NOTE)
            ->withPrecedingInvoiceReference($precedingInvoiceReference);
    }

    // === Invoice metadata ===

    public function withIssueDate(DateTimeImmutable $date): self {
        $this->issueDate = $date;
        return $this;
    }

    public function withInvoiceType(InvoiceType $type): self {
        $this->invoiceType = $type;
        return $this;
    }

    protected function documentCurrency(): CurrencyCode {
        return $this->currency;
    }

    public function withCurrency(CurrencyCode $currency): self {
        $this->currency = $currency;
        return $this;
    }

    public function withProfile(ERechnungProfile $profile): self {
        $this->profile = $profile;
        return $this;
    }

    public function withDueDate(DateTimeImmutable $date): self {
        $this->dueDate = $date;
        return $this;
    }

    public function withTaxPointDate(DateTimeImmutable $date): self {
        $this->taxPointDate = $date;
        return $this;
    }

    public function withDeliveryDate(DateTimeImmutable $date): self {
        $this->deliveryDate = $date;
        return $this;
    }

    public function withBuyerReference(string $reference): self {
        $this->buyerReference = $reference;
        return $this;
    }

    public function withOrderReference(string $reference): self {
        $this->orderReference = $reference;
        return $this;
    }

    public function withContractReference(string $reference): self {
        $this->contractReference = $reference;
        return $this;
    }

    public function withProjectReference(string $reference): self {
        $this->projectReference = $reference;
        return $this;
    }

    public function withPrecedingInvoiceReference(string $reference): self {
        $this->precedingInvoiceReference = $reference;
        return $this;
    }

    /**
     * Invoicing period (BG-14); at least one date is required (BR-CO-19).
     */
    public function withInvoicingPeriod(?DateTimeImmutable $start, ?DateTimeImmutable $end = null): self {
        $this->invoicingPeriod = new Period($start, $end);
        return $this;
    }

    /**
     * Invoiced object identifier (BT-18) with optional scheme (BT-18-1, UNTDID 1153).
     */
    public function withInvoicedObject(string $identifier, ?string $scheme = null): self {
        $this->invoicedObjectIdentifier = $identifier;
        $this->invoicedObjectScheme = $scheme;
        return $this;
    }

    /**
     * Additional supporting document (BG-24), e.g. a timesheet as PDF.
     */
    public function addSupportingDocument(SupportingDocument $document): self {
        $this->supportingDocuments[] = $document;
        return $this;
    }

    // === Seller ===

    public function withSeller(string $name, string $vatId, ?string $taxId = null): self {
        $this->sellerName = $name;
        $this->sellerVatId = $vatId;
        $this->sellerTaxId = $taxId;
        return $this;
    }

    public function withSellerAddress(
        string $street,
        string $postalCode,
        string $city,
        CountryCode|string|null $country = null,
        ?string $additionalLine = null
    ): self {
        $this->sellerAddress = new PostalAddress(
            streetName: $street,
            additionalStreetName: $additionalLine,
            postalCode: $postalCode,
            city: $city,
            country: $country ?? CountryCode::Germany
        );
        return $this;
    }

    public function withSellerContact(string $name, ?string $phone = null, ?string $email = null): self {
        $this->sellerContactName = $name;
        $this->sellerContactPhone = $phone;
        $this->sellerContactEmail = $email;
        return $this;
    }

    public function withSellerBankAccount(
        string $iban,
        ?string $bic = null,
        ?string $bankName = null,
        ?string $accountHolderName = null
    ): self {
        $this->sellerIban = $iban;
        $this->sellerBic = $bic;
        $this->sellerBankName = $bankName;
        $this->sellerAccountHolderName = $accountHolderName;
        return $this;
    }

    public function withSellerEndpoint(string $endpointId, string $scheme = '0204'): self {
        $this->sellerEndpointId = $endpointId;
        $this->sellerEndpointScheme = $scheme;
        return $this;
    }

    /**
     * Verkäuferkennung (BT-29), optional mit ISO-6523-Schema.
     *
     * EN 16931 verlangt BT-29, BT-30 oder die USt-IdNr. BT-31 (BR-CO-26).
     * Wer keine USt-IdNr. hat — typisch der Kleinunternehmer nach § 19 UStG —,
     * erfüllt die Regel über diese Kennung, etwa mit der Steuernummer.
     */
    public function withSellerIdentifier(string $identifier, ?string $scheme = null): self {
        $this->sellerIdentifier = $identifier;
        $this->sellerIdentifierScheme = $scheme;
        return $this;
    }

    /**
     * Rechtliche Registrierung des Verkäufers (BT-30), etwa die
     * Handelsregisternummer, optional mit ISO-6523-Schema (BT-30-1).
     */
    public function withSellerLegalRegistration(string $identifier, ?string $scheme = null): self {
        $this->sellerLegalRegistrationId = $identifier;
        $this->sellerLegalRegistrationScheme = $scheme;
        return $this;
    }

    // === Buyer ===

    public function withBuyer(string $name, ?string $vatId = null): self {
        $this->buyerName = $name;
        $this->buyerVatId = $vatId;
        return $this;
    }

    public function withBuyerAddress(
        string $street,
        string $postalCode,
        string $city,
        CountryCode|string|null $country = null,
        ?string $additionalLine = null
    ): self {
        $this->buyerAddress = new PostalAddress(
            streetName: $street,
            additionalStreetName: $additionalLine,
            postalCode: $postalCode,
            city: $city,
            country: $country ?? CountryCode::Germany
        );
        return $this;
    }

    public function withBuyerEndpoint(string $endpointId, string $scheme = '0204'): self {
        $this->buyerEndpointId = $endpointId;
        $this->buyerEndpointScheme = $scheme;
        return $this;
    }

    /**
     * Rechtliche Registrierung des Käufers (BT-47), optional mit
     * ISO-6523-Schema (BT-47-1). Bei Steuerschuldumkehr (§ 13b UStG) an einen
     * Käufer ohne USt-IdNr. ersetzt sie BT-48 (BR-AE-02 bis BR-AE-04).
     */
    public function withBuyerLegalRegistration(string $identifier, ?string $scheme = null): self {
        $this->buyerLegalRegistrationId = $identifier;
        $this->buyerLegalRegistrationScheme = $scheme;
        return $this;
    }

    /**
     * Sets buyer with Leitweg-ID (for XRechnung) as electronic address (BT-49)
     * and buyer reference (BT-10), normalized by {@see LeitwegId::normalize()}.
     * {@see \ERechnungToolkit\Validators\DocumentRulesValidator} warns about an invalid one.
     */
    public function withBuyerLeitwegId(string $leitwegId): self {
        $leitwegId = LeitwegId::normalize($leitwegId);
        $this->buyerEndpointId = $leitwegId;
        $this->buyerEndpointScheme = LeitwegId::ICD;
        $this->buyerReference = $leitwegId;
        return $this;
    }

    // === Delivery ===

    /**
     * Lieferanschrift (BG-15) mit Lieferland (BT-80), optional mit dem Namen
     * des Empfängers (BT-70). Ersetzt eine zuvor gesetzte Lieferpartei.
     *
     * Das Lieferland ist Pflicht (BR-57) und bei innergemeinschaftlicher
     * Lieferung gefordert (BR-IC-12); XRechnung verlangt zur Anschrift auch Ort
     * und Postleitzahl (BR-DE-10, BR-DE-11).
     *
     * @throws \InvalidArgumentException if the country is no ISO 3166-1 alpha-2 code
     */
    public function withDeliveryAddress(
        ?string $street,
        ?string $postalCode,
        ?string $city,
        CountryCode|string $country,
        ?string $additionalLine = null,
        ?string $name = null
    ): self {
        if (is_string($country) && CountryCode::tryFrom($country) === null) {
            self::logErrorAndThrow(\InvalidArgumentException::class, "Deliver to country code (BT-80) is no ISO 3166-1 alpha-2 code: {$country}");
        }
        $this->deliveryParty = new Party(
            name: $name ?? '',
            postalAddress: new PostalAddress(
                streetName: $street,
                additionalStreetName: $additionalLine,
                postalCode: $postalCode,
                city: $city,
                country: $country
            )
        );
        return $this;
    }

    /**
     * Lieferpartei (BG-13): Name (BT-70), Ortskennung aus der Parteikennung
     * mit Schema (BT-71) und Anschrift (BG-15). Ein leerer Name entfällt.
     */
    public function withDeliveryParty(Party $party): self {
        $this->deliveryParty = $party;
        return $this;
    }

    // === Payment ===

    /**
     * Zahlungsempfänger (BG-10), wenn er vom Verkäufer abweicht, etwa eine
     * Factoring-Bank. Trägt er eine Bankverbindung, wird diese ausgewiesen statt
     * der des Verkäufers.
     */
    public function withPayee(Party $payee): self {
        $this->payee = $payee;
        return $this;
    }

    public function withPaymentMeans(PaymentMeansCode $code): self {
        $this->paymentMeansCode = $code;
        return $this;
    }

    public function withPaymentTerms(PaymentTerms $terms): self {
        $this->paymentTerms = $terms;
        return $this;
    }

    public function withPaymentTermsNet30(): self {
        $this->paymentTerms = PaymentTerms::net30();
        return $this;
    }

    public function withPaymentTermsSkonto(int $skontoDays, float $skontoPercent, int $netDays = 30): self {
        $this->paymentTerms = PaymentTerms::withSkonto($skontoDays, $skontoPercent, $netDays);
        return $this;
    }

    /**
     * SEPA-Lastschrift (BT-81 = 59, BG-19). XRechnung verlangt neben dem Mandat
     * auch Gläubigerkennung und belastetes Konto (BR-DE-30, BR-DE-31); fehlen sie,
     * warnt {@see \ERechnungToolkit\Validators\DocumentRulesValidator}.
     *
     * @param string $mandateReference Mandatsreferenz (BT-89)
     * @param string|null $creditorId Gläubiger-Identifikationsnummer (BT-90)
     * @param string|null $debitedIban IBAN des Käufers, von der eingezogen wird (BT-91)
     */
    public function withSepaDirectDebit(string $mandateReference, ?string $creditorId = null, ?string $debitedIban = null): self {
        $this->paymentMeansCode = PaymentMeansCode::SEPA_DIRECT_DEBIT;
        $this->paymentTerms = PaymentTerms::sepaDirectDebit($mandateReference);
        $this->directDebit = new DirectDebit($mandateReference, $creditorId, $debitedIban);
        return $this;
    }

    /**
     * Vorauszahlung (BT-113), etwa angerechnete Abschläge; sie mindert den Zahlbetrag (BT-115).
     */
    public function withPrepaidAmount(Money|string|float $amount): self {
        $this->prepaidAmount = $this->toMoney($amount);
        return $this;
    }

    public function withSepaCreditTransfer(): self {
        $this->paymentMeansCode = PaymentMeansCode::SEPA_CREDIT_TRANSFER;
        return $this;
    }

    /**
     * Sets the remittance information / Verwendungszweck (BT-83).
     *
     * Emitted as cbc:PaymentID in the UBL PaymentMeans and as
     * ram:PaymentReference in the CII settlement.
     */
    public function withRemittanceInformation(string $reference): self {
        $this->remittanceInformation = $reference;
        return $this;
    }

    /**
     * Sets the VAT exemption reason (BT-120) and optional reason code (BT-121).
     *
     * Applied to exempt / reverse-charge / zero-rated tax categories
     * (e.g. §19 Kleinunternehmer, category E/AE) and emitted as
     * cbc:TaxExemptionReason (+ cbc:TaxExemptionReasonCode) in UBL and as
     * ram:ExemptionReason (+ ram:ExemptionReasonCode) in CII.
     */
    public function withTaxExemptionReason(string $reason, ?string $code = null): self {
        $this->taxExemptionReason = $reason;
        $this->taxExemptionReasonCode = $code;
        return $this;
    }

    /**
     * Befreiungsgrund (BT-120) und optionaler Code (BT-121) für den
     * Steueraufriss einer Kategorie; er geht {@see withTaxExemptionReason()} vor.
     *
     * Nur E, AE, K, G und O tragen einen Grund; S, Z, L und M bleiben ohne
     * (BR-S-10, BR-Z-10, BR-AF-10, BR-AG-10).
     *
     * @throws \InvalidArgumentException for a category that carries no exemption reason
     */
    public function withTaxExemptionReasonFor(TaxCategory $category, string $reason, ?string $code = null): self {
        if (!$category->requiresExemptionReason()) {
            self::logErrorAndThrow(\InvalidArgumentException::class, "VAT category {$category->value} carries no exemption reason (BR-S-10, BR-Z-10, BR-AF-10, BR-AG-10)");
        }
        $this->categoryTaxExemptions[$category->value] = ['category' => $category, 'reason' => $reason, 'code' => $code];
        return $this;
    }

    // === Lines ===

    /**
     * Adds an invoice line. The unit price (BT-146) keeps its own decimals; the
     * net amount (BT-131) is quantity x price / base quantity, rounded once.
     *
     * @param float|null $taxPercent Steuersatz (BT-152); null = der übliche der Kategorie, siehe {@see TaxCategory::rateFor()}
     * @param float|null $baseQuantity Preisbasismenge (BT-149), etwa 100 bei einem Preis je 100 Stück
     * @throws \InvalidArgumentException wenn die Kategorie den Satz nicht zulässt
     */
    public function addLine(
        string $itemName,
        float $quantity,
        Money|string|float $unitPrice,
        ?float $taxPercent = null,
        UnitCode|string|null $unitCode = null,
        ?TaxCategory $taxCategory = null,
        ?string $itemDescription = null,
        ?string $sellersItemId = null,
        ?float $baseQuantity = null
    ): self {
        $this->lineCounter++;
        $price = $this->toUnitPrice($unitPrice);
        $taxCategory ??= TaxCategory::STANDARD;
        $line = new InvoiceLine(
            id: (string) $this->lineCounter,
            quantity: $quantity,
            unitCode: UnitCode::requireCode($unitCode ?? UnitCode::PIECE),
            netAmount: LineAmountCalculator::netAmount($price, $quantity, $baseQuantity),
            itemName: $itemName,
            unitPrice: $price,
            taxCategory: $taxCategory,
            taxPercent: $taxCategory->rateFor($taxPercent),
            itemDescription: $itemDescription,
            sellersItemId: $sellersItemId,
            baseQuantity: $baseQuantity
        );
        $this->lines[] = $line;
        return $this;
    }

    /**
     * Adds a service line (hours-based).
     */
    public function addServiceLine(
        string $description,
        float $hours,
        float $hourlyRate,
        float $taxPercent = 19.0
    ): self {
        return $this->addLine($description, $hours, $hourlyRate, $taxPercent, UnitCode::HOUR);
    }

    /**
     * Adds a lump sum line.
     */
    public function addLumpSumLine(
        string $description,
        float $amount,
        float $taxPercent = 19.0
    ): self {
        return $this->addLine($description, 1.0, $amount, $taxPercent, UnitCode::LUMP_SUM);
    }

    /**
     * Adds an existing invoice line.
     */
    public function addInvoiceLine(InvoiceLine $line): self {
        $this->lines[] = $line;
        return $this;
    }

    // === Allowances and Charges ===
    //
    // Ohne Angabe gelten Kategorie und Satz der Positionen; {@see build()} löst sie
    // auf und lehnt ab, was sich nicht eindeutig zuordnen lässt.

    /**
     * Adds a document-level discount.
     */
    public function addDiscount(
        Money|string|float $amount,
        string $reason = 'Rabatt',
        ?float $taxPercent = null,
        ?TaxCategory $taxCategory = null
    ): self {
        $money = $this->toMoney($amount);
        return $this->addAllowanceCharge(
            "Nachlass \"{$reason}\"",
            $taxCategory,
            $taxPercent,
            static fn (TaxCategory $category, float $percent): AllowanceCharge => AllowanceCharge::discount($money, $reason, null, $category, $percent)
        );
    }

    /**
     * Adds a percentage-based discount on the sum of all lines, also of those added later.
     */
    public function addPercentageDiscount(
        float $percentage,
        string $reason = 'Rabatt',
        ?float $taxPercent = null,
        ?TaxCategory $taxCategory = null
    ): self {
        return $this->addAllowanceCharge(
            "Nachlass \"{$reason}\"",
            $taxCategory,
            $taxPercent,
            static fn (TaxCategory $category, float $percent, Money $lineTotal): AllowanceCharge => AllowanceCharge::percentageDiscount($lineTotal, $percentage, $reason, null, $category, $percent)
        );
    }

    /**
     * Adds shipping/freight charges.
     */
    public function addShipping(Money|string|float $amount, ?float $taxPercent = null, ?TaxCategory $taxCategory = null): self {
        $money = $this->toMoney($amount);
        return $this->addAllowanceCharge(
            'Versandkosten',
            $taxCategory,
            $taxPercent,
            static fn (TaxCategory $category, float $percent): AllowanceCharge => AllowanceCharge::shipping($money, $category, $percent)
        );
    }

    /**
     * Adds packing charges.
     */
    public function addPacking(Money|string|float $amount, ?float $taxPercent = null, ?TaxCategory $taxCategory = null): self {
        $money = $this->toMoney($amount);
        return $this->addAllowanceCharge(
            'Verpackungskosten',
            $taxCategory,
            $taxPercent,
            static fn (TaxCategory $category, float $percent): AllowanceCharge => AllowanceCharge::packing($money, $category, $percent)
        );
    }

    /**
     * @param Closure(TaxCategory, float, Money): AllowanceCharge $create
     */
    private function addAllowanceCharge(string $label, ?TaxCategory $category, ?float $percent, Closure $create): self {
        $this->allowanceCharges[] = ['label' => $label, 'category' => $category, 'percent' => $percent, 'create' => $create];
        return $this;
    }

    /**
     * Steuerkategorie und Satz eines Nachlasses oder Zuschlags: was dazu
     * angegeben ist, sonst das der Positionen. Tragen sie Verschiedenes, gilt der
     * Regelsatz, wenn er vorkommt.
     *
     * @return array{TaxCategory, float}
     * @throws \InvalidArgumentException wenn die Zuordnung nicht eindeutig ist
     */
    private function resolveTax(string $label, ?TaxCategory $category, ?float $percent): array {
        $candidates = [];
        foreach ($this->lines as $line) {
            $lineCategory = TaxCategory::tryFrom($line->getTaxCategoryCode());
            if ($lineCategory === null || ($category !== null && $lineCategory !== $category)) {
                continue;
            }
            $linePercent = $lineCategory->hasRate() ? $line->getTaxPercent() : 0.0;
            if ($percent === null || $linePercent === $percent) {
                $candidates["{$lineCategory->value}_{$linePercent}"] = [$lineCategory, $linePercent];
            }
        }

        if (count($candidates) === 1) {
            return reset($candidates);
        }
        if ($candidates === [] && ($category !== null || $percent !== 0.0)) {
            $category ??= TaxCategory::STANDARD;

            return [$category, $category->rateFor($percent)];
        }

        $standard = TaxCategory::STANDARD;

        return $candidates["{$standard->value}_{$standard->defaultRate()}"]
            ?? self::logErrorAndThrow(\InvalidArgumentException::class, "{$label}: Steuerkategorie und Satz ergeben sich nicht eindeutig aus den Positionen und müssen angegeben werden");
    }

    // === Notes ===

    /**
     * Adds a note to the invoice.
     *
     * @param string $note The note text
     * @param NoteSubjectCode|null $subjectCode Optional subject code (UNTDID 4451) for categorization
     */
    public function addNote(string $note, ?NoteSubjectCode $subjectCode = null): self {
        if ($subjectCode !== null) {
            $this->notes[] = NoteSubjectCode::formatNote($note, $subjectCode);
        } else {
            $this->notes[] = $note;
        }
        return $this;
    }

    // === Build ===

    /**
     * Builds the E-Rechnung document.
     *
     * @throws \InvalidArgumentException If required fields are missing or the tax
     *     category of an allowance or charge is ambiguous.
     */
    public function build(): Document {
        // Validate required fields
        if ($this->sellerName === null) {
            $this->logError('Seller name is required');
            throw new \InvalidArgumentException('Seller name is required');
        }
        if ($this->buyerName === null) {
            $this->logError('Buyer name is required');
            throw new \InvalidArgumentException('Buyer name is required');
        }

        $sellerName = $this->sellerName;
        $buyerName = $this->buyerName;

        $this->logDebug('Building E-Rechnung document', ['id' => $this->id, 'profile' => $this->profile->name]);

        // Build seller party
        $seller = new Party(
            name: $sellerName,
            postalAddress: $this->sellerAddress,
            vatId: $this->sellerVatId,
            taxRegistrationId: $this->sellerTaxId,
            legalEntityId: $this->sellerIdentifier,
            legalEntityScheme: $this->sellerIdentifierScheme,
            endpointId: $this->sellerEndpointId,
            endpointScheme: $this->sellerEndpointScheme,
            contactName: $this->sellerContactName,
            contactPhone: $this->sellerContactPhone,
            contactEmail: $this->sellerContactEmail,
            iban: $this->sellerIban,
            bic: $this->sellerBic,
            bankName: $this->sellerBankName,
            paymentAccountName: $this->sellerAccountHolderName,
            legalRegistrationId: $this->sellerLegalRegistrationId,
            legalRegistrationScheme: $this->sellerLegalRegistrationScheme
        );

        // Build buyer party
        $buyer = new Party(
            name: $buyerName,
            postalAddress: $this->buyerAddress,
            vatId: $this->buyerVatId,
            endpointId: $this->buyerEndpointId,
            endpointScheme: $this->buyerEndpointScheme,
            legalRegistrationId: $this->buyerLegalRegistrationId,
            legalRegistrationScheme: $this->buyerLegalRegistrationScheme
        );

        // Create document
        $document = new Document(
            id: $this->id,
            issueDate: $this->issueDate,
            invoiceType: $this->invoiceType,
            seller: $seller,
            buyer: $buyer,
            currency: $this->currency,
            profile: $this->profile,
            dueDate: $this->dueDate,
            taxPointDate: $this->taxPointDate,
            buyerReference: $this->buyerReference,
            orderReference: $this->orderReference,
            contractReference: $this->contractReference,
            projectReference: $this->projectReference,
            paymentMeansCode: $this->paymentMeansCode,
            paymentTerms: $this->paymentTerms,
            payee: $this->payee,
            deliveryParty: $this->deliveryParty,
            deliveryDate: $this->deliveryDate,
            precedingInvoiceReference: $this->precedingInvoiceReference
        );

        // Add lines
        foreach ($this->lines as $line) {
            $document->addLine($line);
        }

        // Add allowances/charges
        $lineTotal = Money::sum(array_map(fn (InvoiceLine $line): Money => $line->getNetAmount(), $this->lines), $this->currency);
        foreach ($this->allowanceCharges as $pending) {
            [$category, $percent] = $this->resolveTax($pending['label'], $pending['category'], $pending['percent']);
            $document->addAllowanceCharge($pending['create']($category, $percent, $lineTotal));
        }
        if ($this->prepaidAmount !== null) {
            $document->setPrepaidAmount($this->prepaidAmount);
        }
        $document->setDirectDebit($this->directDebit);

        // Add notes
        foreach ($this->notes as $note) {
            $document->addNote($note);
        }

        // Remittance information (BT-83)
        if ($this->remittanceInformation !== null) {
            $document->setRemittanceInformation($this->remittanceInformation);
        }

        $document->setInvoicingPeriod($this->invoicingPeriod);
        if ($this->invoicedObjectIdentifier !== null) {
            $document->setInvoicedObject($this->invoicedObjectIdentifier, $this->invoicedObjectScheme);
        }
        foreach ($this->supportingDocuments as $supportingDocument) {
            $document->addSupportingDocument($supportingDocument);
        }

        // VAT exemption reasons (BT-120/BT-121) - each call recalculates, so the
        // reasons reach the tax subtotals.
        if ($this->taxExemptionReason !== null) {
            $document->setTaxExemption($this->taxExemptionReason, $this->taxExemptionReasonCode);
        }
        foreach ($this->categoryTaxExemptions as $exemption) {
            $document->setTaxExemptionFor($exemption['category'], $exemption['reason'], $exemption['code']);
        }

        return $document;
    }
}
