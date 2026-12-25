<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ERechnungParser.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Parsers;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use ERechnungToolkit\Entities\{AllowanceCharge, Document, InvoiceLine, MonetaryTotal, Party, PaymentTerms, Period, PostalAddress, SupportingDocument, TaxSubtotal, TaxTotal};
use ERechnungToolkit\Enums\{AllowanceChargeReasonCode, ERechnungProfile, InvoiceType, PaymentMeansCode, TaxCategory, UnitCode};
use ERechnungToolkit\Exceptions\{MalformedXmlException, UnsupportedFormatException};
use ERechnungToolkit\Helper\{DecimalText, LineAmountCalculator};
use ERechnungToolkit\Traits\CodeReadingTrait;
use ERRORToolkit\Traits\ErrorLog;
use Exception;
use InvalidArgumentException;
use RuntimeException;

/**
 * Parser for E-Rechnung XML documents.
 *
 * Supports:
 * - UBL 2.1 (Universal Business Language) - XRechnung
 * - UN/CEFACT CII D16B (Cross Industry Invoice) - ZUGFeRD 2.x/Factur-X
 * - ZUGFeRD 1.0 (CrossIndustryDocument, 2014) - read-only legacy dialect of CII
 */
final class ERechnungParser {
    use CodeReadingTrait;
    use ErrorLog;

    private const UBL_NS = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const UBL_CN_NS = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
    private const CAC_NS = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const CBC_NS = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    private const CII_NS = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
    private const RAM_NS = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
    private const UDT_NS = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';

    // ZUGFeRD 1.0 (2014): CII-D09B-Dialekt mit eigenem Wurzelelement; wird nur gelesen.
    private const ZF1_NS = 'urn:ferd:CrossIndustryDocument:invoice:1p0';
    private const ZF1_RAM_NS = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:12';
    private const ZF1_UDT_NS = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:15';

    /** Elementnamen, in denen sich CII D16B (ZUGFeRD 2.x/Factur-X) und ZUGFeRD 1.0 unterscheiden. */
    private const CII_PATHS = [
        'root' => 'rsm:CrossIndustryInvoice',
        'context' => 'rsm:ExchangedDocumentContext',
        'header' => 'rsm:ExchangedDocument',
        'transaction' => 'rsm:SupplyChainTradeTransaction',
        'agreement' => 'ram:ApplicableHeaderTradeAgreement',
        'delivery' => 'ram:ApplicableHeaderTradeDelivery',
        'settlement' => 'ram:ApplicableHeaderTradeSettlement',
        'summation' => 'ram:SpecifiedTradeSettlementHeaderMonetarySummation',
        'percent' => 'ram:RateApplicablePercent',
        'referenceId' => 'ram:IssuerAssignedID',
        'lineAgreement' => 'ram:SpecifiedLineTradeAgreement',
        'lineDelivery' => 'ram:SpecifiedLineTradeDelivery',
        'lineSettlement' => 'ram:SpecifiedLineTradeSettlement',
        'lineSummation' => 'ram:SpecifiedTradeSettlementLineMonetarySummation',
    ];

    private const ZF1_PATHS = [
        'root' => 'rsm:CrossIndustryDocument',
        'context' => 'rsm:SpecifiedExchangedDocumentContext',
        'header' => 'rsm:HeaderExchangedDocument',
        'transaction' => 'rsm:SpecifiedSupplyChainTradeTransaction',
        'agreement' => 'ram:ApplicableSupplyChainTradeAgreement',
        'delivery' => 'ram:ApplicableSupplyChainTradeDelivery',
        'settlement' => 'ram:ApplicableSupplyChainTradeSettlement',
        'summation' => 'ram:SpecifiedTradeSettlementMonetarySummation',
        'percent' => 'ram:ApplicablePercent',
        'referenceId' => 'ram:ID',
        'lineAgreement' => 'ram:SpecifiedSupplyChainTradeAgreement',
        'lineDelivery' => 'ram:SpecifiedSupplyChainTradeDelivery',
        'lineSettlement' => 'ram:SpecifiedSupplyChainTradeSettlement',
        'lineSummation' => 'ram:SpecifiedTradeSettlementMonetarySummation',
    ];

    /** Kategorien aus ZUGFeRD 1.0 (UNCL5305 samt IC) und ihr Gegenstück: ermäßigt und erhöht sind S mit eigenem Satz. */
    private const ZF1_TAX_CATEGORIES = [
        'IC' => TaxCategory::INTRA_COMMUNITY,
        'AA' => TaxCategory::STANDARD,
        'H' => TaxCategory::STANDARD,
    ];

    private DOMDocument $dom;
    private DOMXPath $xpath;
    private bool $isUbl = false;
    private bool $isCii = false;
    private bool $isZugferd1 = false;
    private bool $isCreditNote = false;

    private int $embeddedAttachments = 0;

    /**
     * @param int|null $maxAttachmentBytes Obergrenze je eingebettetem Anhang (dekodiert); größere bleiben ohne Inhalt
     * @param int|null $maxAttachments Obergrenze der eingebetteten Anhänge; weitere bleiben ohne Inhalt
     */
    public function __construct(
        private readonly ?int $maxAttachmentBytes = null,
        private readonly ?int $maxAttachments = null,
    ) {}

    /** @var array<string, string> */
    private array $cii = self::CII_PATHS;

    /**
     * Parses an E-Rechnung document from XML string.
     */
    public function parse(string $xml): Document {
        $this->notices = [];
        $this->embeddedAttachments = 0;
        $this->dom = new DOMDocument;

        // Suppress warnings and handle errors properly
        $internalErrors = libxml_use_internal_errors(true);
        $loaded = $this->dom->loadXML($xml, LIBXML_NONET);

        if (!$loaded) {
            $errors = libxml_get_errors();
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);

            // Kein XML ist für Eingangskanäle Alltag (PDF oder Text unter XML-Namen) — der Aufrufer entscheidet über den Schweregrad.

            $this->logInfo('Input is not well-formed XML', ['error' => isset($errors[0]) ? trim($errors[0]->message) : null]);

            throw MalformedXmlException::fromLibxml($errors);
        }

        libxml_use_internal_errors($internalErrors);

        $this->detectFormat();
        $this->setupXPath();

        if ($this->isUbl) {
            $this->logDebug('Parsing UBL document', ['isCreditNote' => $this->isCreditNote]);
            return $this->parseUbl();
        } elseif ($this->isCii) {
            $this->logDebug('Parsing CII document');
            return $this->parseCii();
        }

        // Fremdes oder unbekanntes Wurzelelement ist für Eingangskanäle Alltag — der Aufrufer entscheidet über den Schweregrad.
        $root = $this->dom->documentElement;
        $this->logInfo('Unknown E-Rechnung format', ['namespace' => $root?->namespaceURI, 'root' => $root?->localName]);
        throw UnsupportedFormatException::forRoot($root?->namespaceURI, $root?->localName);
    }

    /**
     * Parses an E-Rechnung document from file.
     */
    public function parseFile(string $filePath): Document {
        $this->logDebug('Parsing E-Rechnung from file', ['path' => $filePath]);
        if (!file_exists($filePath)) {
            $this->logErrorAndThrow(InvalidArgumentException::class, "File not found: {$filePath}");
        }

        $xml = file_get_contents($filePath);
        if ($xml === false) {
            $this->logErrorAndThrow(RuntimeException::class, "Failed to read file: {$filePath}");
        }

        return $this->parse($xml);
    }

    /**
     * Detects the XML format (UBL or CII).
     */
    private function detectFormat(): void {
        // Reset format flags for reuse of parser instance
        $this->isUbl = false;
        $this->isCii = false;
        $this->isZugferd1 = false;
        $this->isCreditNote = false;

        $root = $this->dom->documentElement;

        if ($root === null) {
            $this->logErrorAndThrow(RuntimeException::class, 'No root element found in XML document');
        }

        $ns = $root->namespaceURI;
        $localName = $root->localName;

        if ($ns === self::UBL_NS && $localName === 'Invoice') {
            $this->isUbl = true;
            $this->isCreditNote = false;
        } elseif ($ns === self::UBL_CN_NS && $localName === 'CreditNote') {
            $this->isUbl = true;
            $this->isCreditNote = true;
        } elseif ($ns === self::CII_NS && $localName === 'CrossIndustryInvoice') {
            $this->isCii = true;
        } elseif ($ns === self::ZF1_NS && $localName === 'CrossIndustryDocument') {
            $this->isCii = true;
            $this->isZugferd1 = true;
        }
    }

    /**
     * Sets up XPath with namespaces.
     */
    private function setupXPath(): void {
        $this->xpath = new DOMXPath($this->dom);

        if ($this->isUbl) {
            if ($this->isCreditNote) {
                $this->xpath->registerNamespace('ubl', self::UBL_CN_NS);
            } else {
                $this->xpath->registerNamespace('ubl', self::UBL_NS);
            }
            $this->xpath->registerNamespace('cac', self::CAC_NS);
            $this->xpath->registerNamespace('cbc', self::CBC_NS);
        } elseif ($this->isCii) {
            $this->cii = $this->isZugferd1 ? self::ZF1_PATHS : self::CII_PATHS;
            $this->xpath->registerNamespace('rsm', $this->isZugferd1 ? self::ZF1_NS : self::CII_NS);
            $this->xpath->registerNamespace('ram', $this->isZugferd1 ? self::ZF1_RAM_NS : self::RAM_NS);
            $this->xpath->registerNamespace('udt', $this->isZugferd1 ? self::ZF1_UDT_NS : self::UDT_NS);
        }
    }

    /**
     * Parses a UBL document.
     */
    private function parseUbl(): Document {
        $root = $this->isCreditNote ? '/ubl:CreditNote' : '/ubl:Invoice';

        // Basic fields
        $id = $this->getUblValue("{$root}/cbc:ID") ?? '';
        $issueDateStr = $this->getUblValue("{$root}/cbc:IssueDate");
        if ($issueDateStr === null) {
            $this->logErrorAndThrow(RuntimeException::class, 'Missing required cbc:IssueDate');
        }
        $issueDate = new DateTimeImmutable($issueDateStr);

        $typeCode = $this->isCreditNote
            ? $this->getUblValue("{$root}/cbc:CreditNoteTypeCode")
            : $this->getUblValue("{$root}/cbc:InvoiceTypeCode");
        $invoiceType = InvoiceType::fromCode($typeCode ?? '') ?? InvoiceType::INVOICE;

        $currency = $this->readCurrency($this->getUblValue("{$root}/cbc:DocumentCurrencyCode"), 'cbc:DocumentCurrencyCode', [
            $this->attribute($this->firstNode("{$root}/cac:LegalMonetaryTotal/cbc:PayableAmount"), 'currencyID'),
            $this->attribute($this->firstNode("{$root}/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount"), 'currencyID'),
        ]);

        $profileId = $this->getUblValue("{$root}/cbc:CustomizationID");
        $profile = $this->detectProfile($profileId);

        // Seller
        $seller = $this->parseUblParty("{$root}/cac:AccountingSupplierParty/cac:Party");

        // Zahlungsverbindung (BG-17): PayeeFinancialAccount -> Seller-Bankdaten.
        $iban = $this->getUblValue("{$root}/cac:PaymentMeans/cac:PayeeFinancialAccount/cbc:ID");
        if ($iban !== null && $iban !== '') {
            $seller = $seller->withBankingInfo(
                $iban,
                $this->getUblValue("{$root}/cac:PaymentMeans/cac:PayeeFinancialAccount/cac:FinancialInstitutionBranch/cbc:ID")
            );
        }

        // Buyer
        $buyer = $this->parseUblParty("{$root}/cac:AccountingCustomerParty/cac:Party");

        // Create document
        $document = new Document(
            id: $id,
            issueDate: $issueDate,
            invoiceType: $invoiceType,
            seller: $seller,
            buyer: $buyer,
            currency: $currency,
            profile: $profile,
            dueDate: $this->getUblDate("{$root}/cbc:DueDate") ?? $this->getUblDate("{$root}/cac:PaymentMeans/cbc:PaymentDueDate"),
            taxPointDate: $this->getUblDate("{$root}/cbc:TaxPointDate"),
            buyerReference: $this->getUblValue("{$root}/cbc:BuyerReference"),
            orderReference: $this->getUblValue("{$root}/cac:OrderReference/cbc:ID"),
            contractReference: $this->getUblValue("{$root}/cac:ContractDocumentReference/cbc:ID"),
            projectReference: $this->getUblValue("{$root}/cac:ProjectReference/cbc:ID")
                ?? $this->getUblValue("{$root}/cac:AdditionalDocumentReference[cbc:DocumentTypeCode='50']/cbc:ID"),
            paymentMeansCode: $this->parsePaymentMeansCode("{$root}/cac:PaymentMeans/cbc:PaymentMeansCode"),
            paymentTerms: $this->parseUblPaymentTerms("{$root}/cac:PaymentTerms"),
            deliveryParty: $this->parseUblDeliveryParty("{$root}/cac:Delivery"),
            deliveryDate: $this->getUblDate("{$root}/cac:Delivery/cbc:ActualDeliveryDate"),
            precedingInvoiceReference: $this->getUblValue("{$root}/cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID")
        );

        // Verwendungszweck (BT-83).
        $paymentId = $this->getUblValue("{$root}/cac:PaymentMeans/cbc:PaymentID");
        if ($paymentId !== null && $paymentId !== '') {
            $document->setRemittanceInformation($paymentId);
        }

        // Notes
        foreach ($this->nodes("{$root}/cbc:Note") as $noteNode) {
            $document->addNote($noteNode->textContent);
        }

        $this->readUblReferences($document, $root);

        // Allowances/Charges
        foreach ($this->nodes("{$root}/cac:AllowanceCharge") as $acNode) {
            if (!$acNode instanceof DOMElement) {
                continue;
            }
            $document->addAllowanceCharge($this->parseUblAllowanceCharge($acNode, $currency));
        }

        // Lines
        $lineTag = $this->isCreditNote ? 'cac:CreditNoteLine' : 'cac:InvoiceLine';
        foreach ($this->nodes("{$root}/{$lineTag}") as $lineNode) {
            if (!$lineNode instanceof DOMElement) {
                continue;
            }
            $document->addLine($this->parseUblLine($lineNode, $currency));
        }

        // Tax Total
        $taxTotal = $this->parseUblTaxTotal("{$root}/cac:TaxTotal", $currency);
        if ($taxTotal !== null) {
            $document->setTaxTotal($taxTotal);
        }

        // Monetary Total
        $document->setMonetaryTotal($this->parseUblMonetaryTotal("{$root}/cac:LegalMonetaryTotal", $currency));

        return $document;
    }

    /**
     * Parses a CII document.
     */
    private function parseCii(): Document {
        $p = $this->cii;
        $root = "/{$p['root']}";
        $header = "{$root}/{$p['header']}";
        $transaction = "{$root}/{$p['transaction']}";
        $agreement = "{$transaction}/{$p['agreement']}";
        $settlement = "{$transaction}/{$p['settlement']}";

        // Basic fields
        $id = $this->getCiiValue("{$header}/ram:ID") ?? '';

        $issueDateStr = $this->getCiiValue("{$header}/ram:IssueDateTime/udt:DateTimeString");
        $issueDate = $this->parseCiiDate($issueDateStr);
        if ($issueDate === null) {
            $this->logErrorAndThrow(RuntimeException::class, 'Missing or invalid ram:IssueDateTime');
        }

        $typeCode = $this->getCiiValue("{$header}/ram:TypeCode");
        $invoiceType = InvoiceType::fromCode($typeCode ?? '') ?? InvoiceType::INVOICE;
        $this->isCreditNote = $invoiceType->isCredit();

        $profileId = $this->getCiiValue("{$root}/{$p['context']}/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID");
        $profile = $this->detectProfile($profileId);

        $currency = $this->readCurrency($this->getCiiValue("{$settlement}/ram:InvoiceCurrencyCode"), 'ram:InvoiceCurrencyCode', [
            $this->attribute($this->firstNode("{$settlement}/{$this->cii['summation']}/ram:TaxTotalAmount"), 'currencyID'),
            $this->attribute($this->firstNode("{$settlement}/{$this->cii['summation']}/ram:GrandTotalAmount"), 'currencyID'),
        ]);

        // Seller
        $seller = $this->parseCiiParty("{$agreement}/ram:SellerTradeParty");

        // Zahlungsverbindung (BG-17): PayeePartyCreditorFinancialAccount -> Seller-Bankdaten.
        $iban = $this->getCiiValue("{$settlement}/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeePartyCreditorFinancialAccount/ram:IBANID");
        if ($iban !== null && $iban !== '') {
            $seller = $seller->withBankingInfo(
                $iban,
                $this->getCiiValue("{$settlement}/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID")
            );
        }

        // Buyer
        $buyer = $this->parseCiiParty("{$agreement}/ram:BuyerTradeParty");

        // Payment means
        $paymentCode = $this->getCiiValue("{$settlement}/ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode");

        // Due date
        $dueDateStr = $this->getCiiValue("{$settlement}/ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString");

        // Zahlungsbedingungen (BT-20) inkl. Skonto aus der BR-DE-18-Note.
        $paymentTermsNote = $this->getCiiValue("{$settlement}/ram:SpecifiedTradePaymentTerms/ram:Description");

        // Delivery date
        $deliveryDateStr = $this->getCiiValue("{$transaction}/{$p['delivery']}/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString");

        // Create document
        $document = new Document(
            id: $id,
            issueDate: $issueDate,
            invoiceType: $invoiceType,
            seller: $seller,
            buyer: $buyer,
            currency: $currency,
            profile: $profile,
            dueDate: $dueDateStr ? $this->parseCiiDate($dueDateStr) : null,
            buyerReference: $this->getCiiValue("{$agreement}/ram:BuyerReference"),
            orderReference: $this->getCiiValue("{$agreement}/ram:BuyerOrderReferencedDocument/{$p['referenceId']}"),
            contractReference: $this->getCiiValue("{$agreement}/ram:ContractReferencedDocument/{$p['referenceId']}"),
            paymentMeansCode: $paymentCode ? PaymentMeansCode::fromCode($paymentCode) : null,
            paymentTerms: $paymentTermsNote !== null ? $this->paymentTermsFromNote($paymentTermsNote) : null,
            deliveryParty: $this->parseCiiShipToParty("{$transaction}/{$p['delivery']}/ram:ShipToTradeParty"),
            deliveryDate: $deliveryDateStr ? $this->parseCiiDate($deliveryDateStr) : null,
            precedingInvoiceReference: $this->getCiiValue("{$settlement}/ram:InvoiceReferencedDocument/{$p['referenceId']}")
        );

        // Verwendungszweck (BT-83).
        $paymentReference = $this->getCiiValue("{$settlement}/ram:PaymentReference");
        if ($paymentReference !== null && $paymentReference !== '') {
            $document->setRemittanceInformation($paymentReference);
        }

        // Notes
        foreach ($this->nodes("{$header}/ram:IncludedNote/ram:Content") as $noteNode) {
            $document->addNote($noteNode->textContent);
        }

        // ZUGFeRD 1.0 führt Referenzen und Zeiträume anders; gelesen wird nur CII D16B.
        if (!$this->isZugferd1) {
            $this->readCiiReferences($document, $agreement, $settlement);
        }

        // Dokument-Rabatte/-Zuschläge (BG-20/BG-21).
        foreach ($this->nodes("{$settlement}/ram:SpecifiedTradeAllowanceCharge") as $acNode) {
            if (!$acNode instanceof DOMElement) {
                continue;
            }
            $document->addAllowanceCharge($this->parseCiiAllowanceCharge($acNode, $currency));
        }

        // Lines
        foreach ($this->nodes("{$transaction}/ram:IncludedSupplyChainTradeLineItem") as $lineNode) {
            if (!$lineNode instanceof DOMElement) {
                continue;
            }
            $document->addLine($this->parseCiiLine($lineNode, $currency));
        }

        // Tax Total
        $taxTotal = $this->parseCiiTaxTotal($settlement, $currency);
        if ($taxTotal !== null) {
            $document->setTaxTotal($taxTotal);
        }

        // Monetary Total
        $document->setMonetaryTotal($this->parseCiiMonetaryTotal("{$settlement}/{$p['summation']}", $currency));

        return $document;
    }

    // === UBL Parser Helpers ===

    /**
     * Liefert den ersten Treffer-Knoten eines XPath-Ausdrucks (mit false-Guard
     * und DOMNameSpaceNode-Filter), sonst null.
     */
    private function firstNode(string $xpath, ?DOMNode $context = null): ?DOMNode {
        $nodes = $this->xpath->query($xpath, $context);
        if ($nodes === false) {
            return null;
        }
        $node = $nodes->item(0);
        return $node instanceof DOMNode ? $node : null;
    }

    /**
     * Liefert den (unbereinigten) Textinhalt des ersten Treffer-Knotens, sonst null.
     */
    private function firstText(string $xpath, ?DOMNode $context = null): ?string {
        return $this->firstNode($xpath, $context)?->textContent;
    }

    /**
     * Liefert die Treffer-Knoten eines XPath-Ausdrucks (mit false-Guard und
     * DOMNameSpaceNode-Filter) als iterierbare Liste.
     *
     * @return list<DOMNode>
     */
    private function nodes(string $xpath, ?DOMNode $context = null): array {
        $nodes = $this->xpath->query($xpath, $context);
        if ($nodes === false) {
            return [];
        }
        $result = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMNode) {
                $result[] = $node;
            }
        }
        return $result;
    }

    private function getUblValue(string $xpath): ?string {
        $node = $this->firstNode($xpath);
        return $node !== null ? trim($node->textContent) : null;
    }

    private function getUblDate(string $xpath): ?DateTimeImmutable {
        $value = $this->getUblValue($xpath);
        if ($value === null) {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }

    private function parseUblParty(string $xpath): Party {
        $name = $this->getUblValue("{$xpath}/cac:PartyName/cbc:Name")
            ?? $this->getUblValue("{$xpath}/cac:PartyLegalEntity/cbc:RegistrationName")
            ?? '';

        $address = $this->parseUblAddress("{$xpath}/cac:PostalAddress");

        // Nach Steuerschema unterscheiden: ohne USt-IdNr. stand sonst die
        // Steuernummer (Schema FC) als USt-IdNr. im Ergebnis. PartyLegalEntity/CompanyID
        // ist die Registernummer (BT-30/BT-47), keine Steuernummer.
        $vatId = $this->getUblValue("{$xpath}/cac:PartyTaxScheme[cac:TaxScheme/cbc:ID='VAT']/cbc:CompanyID");
        $taxId = $this->getUblValue("{$xpath}/cac:PartyTaxScheme[cac:TaxScheme/cbc:ID!='VAT']/cbc:CompanyID");
        $legalRegistrationNode = $this->firstNode("{$xpath}/cac:PartyLegalEntity/cbc:CompanyID");

        $identifier = $this->getUblValue("{$xpath}/cac:PartyIdentification/cbc:ID");
        $identifierNode = $this->firstNode("{$xpath}/cac:PartyIdentification/cbc:ID");
        $identifierScheme = $identifierNode instanceof \DOMElement ? ($identifierNode->getAttribute('schemeID') ?: null) : null;

        $endpointId = $this->getUblValue("{$xpath}/cbc:EndpointID");
        $endpointScheme = null;
        $endpointNode = $this->firstNode("{$xpath}/cbc:EndpointID");
        if ($endpointNode instanceof \DOMElement) {
            $endpointScheme = $endpointNode->getAttribute('schemeID') ?: null;
        }

        $contactName = $this->getUblValue("{$xpath}/cac:Contact/cbc:Name");
        $contactPhone = $this->getUblValue("{$xpath}/cac:Contact/cbc:Telephone");
        $contactEmail = $this->getUblValue("{$xpath}/cac:Contact/cbc:ElectronicMail");

        return new Party(
            name: $name,
            postalAddress: $address,
            vatId: $vatId,
            taxRegistrationId: $taxId,
            legalEntityId: $identifier,
            legalEntityScheme: $identifierScheme,
            endpointId: $endpointId,
            endpointScheme: $endpointScheme,
            contactName: $contactName,
            contactPhone: $contactPhone,
            contactEmail: $contactEmail,
            legalRegistrationId: $legalRegistrationNode !== null ? trim($legalRegistrationNode->textContent) : null,
            legalRegistrationScheme: $this->attribute($legalRegistrationNode, 'schemeID')
        );
    }

    /**
     * Lieferpartei (BG-13): Ortskennung (BT-71), Anschrift (BG-15) und Name (BT-70).
     */
    private function parseUblDeliveryParty(string $xpath): ?Party {
        $locationId = $this->firstNode("{$xpath}/cac:DeliveryLocation/cbc:ID");
        $address = $this->parseUblAddress("{$xpath}/cac:DeliveryLocation/cac:Address");
        $name = $this->getUblValue("{$xpath}/cac:DeliveryParty/cac:PartyName/cbc:Name");
        if ($locationId === null && $address === null && $name === null) {
            return null;
        }

        return new Party(
            name: $name ?? '',
            postalAddress: $address,
            legalEntityId: $locationId !== null ? trim($locationId->textContent) : null,
            legalEntityScheme: $this->attribute($locationId, 'schemeID')
        );
    }

    /**
     * Anschrift ab dem Element, nicht ab der Straße: BT-35, BT-50 und BT-75 sind optional.
     */
    private function parseUblAddress(string $xpath): ?PostalAddress {
        if ($this->firstNode($xpath) === null) {
            return null;
        }

        return new PostalAddress(
            streetName: $this->getUblValue("{$xpath}/cbc:StreetName"),
            additionalStreetName: $this->getUblValue("{$xpath}/cbc:AdditionalStreetName"),
            postalCode: $this->getUblValue("{$xpath}/cbc:PostalZone"),
            city: $this->getUblValue("{$xpath}/cbc:CityName"),
            countrySubdivision: $this->getUblValue("{$xpath}/cbc:CountrySubentity"),
            country: $this->getUblValue("{$xpath}/cac:Country/cbc:IdentificationCode")
        );
    }

    private function parseUblAllowanceCharge(DOMElement $node, CurrencyCode $currency): AllowanceCharge {
        $chargeIndicator = $this->getNodeValue($node, 'cbc:ChargeIndicator') === 'true';
        $amount = $this->getNodeValue($node, 'cbc:Amount');

        $reasonCode = $this->getNodeValue($node, 'cbc:AllowanceChargeReasonCode');
        $reason = $this->getNodeValue($node, 'cbc:AllowanceChargeReason');
        $percentage = $this->getNodeValue($node, 'cbc:MultiplierFactorNumeric');
        $baseAmount = $this->getNodeValue($node, 'cbc:BaseAmount');

        $taxCategoryCode = null;
        $taxPercent = null;
        $taxCatNodes = $this->xpath->query('cac:TaxCategory', $node);
        $taxCatNode = $taxCatNodes !== false ? $taxCatNodes->item(0) : null;
        if ($taxCatNode instanceof DOMElement) {
            $taxCategoryCode = $this->getNodeValue($taxCatNode, 'cbc:ID');
            $taxPercent = $this->getNodeValue($taxCatNode, 'cbc:Percent');
        }

        return new AllowanceCharge(
            chargeIndicator: $chargeIndicator,
            amount: $this->money($amount, $currency),
            reasonCode: $reasonCode ? AllowanceChargeReasonCode::tryFrom($reasonCode) : null,
            reason: $reason,
            baseAmount: Money::ofNullable($baseAmount, $currency),
            percentage: $percentage !== null ? (float) $percentage : null,
            taxCategory: $this->taxCategory($taxCategoryCode, 'Rabatt oder Zuschlag'),
            taxPercent: $taxPercent !== null ? (float) $taxPercent : null
        );
    }

    private function parseUblLine(DOMElement $node, CurrencyCode $currency): InvoiceLine {
        $id = $this->getNodeValue($node, 'cbc:ID') ?? '';

        $qtyTag = $this->isCreditNote ? 'cbc:CreditedQuantity' : 'cbc:InvoicedQuantity';
        $qtyNode = $this->firstNode($qtyTag, $node);
        $quantity = $this->readQuantity($qtyNode?->textContent, $id);
        $unitCode = $qtyNode !== null ? $this->readUnitCode($this->attribute($qtyNode, 'unitCode'), $id) : UnitCode::PIECE;

        $netAmount = $this->money($this->getNodeValue($node, 'cbc:LineExtensionAmount'), $currency);

        $itemName = $this->getNodeValue($node, 'cac:Item/cbc:Name') ?? '';
        $itemDescription = $this->getNodeValue($node, 'cac:Item/cbc:Description');

        $unitPrice = $this->unitPrice($this->getNodeValue($node, 'cac:Price/cbc:PriceAmount'), $currency);

        $taxCategoryCode = $this->getNodeValue($node, 'cac:Item/cac:ClassifiedTaxCategory/cbc:ID');
        $taxPercent = (float) ($this->getNodeValue($node, 'cac:Item/cac:ClassifiedTaxCategory/cbc:Percent') ?? '0');

        $sellersItemId = $this->getNodeValue($node, 'cac:Item/cac:SellersItemIdentification/cbc:ID');
        $buyersItemId = $this->getNodeValue($node, 'cac:Item/cac:BuyersItemIdentification/cbc:ID');

        $line = new InvoiceLine(
            id: $id,
            quantity: $quantity,
            unitCode: $unitCode,
            netAmount: $netAmount,
            itemName: $itemName,
            unitPrice: $unitPrice,
            taxCategory: $this->taxCategory($taxCategoryCode, "Position {$id}") ?? $this->missingTaxCategory("Position {$id}"),
            taxPercent: $taxPercent,
            itemDescription: $itemDescription,
            sellersItemId: $sellersItemId,
            buyersItemId: $buyersItemId,
            note: $this->getNodeValue($node, 'cbc:Note'),
            baseQuantity: $this->baseQuantity($this->getNodeValue($node, 'cac:Price/cbc:BaseQuantity'), $id),
            accountingCost: $this->getNodeValue($node, 'cbc:AccountingCost'),
            period: $this->ublPeriod($this->firstNode('cac:InvoicePeriod', $node)),
            objectIdentifier: $this->getNodeValue($node, "cac:DocumentReference[cbc:DocumentTypeCode='130']/cbc:ID"),
            objectIdentifierScheme: $this->attribute($this->firstNode("cac:DocumentReference[cbc:DocumentTypeCode='130']/cbc:ID", $node), 'schemeID')
        );

        // Positionsrabatte/-zuschläge (BG-27/BG-28).
        foreach ($this->nodes('cac:AllowanceCharge', $node) as $acNode) {
            if ($acNode instanceof DOMElement) {
                $line->addAllowanceCharge($this->parseUblAllowanceCharge($acNode, $currency));
            }
        }

        return $line;
    }

    private function parseUblTaxTotal(string $xpath, CurrencyCode $currency): ?TaxTotal {
        $totalAmount = $this->money($this->getUblValue("{$xpath}/cbc:TaxAmount"), $currency);

        $subtotals = [];
        foreach ($this->nodes("{$xpath}/cac:TaxSubtotal") as $subNode) {
            if (!$subNode instanceof DOMElement) {
                continue;
            }
            $taxableAmount = $this->money($this->getNodeValue($subNode, 'cbc:TaxableAmount'), $currency);
            $taxAmount = $this->money($this->getNodeValue($subNode, 'cbc:TaxAmount'), $currency);
            $categoryCode = $this->getNodeValue($subNode, 'cac:TaxCategory/cbc:ID');
            $percent = (float) ($this->getNodeValue($subNode, 'cac:TaxCategory/cbc:Percent') ?? '0');

            $subtotals[] = new TaxSubtotal(
                taxableAmount: $taxableAmount,
                taxAmount: $taxAmount,
                category: $this->taxCategory($categoryCode, 'Steueraufschlüsselung') ?? $this->missingTaxCategory('Steueraufschlüsselung'),
                percent: $percent,
                exemptionReason: $this->getNodeValue($subNode, 'cac:TaxCategory/cbc:TaxExemptionReason'),
                exemptionReasonCode: $this->getNodeValue($subNode, 'cac:TaxCategory/cbc:TaxExemptionReasonCode')
            );
        }

        if (empty($subtotals) && $totalAmount->isZero()) {
            return null;
        }

        return new TaxTotal($totalAmount, $subtotals);
    }

    private function parseUblMonetaryTotal(string $xpath, CurrencyCode $currency): MonetaryTotal {
        return new MonetaryTotal(
            lineExtensionAmount: $this->money($this->getUblValue("{$xpath}/cbc:LineExtensionAmount"), $currency),
            taxExclusiveAmount: $this->money($this->getUblValue("{$xpath}/cbc:TaxExclusiveAmount"), $currency),
            taxInclusiveAmount: $this->money($this->getUblValue("{$xpath}/cbc:TaxInclusiveAmount"), $currency),
            payableAmount: $this->money($this->getUblValue("{$xpath}/cbc:PayableAmount"), $currency),
            allowanceTotalAmount: $this->money($this->getUblValue("{$xpath}/cbc:AllowanceTotalAmount"), $currency),
            chargeTotalAmount: $this->money($this->getUblValue("{$xpath}/cbc:ChargeTotalAmount"), $currency),
            prepaidAmount: $this->money($this->getUblValue("{$xpath}/cbc:PrepaidAmount"), $currency)
        );
    }

    private function parseUblPaymentTerms(string $xpath): ?PaymentTerms {
        $note = $this->getUblValue("{$xpath}/cbc:Note");
        if ($note === null) {
            return null;
        }
        return $this->paymentTermsFromNote($note);
    }

    /**
     * Skonto-Konditionen aus der BR-DE-18-Note (XRechnung-CIUS:
     * `#SKONTO#TAGE=n#PROZENT=p#`) zusätzlich typisiert bereitstellen.
     */
    private function paymentTermsFromNote(string $note): PaymentTerms {
        if (preg_match('/#SKONTO#TAGE=(\d+)#PROZENT=(\d+(?:[.,]\d+)?)#/', $note, $matches) === 1) {
            return new PaymentTerms(
                note: $note,
                discountPercent: (float) str_replace(',', '.', $matches[2]),
                discountDays: (int) $matches[1]
            );
        }
        return new PaymentTerms(note: $note);
    }

    private function parsePaymentMeansCode(string $xpath): ?PaymentMeansCode {
        $code = $this->getUblValue($xpath);
        if ($code === null) {
            return null;
        }
        return PaymentMeansCode::fromCode($code);
    }

    // === CII Parser Helpers ===

    private function getCiiValue(string $xpath): ?string {
        $node = $this->firstNode($xpath);
        return $node !== null ? trim($node->textContent) : null;
    }

    private function parseCiiDate(?string $dateStr): ?DateTimeImmutable {
        if ($dateStr === null) {
            return null;
        }
        // Format 102 = YYYYMMDD
        try {
            return DateTimeImmutable::createFromFormat('Ymd', $dateStr) ?: new DateTimeImmutable($dateStr);
        } catch (Exception) {
            return null;
        }
    }

    private function parseCiiParty(string $xpath): Party {
        $name = $this->getCiiValue("{$xpath}/ram:Name") ?? '';
        $address = $this->parseCiiAddress("{$xpath}/ram:PostalTradeAddress");
        $legalRegistrationNode = $this->firstNode("{$xpath}/ram:SpecifiedLegalOrganization/ram:ID");

        $vatId = $this->getCiiValue("{$xpath}/ram:SpecifiedTaxRegistration/ram:ID[@schemeID='VA']")
            ?? $this->getCiiValue("{$xpath}/ram:SpecifiedTaxRegistration/ram:ID[not(@schemeID)]");
        $taxId = $this->getCiiValue("{$xpath}/ram:SpecifiedTaxRegistration/ram:ID[@schemeID='FC']");

        $identifier = $this->getCiiValue("{$xpath}/ram:ID");
        $identifierNode = $this->firstNode("{$xpath}/ram:ID");
        $identifierScheme = $identifierNode instanceof \DOMElement ? ($identifierNode->getAttribute('schemeID') ?: null) : null;

        $endpointId = $this->getCiiValue("{$xpath}/ram:URIUniversalCommunication/ram:URIID");
        $endpointScheme = null;
        $endpointNode = $this->firstNode("{$xpath}/ram:URIUniversalCommunication/ram:URIID");
        if ($endpointNode instanceof \DOMElement) {
            $endpointScheme = $endpointNode->getAttribute('schemeID') ?: null;
        }

        $contactName = $this->getCiiValue("{$xpath}/ram:DefinedTradeContact/ram:PersonName");
        $contactPhone = $this->getCiiValue("{$xpath}/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber");
        $contactEmail = $this->getCiiValue("{$xpath}/ram:DefinedTradeContact/ram:EmailURIUniversalCommunication/ram:URIID");

        return new Party(
            name: $name,
            postalAddress: $address,
            vatId: $vatId,
            taxRegistrationId: $taxId,
            legalEntityId: $identifier,
            legalEntityScheme: $identifierScheme,
            endpointId: $endpointId,
            endpointScheme: $endpointScheme,
            contactName: $contactName,
            contactPhone: $contactPhone,
            contactEmail: $contactEmail,
            legalRegistrationId: $legalRegistrationNode !== null ? trim($legalRegistrationNode->textContent) : null,
            legalRegistrationScheme: $this->attribute($legalRegistrationNode, 'schemeID')
        );
    }

    /**
     * Anschrift ab dem Element, nicht ab der Straße: BT-35, BT-50 und BT-75 sind optional.
     */
    private function parseCiiAddress(string $xpath): ?PostalAddress {
        if ($this->firstNode($xpath) === null) {
            return null;
        }

        return new PostalAddress(
            streetName: $this->getCiiValue("{$xpath}/ram:LineOne"),
            additionalStreetName: $this->getCiiValue("{$xpath}/ram:LineTwo"),
            postalCode: $this->getCiiValue("{$xpath}/ram:PostcodeCode"),
            city: $this->getCiiValue("{$xpath}/ram:CityName"),
            countrySubdivision: $this->getCiiValue("{$xpath}/ram:CountrySubDivisionName"),
            country: $this->getCiiValue("{$xpath}/ram:CountryID")
        );
    }

    /**
     * Lieferpartei (BG-13): Ortskennung (BT-71, mit Schema als GlobalID), Name
     * (BT-70) und Anschrift (BG-15).
     */
    private function parseCiiShipToParty(string $xpath): ?Party {
        if ($this->firstNode($xpath) === null) {
            return null;
        }
        $globalId = $this->firstNode("{$xpath}/ram:GlobalID");
        $locationId = $globalId ?? $this->firstNode("{$xpath}/ram:ID");

        return new Party(
            name: $this->getCiiValue("{$xpath}/ram:Name") ?? '',
            postalAddress: $this->parseCiiAddress("{$xpath}/ram:PostalTradeAddress"),
            legalEntityId: $locationId !== null ? trim($locationId->textContent) : null,
            legalEntityScheme: $this->attribute($globalId, 'schemeID')
        );
    }

    private function parseCiiLine(DOMElement $node, CurrencyCode $currency): InvoiceLine {
        $id = $this->firstText('ram:AssociatedDocumentLineDocument/ram:LineID', $node) ?? '';
        $itemName = $this->firstText('ram:SpecifiedTradeProduct/ram:Name', $node) ?? '';
        $itemDescription = $this->firstText('ram:SpecifiedTradeProduct/ram:Description', $node);

        $qtyNode = $this->firstNode("{$this->cii['lineDelivery']}/ram:BilledQuantity", $node);
        $quantity = $this->readQuantity($qtyNode?->textContent, $id);
        $unitCode = $qtyNode !== null ? $this->readUnitCode($this->attribute($qtyNode, 'unitCode'), $id) : UnitCode::PIECE;

        $netPrice = "{$this->cii['lineAgreement']}/ram:NetPriceProductTradePrice";
        $unitPrice = $this->unitPrice($this->firstText("{$netPrice}/ram:ChargeAmount", $node), $currency);

        $netAmount = $this->money(
            $this->firstText("{$this->cii['lineSettlement']}/{$this->cii['lineSummation']}/ram:LineTotalAmount", $node),
            $currency
        );

        $taxCategoryCode = null;
        $taxPercent = 0.0;
        $taxNode = $this->firstNode("{$this->cii['lineSettlement']}/ram:ApplicableTradeTax", $node);
        if ($taxNode !== null) {
            $taxCategoryCode = $this->firstText('ram:CategoryCode', $taxNode);
            $taxPercent = (float) ($this->firstText($this->cii['percent'], $taxNode) ?? '0');
        }

        $sellersItemId = $this->firstText('ram:SpecifiedTradeProduct/ram:SellerAssignedID', $node);

        $line = new InvoiceLine(
            id: $id,
            quantity: $quantity,
            unitCode: $unitCode,
            netAmount: $netAmount,
            itemName: $itemName,
            unitPrice: $unitPrice,
            taxCategory: $this->taxCategory($taxCategoryCode, "Position {$id}") ?? $this->missingTaxCategory("Position {$id}"),
            taxPercent: $taxPercent,
            itemDescription: $itemDescription,
            sellersItemId: $sellersItemId,
            baseQuantity: $this->baseQuantity($this->firstText("{$netPrice}/ram:BasisQuantity", $node), $id),
            period: $this->isZugferd1 ? null : $this->ciiPeriod($this->firstNode("{$this->cii['lineSettlement']}/ram:BillingSpecifiedPeriod", $node)),
            objectIdentifier: $this->isZugferd1 ? null : $this->getNodeValue($node, "{$this->cii['lineSettlement']}/ram:AdditionalReferencedDocument[ram:TypeCode='130']/ram:IssuerAssignedID"),
            objectIdentifierScheme: $this->isZugferd1 ? null : $this->getNodeValue($node, "{$this->cii['lineSettlement']}/ram:AdditionalReferencedDocument[ram:TypeCode='130']/ram:ReferenceTypeCode")
        );

        // Positionsrabatte/-zuschläge (BG-27/BG-28).
        foreach ($this->nodes("{$this->cii['lineSettlement']}/ram:SpecifiedTradeAllowanceCharge", $node) as $acNode) {
            if ($acNode instanceof DOMElement) {
                $line->addAllowanceCharge($this->parseCiiAllowanceCharge($acNode, $currency));
            }
        }

        return $line;
    }

    /**
     * CII-Rabatt/-Zuschlag (`ram:SpecifiedTradeAllowanceCharge`) — Pendant zu
     * {@see parseUblAllowanceCharge()} für Dokument- und Zeilenebene.
     */
    private function parseCiiAllowanceCharge(DOMElement $node, CurrencyCode $currency): AllowanceCharge {
        $chargeIndicator = strtolower((string) $this->getNodeValue($node, 'ram:ChargeIndicator/udt:Indicator')) === 'true';
        $reasonCode = $this->getNodeValue($node, 'ram:ReasonCode');
        $percentage = $this->getNodeValue($node, 'ram:CalculationPercent');
        $taxCategoryCode = $this->getNodeValue($node, 'ram:CategoryTradeTax/ram:CategoryCode');
        $taxPercent = $this->getNodeValue($node, "ram:CategoryTradeTax/{$this->cii['percent']}");

        return new AllowanceCharge(
            chargeIndicator: $chargeIndicator,
            amount: $this->money($this->getNodeValue($node, 'ram:ActualAmount'), $currency),
            reasonCode: $reasonCode ? AllowanceChargeReasonCode::tryFrom($reasonCode) : null,
            reason: $this->getNodeValue($node, 'ram:Reason'),
            baseAmount: Money::ofNullable($this->getNodeValue($node, 'ram:BasisAmount'), $currency),
            percentage: $percentage !== null ? (float) $percentage : null,
            taxCategory: $this->taxCategory($taxCategoryCode, 'Rabatt oder Zuschlag'),
            taxPercent: $taxPercent !== null ? (float) $taxPercent : null
        );
    }

    private function parseCiiTaxTotal(string $xpath, CurrencyCode $currency): ?TaxTotal {
        $subtotals = [];

        foreach ($this->nodes("{$xpath}/ram:ApplicableTradeTax") as $taxNode) {
            if (!$taxNode instanceof DOMElement) {
                continue;
            }
            $taxAmount = $this->money($this->getNodeValue($taxNode, 'ram:CalculatedAmount'), $currency);
            $taxableAmount = $this->money($this->getNodeValue($taxNode, 'ram:BasisAmount'), $currency);
            $categoryCode = $this->getNodeValue($taxNode, 'ram:CategoryCode');
            $percent = (float) ($this->getNodeValue($taxNode, $this->cii['percent']) ?? '0');

            $subtotals[] = new TaxSubtotal(
                taxableAmount: $taxableAmount,
                taxAmount: $taxAmount,
                category: $this->taxCategory($categoryCode, 'Steueraufschlüsselung') ?? $this->missingTaxCategory('Steueraufschlüsselung'),
                percent: $percent,
                exemptionReason: $this->getNodeValue($taxNode, 'ram:ExemptionReason'),
                exemptionReasonCode: $this->getNodeValue($taxNode, 'ram:ExemptionReasonCode')
            );
        }

        if (empty($subtotals)) {
            return null;
        }

        return TaxTotal::fromSubtotals($subtotals, $currency);
    }

    private function parseCiiMonetaryTotal(string $xpath, CurrencyCode $currency): MonetaryTotal {
        return new MonetaryTotal(
            lineExtensionAmount: $this->money($this->getCiiValue("{$xpath}/ram:LineTotalAmount"), $currency),
            taxExclusiveAmount: $this->money($this->getCiiValue("{$xpath}/ram:TaxBasisTotalAmount"), $currency),
            taxInclusiveAmount: $this->money($this->getCiiValue("{$xpath}/ram:GrandTotalAmount"), $currency),
            payableAmount: $this->money($this->getCiiValue("{$xpath}/ram:DuePayableAmount"), $currency),
            allowanceTotalAmount: $this->money($this->getCiiValue("{$xpath}/ram:AllowanceTotalAmount"), $currency),
            chargeTotalAmount: $this->money($this->getCiiValue("{$xpath}/ram:ChargeTotalAmount"), $currency),
            prepaidAmount: $this->money($this->getCiiValue("{$xpath}/ram:TotalPrepaidAmount"), $currency)
        );
    }

    // === Common Helpers ===

    /** Steuerkategorie; null, wenn keine angegeben ist. ZUGFeRD 1.0 kannte Codes, die EN 16931 anders schreibt. */
    private function taxCategory(?string $code, string $place): TaxCategory|string|null {
        if ($code === null || $code === '') {
            return null;
        }
        $current = $this->isZugferd1 ? (self::ZF1_TAX_CATEGORIES[strtoupper($code)] ?? null) : null;
        if ($current !== null) {
            $this->notices[] = "{$place}: Steuerkategorie aus ZUGFeRD 1.0 als {$current->value} gelesen.";

            return $current;
        }

        return $this->readTaxCategory($code, $place);
    }

    private function missingTaxCategory(string $place): TaxCategory {
        $this->notices[] = "{$place}: Steuerkategorie fehlt, als S gelesen.";

        return TaxCategory::STANDARD;
    }

    /**
     * Rechnungszeitraum (BG-14), Objektkennung (BT-18) und Unterlagen (BG-24) aus UBL.
     * Eine AdditionalDocumentReference mit DocumentTypeCode 130 ist die Objektkennung,
     * mit 50 die Projektreferenz einer CreditNote (liest der Konstruktor), jede andere
     * eine Unterlage.
     */
    private function readUblReferences(Document $document, string $root): void {
        $period = $this->ublPeriod($this->firstNode("{$root}/cac:InvoicePeriod"));
        if ($period !== null) {
            $document->setInvoicingPeriod($period);
        }

        foreach ($this->nodes("{$root}/cac:AdditionalDocumentReference") as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $reference = $this->getNodeValue($node, 'cbc:ID') ?? '';
            if ($this->getNodeValue($node, 'cbc:DocumentTypeCode') === '130') {
                if ($reference !== '' && $document->getInvoicedObjectIdentifier() === null) {
                    $document->setInvoicedObject($reference, $this->attribute($this->firstNode('cbc:ID', $node), 'schemeID'));
                }
                continue;
            }
            if ($this->getNodeValue($node, 'cbc:DocumentTypeCode') === '50') {
                continue;
            }

            $binary = $this->firstNode('cac:Attachment/cbc:EmbeddedDocumentBinaryObject', $node);
            $document->addSupportingDocument($this->supportingDocument(
                $reference,
                $this->getNodeValue($node, 'cbc:DocumentDescription'),
                $this->getNodeValue($node, 'cac:Attachment/cac:ExternalReference/cbc:URI'),
                $binary instanceof DOMElement ? $binary : null
            ));
        }
    }

    /**
     * Gegenstück zu {@see readUblReferences()} für CII: TypeCode 916 ist eine
     * Unterlage, 130 die Objektkennung; andere Codes (etwa 50, Vergabe) bleiben außen vor.
     */
    private function readCiiReferences(Document $document, string $agreement, string $settlement): void {
        $period = $this->ciiPeriod($this->firstNode("{$settlement}/ram:BillingSpecifiedPeriod"));
        if ($period !== null) {
            $document->setInvoicingPeriod($period);
        }

        foreach ($this->nodes("{$agreement}/ram:AdditionalReferencedDocument") as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $reference = $this->getNodeValue($node, 'ram:IssuerAssignedID') ?? '';
            $typeCode = $this->getNodeValue($node, 'ram:TypeCode');

            if ($typeCode === '130') {
                if ($reference !== '' && $document->getInvoicedObjectIdentifier() === null) {
                    $document->setInvoicedObject($reference, $this->getNodeValue($node, 'ram:ReferenceTypeCode'));
                }
                continue;
            }
            if ($typeCode !== '916') {
                continue;
            }

            $binary = $this->firstNode('ram:AttachmentBinaryObject', $node);
            $document->addSupportingDocument($this->supportingDocument(
                $reference,
                $this->getNodeValue($node, 'ram:Name'),
                $this->getNodeValue($node, 'ram:URIID'),
                $binary instanceof DOMElement ? $binary : null
            ));
        }
    }

    /**
     * Baut eine Unterlage; ein Anhang über den Grenzen oder mit ungültigem
     * Base64 bleibt ohne Inhalt und hinterlässt einen Hinweis.
     */
    private function supportingDocument(string $reference, ?string $description, ?string $uri, ?DOMElement $binary): SupportingDocument {
        if ($binary === null) {
            return new SupportingDocument($reference, $description, $uri);
        }

        $mime = $binary->getAttribute('mimeCode') ?: null;
        $filename = $binary->getAttribute('filename') ?: null;
        $label = $reference !== '' ? $reference : ($filename ?? '?');

        if ($this->maxAttachments !== null && $this->embeddedAttachments >= $this->maxAttachments) {
            $this->notices[] = "Anhang {$label}: mehr als {$this->maxAttachments} eingebettete Anhänge, Inhalt nicht übernommen.";
            return new SupportingDocument($reference, $description, $uri, null, $mime, $filename);
        }
        $this->embeddedAttachments++;

        $encoded = (string) preg_replace('/\s+/', '', $binary->textContent);
        if ($this->maxAttachmentBytes !== null && intdiv(strlen($encoded) * 3, 4) > $this->maxAttachmentBytes) {
            $this->notices[] = "Anhang {$label}: größer als {$this->maxAttachmentBytes} Bytes, Inhalt nicht übernommen.";
            return new SupportingDocument($reference, $description, $uri, null, $mime, $filename);
        }

        $content = base64_decode($encoded, true);
        if ($content === false) {
            $this->notices[] = "Anhang {$label}: kein gültiges Base64, Inhalt nicht übernommen.";
            return new SupportingDocument($reference, $description, $uri, null, $mime, $filename);
        }

        return new SupportingDocument($reference, $description, $uri, $content, $mime, $filename);
    }

    private function ublPeriod(?DOMNode $node): ?Period {
        if (!$node instanceof DOMElement) {
            return null;
        }

        return new Period(
            $this->ublDateValue($this->getNodeValue($node, 'cbc:StartDate')),
            $this->ublDateValue($this->getNodeValue($node, 'cbc:EndDate'))
        );
    }

    private function ciiPeriod(?DOMNode $node): ?Period {
        if (!$node instanceof DOMElement) {
            return null;
        }

        return new Period(
            $this->parseCiiDate($this->getNodeValue($node, 'ram:StartDateTime/udt:DateTimeString')),
            $this->parseCiiDate($this->getNodeValue($node, 'ram:EndDateTime/udt:DateTimeString'))
        );
    }

    private function ublDateValue(?string $value): ?DateTimeImmutable {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }

    private function attribute(?DOMNode $node, string $name): ?string {
        if (!$node instanceof DOMElement) {
            return null;
        }
        $value = trim($node->getAttribute($name));

        return $value !== '' ? $value : null;
    }

    /**
     * XML-Betrag -> Money, ohne float-Zwischenschritt (fehlendes Element = 0).
     */
    private function money(?string $value, CurrencyCode $currency): Money {
        return Money::ofNullable($value, $currency) ?? Money::zero($currency);
    }

    /**
     * Einzelpreis (BT-146) mit den Stellen der Quelle (fehlendes Element = 0).
     */
    private function unitPrice(?string $value, CurrencyCode $currency): Money {
        return LineAmountCalculator::unitPriceOrNull($value, $currency) ?? Money::zero($currency);
    }

    /**
     * Preisbasismenge (BT-149) einer Position; unbrauchbar heißt: der Preis gilt je Einheit, mit Hinweis.
     */
    private function baseQuantity(?string $value, string $lineId): ?float {
        $quantity = DecimalText::parseBaseQuantity($value);
        if ($quantity === null && $value !== null && $value !== '') {
            $this->notices[] = "Position {$lineId}: Preisbasismenge nicht lesbar oder nicht größer als 0, der Preis gilt je Einheit.";
        }

        return $quantity;
    }

    private function getNodeValue(DOMElement $node, string $xpath): ?string {
        $first = $this->firstNode($xpath, $node);
        return $first !== null ? trim($first->textContent) : null;
    }

    /**
     * ZUGFeRD 1.0 kennt BASIC, COMFORT und EXTENDED; Vorabfassungen schrieben
     * andere URNs mit demselben Stufennamen.
     */
    private function detectZugferd1Profile(?string $profileId): ERechnungProfile {
        $exact = ERechnungProfile::tryFrom((string) $profileId);
        if ($exact?->isLegacy() === true) {
            return $exact;
        }

        $lower = strtolower((string) $profileId);
        return match (true) {
            str_contains($lower, 'extended') => ERechnungProfile::ZUGFERD1_EXTENDED,
            str_contains($lower, 'comfort') => ERechnungProfile::ZUGFERD1_COMFORT,
            default => ERechnungProfile::ZUGFERD1_BASIC,
        };
    }

    private function detectProfile(?string $profileId): ERechnungProfile {
        if ($this->isZugferd1) {
            return $this->detectZugferd1Profile($profileId);
        }

        return ERechnungProfile::fromSpecificationIdentifier($profileId);
    }
}
