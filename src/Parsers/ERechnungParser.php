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
use CommonToolkit\Helper\Data\StringHelper;
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use ERechnungToolkit\Entities\{AllowanceCharge, DirectDebit, Document, InvoiceLine, MonetaryTotal, Party, PaymentInstruction, PaymentTerms, Period, PostalAddress, SupportingDocument, TaxSubtotal, TaxTotal};
use ERechnungToolkit\Enums\{AllowanceChargeReasonCode, AttachmentMimeCode, ERechnungProfile, InvoiceType, PaymentMeansCode, TaxCategory, UnitCode};
use ERechnungToolkit\Exceptions\UnsupportedFormatException;
use ERechnungToolkit\Helper\DecimalText;
use ERechnungToolkit\Traits\{CodeReadingTrait, ForeignXmlTrait};
use ERRORToolkit\Traits\ErrorLog;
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
    use ForeignXmlTrait;

    /** Vorgabe je eingebettetem Anhang (dekodiert) */
    public const DEFAULT_MAX_ATTACHMENT_BYTES = 15 * 1024 * 1024;

    /** Vorgabe der eingebetteten Anhänge je Beleg */
    public const DEFAULT_MAX_ATTACHMENTS = 100;

    /** Kennung einer Partei (BT-29, BT-46, BT-60); mit dem Schema SEPA steht dort die Gläubiger-ID (BT-90). */
    private const UBL_PARTY_IDENTIFIER = "/cac:PartyIdentification/cbc:ID[not(@schemeID='SEPA')]";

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
     * @param int|null $maxAttachmentBytes Obergrenze je eingebettetem Anhang (dekodiert); größere bleiben ohne Inhalt, null hebt die Grenze auf
     * @param int|null $maxAttachments Obergrenze der eingebetteten Anhänge; weitere bleiben ohne Inhalt, null hebt die Grenze auf
     */
    public function __construct(
        private readonly ?int $maxAttachmentBytes = self::DEFAULT_MAX_ATTACHMENT_BYTES,
        private readonly ?int $maxAttachments = self::DEFAULT_MAX_ATTACHMENTS,
    ) {}

    /** @var array<string, string> */
    private array $cii = self::CII_PATHS;

    /**
     * Parses an E-Rechnung document from XML string.
     */
    public function parse(string $xml): Document {
        $this->notices = [];
        $this->embeddedAttachments = 0;
        $this->dom = $this->loadForeignXml($xml);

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
        if (!File::exists($filePath)) {
            $this->logErrorAndThrow(InvalidArgumentException::class, "File not found: {$filePath}");
        }

        $xml = File::tryRead($filePath);
        if ($xml === null) {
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
        $issueDate = $this->readRequiredDate($this->getUblValue("{$root}/cbc:IssueDate"), 'cbc:IssueDate');

        $typeField = $this->isCreditNote ? 'cbc:CreditNoteTypeCode' : 'cbc:InvoiceTypeCode';
        $typeCode = (string) $this->getUblValue("{$root}/{$typeField}");
        $invoiceType = $this->invoiceType($typeCode, $typeField);
        if ($invoiceType->isCredit() !== $this->isCreditNote) {
            $this->notices[] = "Rechnungsart ({$typeField}) passt nicht zum Wurzelelement, nach dem Code gelesen.";
        }

        $currency = $this->readCurrency($this->getUblValue("{$root}/cbc:DocumentCurrencyCode"), 'cbc:DocumentCurrencyCode', [
            $this->attribute($this->firstNode("{$root}/cac:LegalMonetaryTotal/cbc:PayableAmount"), 'currencyID'),
            $this->attribute($this->firstNode("{$root}/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount"), 'currencyID'),
        ]);

        $profileId = $this->getUblValue("{$root}/cbc:CustomizationID");
        $profile = $this->detectProfile($profileId);

        // Verkäufer (BG-4), Zahlungsempfänger (BG-10) und Zahlungsanweisungen (BG-16)
        $payee = $this->parseUblPayee("{$root}/cac:PayeeParty");
        $instructions = $this->parseUblPaymentInstructions("{$root}/cac:PaymentMeans");
        [$seller, $payee] = $this->withPaymentAccount(
            $this->parseUblParty("{$root}/cac:AccountingSupplierParty/cac:Party"),
            $payee,
            $instructions
        );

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
            paymentMeansCode: $this->paymentMeansCode($instructions),
            paymentTerms: $this->parseUblPaymentTerms("{$root}/cac:PaymentTerms"),
            payee: $payee,
            deliveryParty: $this->parseUblDeliveryParty("{$root}/cac:Delivery"),
            deliveryDate: $this->getUblDate("{$root}/cac:Delivery/cbc:ActualDeliveryDate"),
            precedingInvoiceReference: $this->getUblValue("{$root}/cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID"),
            invoiceTypeCode: $typeCode !== '' ? $typeCode : null
        );
        $this->addPayment($document, $instructions, new DirectDebit(
            StringHelper::trimToNull($this->getUblValue("{$root}/cac:PaymentMeans/cac:PaymentMandate/cbc:ID")),
            StringHelper::trimToNull($this->getUblValue("({$root}/cac:PayeeParty | {$root}/cac:AccountingSupplierParty/cac:Party)/cac:PartyIdentification/cbc:ID[@schemeID='SEPA']")),
            StringHelper::trimToNull($this->getUblValue("{$root}/cac:PaymentMeans/cac:PaymentMandate/cac:PayerFinancialAccount/cbc:ID"))
        ));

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

        $issueDate = $this->readRequiredDate($this->getCiiValue("{$header}/ram:IssueDateTime/udt:DateTimeString"), 'ram:IssueDateTime');

        $typeCode = (string) $this->getCiiValue("{$header}/ram:TypeCode");
        $invoiceType = $this->invoiceType($typeCode, 'ram:TypeCode');
        $this->isCreditNote = $invoiceType->isCredit();

        $profileId = $this->getCiiValue("{$root}/{$p['context']}/ram:GuidelineSpecifiedDocumentContextParameter/ram:ID");
        $profile = $this->detectProfile($profileId);

        $currency = $this->readCurrency($this->getCiiValue("{$settlement}/ram:InvoiceCurrencyCode"), 'ram:InvoiceCurrencyCode', [
            $this->attribute($this->firstNode("{$settlement}/{$this->cii['summation']}/ram:TaxTotalAmount"), 'currencyID'),
            $this->attribute($this->firstNode("{$settlement}/{$this->cii['summation']}/ram:GrandTotalAmount"), 'currencyID'),
        ]);

        // Verkäufer (BG-4), Zahlungsempfänger (BG-10) und Zahlungsanweisungen (BG-16)
        $payee = $this->parseCiiPayee("{$settlement}/ram:PayeeTradeParty");
        $instructions = $this->parseCiiPaymentInstructions("{$settlement}/ram:SpecifiedTradeSettlementPaymentMeans");
        [$seller, $payee] = $this->withPaymentAccount(
            $this->parseCiiParty("{$agreement}/ram:SellerTradeParty"),
            $payee,
            $instructions
        );

        // Buyer
        $buyer = $this->parseCiiParty("{$agreement}/ram:BuyerTradeParty");

        // Zahlungsbedingungen (BT-20) inkl. Skonto aus der BR-DE-18-Note.
        $paymentTermsNote = $this->getCiiValue("{$settlement}/ram:SpecifiedTradePaymentTerms/ram:Description");

        // Create document
        $document = new Document(
            id: $id,
            issueDate: $issueDate,
            invoiceType: $invoiceType,
            seller: $seller,
            buyer: $buyer,
            currency: $currency,
            profile: $profile,
            dueDate: $this->getCiiDate("{$settlement}/ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString"),
            taxPointDate: $this->getCiiDate("{$settlement}/ram:ApplicableTradeTax/ram:TaxPointDate/udt:DateString"),
            buyerReference: $this->getCiiValue("{$agreement}/ram:BuyerReference"),
            orderReference: $this->getCiiValue("{$agreement}/ram:BuyerOrderReferencedDocument/{$p['referenceId']}"),
            contractReference: $this->getCiiValue("{$agreement}/ram:ContractReferencedDocument/{$p['referenceId']}"),
            projectReference: $this->getCiiValue("{$agreement}/ram:SpecifiedProcuringProject/ram:ID"),
            paymentMeansCode: $this->paymentMeansCode($instructions),
            paymentTerms: $paymentTermsNote !== null ? $this->paymentTermsFromNote($paymentTermsNote) : null,
            payee: $payee,
            deliveryParty: $this->parseCiiShipToParty("{$transaction}/{$p['delivery']}/ram:ShipToTradeParty"),
            deliveryDate: $this->getCiiDate("{$transaction}/{$p['delivery']}/ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString"),
            precedingInvoiceReference: $this->getCiiValue("{$settlement}/ram:InvoiceReferencedDocument/{$p['referenceId']}"),
            invoiceTypeCode: $typeCode !== '' ? $typeCode : null
        );
        $this->addPayment($document, $instructions, new DirectDebit(
            StringHelper::trimToNull($this->getCiiValue("{$settlement}/ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID")),
            StringHelper::trimToNull($this->getCiiValue("{$settlement}/ram:CreditorReferenceID")),
            StringHelper::trimToNull($this->getCiiValue("{$settlement}/ram:SpecifiedTradeSettlementPaymentMeans/ram:PayerPartyDebtorFinancialAccount/ram:IBANID"))
        ));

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
        } else {
            $this->noticeUnreadZugferd1Fields($transaction, $agreement, $settlement);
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

    /** ZUGFeRD 1.0: Angaben, die im Beleg stehen, aber nicht gelesen werden. */
    private function noticeUnreadZugferd1Fields(string $transaction, string $agreement, string $settlement): void {
        $line = "{$transaction}/ram:IncludedSupplyChainTradeLineItem";
        $unread = [
            'Unterlagen und Objektkennungen (ram:AdditionalReferencedDocument)' => "{$agreement}/ram:AdditionalReferencedDocument | {$line}//ram:AdditionalReferencedDocument",
            'Zeiträume (ram:BillingSpecifiedPeriod)' => "{$settlement}/ram:BillingSpecifiedPeriod | {$line}//ram:BillingSpecifiedPeriod",
        ];
        foreach ($unread as $field => $xpath) {
            if ($this->firstNode($xpath) !== null) {
                $this->notices[] = "ZUGFeRD 1.0: {$field} werden nicht gelesen.";
            }
        }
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
        return $this->readDate($this->getUblValue($xpath), $this->fieldName($xpath));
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

        $identifierNode = $this->firstNode($xpath . self::UBL_PARTY_IDENTIFIER);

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
            legalEntityId: $identifierNode !== null ? trim($identifierNode->textContent) : null,
            legalEntityScheme: $this->attribute($identifierNode, 'schemeID'),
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
     * Zahlungsempfänger (BG-10): Name (BT-59), Kennung (BT-60) und Registernummer (BT-61).
     */
    private function parseUblPayee(string $xpath): ?Party {
        return $this->payee(
            $this->getUblValue("{$xpath}/cac:PartyName/cbc:Name"),
            $this->firstNode($xpath . self::UBL_PARTY_IDENTIFIER),
            $this->firstNode("{$xpath}/cac:PartyLegalEntity/cbc:CompanyID")
        );
    }

    /**
     * Zahlungsanweisungen (BG-16): IBAN und BIC gehören je Block zusammen.
     *
     * @return list<PaymentInstruction>
     */
    private function parseUblPaymentInstructions(string $xpath): array {
        return array_map(fn (DOMNode $node): PaymentInstruction => new PaymentInstruction(
            trim((string) $this->firstText('cbc:PaymentMeansCode', $node)),
            StringHelper::trimToNull($this->firstText('cac:PayeeFinancialAccount/cbc:ID', $node)),
            StringHelper::trimToNull($this->firstText('cac:PayeeFinancialAccount/cac:FinancialInstitutionBranch/cbc:ID', $node)),
            StringHelper::trimToNull($this->firstText('cac:PayeeFinancialAccount/cbc:Name', $node))
        ), $this->nodes($xpath));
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
        $reasonCode = $this->getNodeValue($node, 'cbc:AllowanceChargeReasonCode');
        $reason = $this->getNodeValue($node, 'cbc:AllowanceChargeReason');

        $taxCategoryCode = null;
        $taxPercent = null;
        $taxCatNodes = $this->xpath->query('cac:TaxCategory', $node);
        $taxCatNode = $taxCatNodes !== false ? $taxCatNodes->item(0) : null;
        if ($taxCatNode instanceof DOMElement) {
            $taxCategoryCode = $this->getNodeValue($taxCatNode, 'cbc:ID');
            $taxPercent = $this->getNodeValue($taxCatNode, 'cbc:Percent');
        }

        return new AllowanceCharge(
            chargeIndicator: $this->isCharge($this->getNodeValue($node, 'cbc:ChargeIndicator')),
            amount: $this->readAmount($this->getNodeValue($node, 'cbc:Amount'), $currency, 'Rabatt oder Zuschlag: cbc:Amount'),
            reasonCode: $this->reasonCode($reasonCode, $reason),
            reason: $reason,
            baseAmount: $this->readAmountOrNull($this->getNodeValue($node, 'cbc:BaseAmount'), $currency, 'Rabatt oder Zuschlag: cbc:BaseAmount'),
            percentage: $this->readPercentOrNull($this->getNodeValue($node, 'cbc:MultiplierFactorNumeric'), 'Rabatt oder Zuschlag'),
            taxCategory: $this->taxCategory($taxCategoryCode, 'Rabatt oder Zuschlag'),
            taxPercent: $this->readPercentOrNull($taxPercent, 'Rabatt oder Zuschlag')
        );
    }

    /** Grund eines Rabatts oder Zuschlags (BT-98, BT-105); mit einem unbekannten Code ohne Text ginge er verloren. */
    private function reasonCode(?string $code, ?string $reason): ?AllowanceChargeReasonCode {
        $known = AllowanceChargeReasonCode::tryFrom(trim((string) $code));
        if ($known === null && trim((string) $code) !== '' && trim((string) $reason) === '') {
            $this->notices[] = 'Rabatt oder Zuschlag: Grund steht nur als unbekannter Code da, nicht übernommen.';
        }

        return $known;
    }

    private function parseUblLine(DOMElement $node, CurrencyCode $currency): InvoiceLine {
        $id = $this->getNodeValue($node, 'cbc:ID') ?? '';

        $qtyTag = $this->isCreditNote ? 'cbc:CreditedQuantity' : 'cbc:InvoicedQuantity';
        $qtyNode = $this->firstNode($qtyTag, $node);
        $quantity = $this->readQuantity($qtyNode?->textContent, $id);
        $unitCode = $qtyNode !== null ? $this->readUnitCode($this->attribute($qtyNode, 'unitCode'), $id) : UnitCode::PIECE;

        $netAmount = $this->readAmount($this->getNodeValue($node, 'cbc:LineExtensionAmount'), $currency, "Position {$id}: cbc:LineExtensionAmount");

        $itemName = $this->getNodeValue($node, 'cac:Item/cbc:Name') ?? '';
        $itemDescription = $this->getNodeValue($node, 'cac:Item/cbc:Description');

        $unitPrice = $this->readUnitPrice($this->getNodeValue($node, 'cac:Price/cbc:PriceAmount'), $currency, "Position {$id}: cbc:PriceAmount");

        $taxCategoryCode = $this->getNodeValue($node, 'cac:Item/cac:ClassifiedTaxCategory/cbc:ID');
        $taxPercent = $this->readTaxPercent($this->getNodeValue($node, 'cac:Item/cac:ClassifiedTaxCategory/cbc:Percent'), $taxCategoryCode, "Position {$id}");

        $sellersItemId = $this->getNodeValue($node, 'cac:Item/cac:SellersItemIdentification/cbc:ID');
        $buyersItemId = $this->getNodeValue($node, 'cac:Item/cac:BuyersItemIdentification/cbc:ID');
        $standardItemId = $this->firstNode('cac:Item/cac:StandardItemIdentification/cbc:ID', $node);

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
            standardItemId: $standardItemId !== null ? trim($standardItemId->textContent) : null,
            standardItemScheme: $this->attribute($standardItemId, 'schemeID'),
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

    /**
     * Steuersumme (BT-110) mit Aufschlüsselung (BG-23). Ein zweites cac:TaxTotal
     * trägt die Steuer in Buchwährung (BT-111); die Reihenfolge ist frei.
     */
    private function parseUblTaxTotal(string $xpath, CurrencyCode $currency): ?TaxTotal {
        $total = $this->firstNode("{$xpath}[cbc:TaxAmount/@currencyID='{$currency->value}']")
            ?? $this->firstNode("{$xpath}[cac:TaxSubtotal]")
            ?? $this->firstNode("{$xpath}[not(cbc:TaxAmount/@currencyID)]");
        $stated = $total !== null ? $this->firstNode('cbc:TaxAmount', $total) : null;
        $this->noticeForeignTaxAmount("{$xpath}/cbc:TaxAmount", $stated, $currency);
        if ($total === null) {
            return null;
        }
        $totalAmount = $this->readAmount($stated?->textContent, $currency, 'cbc:TaxAmount');

        $subtotals = [];
        foreach ($this->nodes('cac:TaxSubtotal', $total) as $subNode) {
            if (!$subNode instanceof DOMElement) {
                continue;
            }
            $taxableAmount = $this->readAmount($this->getNodeValue($subNode, 'cbc:TaxableAmount'), $currency, 'Steueraufschlüsselung: cbc:TaxableAmount');
            $taxAmount = $this->readAmount($this->getNodeValue($subNode, 'cbc:TaxAmount'), $currency, 'Steueraufschlüsselung: cbc:TaxAmount');
            $categoryCode = $this->getNodeValue($subNode, 'cac:TaxCategory/cbc:ID');
            $percent = $this->readTaxPercent($this->getNodeValue($subNode, 'cac:TaxCategory/cbc:Percent'), $categoryCode, 'Steueraufschlüsselung');

            $subtotals[] = new TaxSubtotal(
                taxableAmount: $taxableAmount,
                taxAmount: $taxAmount,
                category: $this->taxCategory($categoryCode, 'Steueraufschlüsselung') ?? $this->missingTaxCategory('Steueraufschlüsselung'),
                percent: $percent,
                exemptionReason: $this->getNodeValue($subNode, 'cac:TaxCategory/cbc:TaxExemptionReason'),
                exemptionReasonCode: $this->getNodeValue($subNode, 'cac:TaxCategory/cbc:TaxExemptionReasonCode')
            );
        }

        return $this->taxTotal($totalAmount, $subtotals, $currency, 'cbc:TaxAmount');
    }

    /** Die Steuer in Buchwährung (BT-111) hat im Beleg keinen Platz; sie darf nicht als Rechnungssteuer gelten. */
    private function noticeForeignTaxAmount(string $xpath, ?DOMNode $chosen, CurrencyCode $currency): void {
        foreach ($this->nodes("{$xpath}[@currencyID != '{$currency->value}']") as $amount) {
            $this->notices[] = $chosen !== null && $amount->isSameNode($chosen)
                ? "Steuersumme nennt eine andere Währung als der Beleg, Betrag als {$currency->value} gelesen."
                : 'Steuerbetrag in einer anderen Währung als der Beleg (BT-111) nicht übernommen.';
        }
    }

    /**
     * Es gilt die ausgewiesene Steuersumme; weicht die Aufschlüsselung ab, sagt es ein Hinweis (BR-CO-14).
     *
     * @param TaxSubtotal[] $subtotals
     */
    private function taxTotal(?Money $amount, array $subtotals, CurrencyCode $currency, string $field): ?TaxTotal {
        if ($subtotals === []) {
            return $amount === null || $amount->isZero() ? null : new TaxTotal($amount);
        }

        $breakdown = TaxTotal::fromSubtotals($subtotals, $currency);
        if ($amount === null || $amount->equals($breakdown->getTaxAmount())) {
            return $breakdown;
        }
        $this->notices[] = "Steuersumme ({$field}) weicht von der Steueraufschlüsselung ab, ausgewiesene Summe übernommen.";

        return new TaxTotal($amount, $subtotals);
    }

    private function parseUblMonetaryTotal(string $xpath, CurrencyCode $currency): MonetaryTotal {
        return new MonetaryTotal(
            lineExtensionAmount: $this->readAmount($this->getUblValue("{$xpath}/cbc:LineExtensionAmount"), $currency, 'cbc:LineExtensionAmount'),
            taxExclusiveAmount: $this->readAmount($this->getUblValue("{$xpath}/cbc:TaxExclusiveAmount"), $currency, 'cbc:TaxExclusiveAmount'),
            taxInclusiveAmount: $this->readAmount($this->getUblValue("{$xpath}/cbc:TaxInclusiveAmount"), $currency, 'cbc:TaxInclusiveAmount'),
            payableAmount: $this->readAmount($this->getUblValue("{$xpath}/cbc:PayableAmount"), $currency, 'cbc:PayableAmount'),
            allowanceTotalAmount: $this->readAmountOrNull($this->getUblValue("{$xpath}/cbc:AllowanceTotalAmount"), $currency, 'cbc:AllowanceTotalAmount'),
            chargeTotalAmount: $this->readAmountOrNull($this->getUblValue("{$xpath}/cbc:ChargeTotalAmount"), $currency, 'cbc:ChargeTotalAmount'),
            prepaidAmount: $this->readAmountOrNull($this->getUblValue("{$xpath}/cbc:PrepaidAmount"), $currency, 'cbc:PrepaidAmount'),
            payableRoundingAmount: $this->readAmountOrNull($this->getUblValue("{$xpath}/cbc:PayableRoundingAmount"), $currency, 'cbc:PayableRoundingAmount')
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

    // === CII Parser Helpers ===

    private function getCiiValue(string $xpath): ?string {
        $node = $this->firstNode($xpath);
        return $node !== null ? trim($node->textContent) : null;
    }

    private function getCiiDate(string $xpath): ?DateTimeImmutable {
        // Der Wert steht in udt:DateTimeString oder udt:DateString; der Hinweis nennt das Element darüber.
        return $this->readDate($this->getCiiValue($xpath), $this->fieldName(dirname($xpath)));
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
     * Zahlungsempfänger (BG-10): Name (BT-59), Kennung (BT-60, mit Schema als
     * GlobalID) und Registernummer (BT-61).
     */
    private function parseCiiPayee(string $xpath): ?Party {
        return $this->payee(
            $this->getCiiValue("{$xpath}/ram:Name"),
            $this->firstNode("{$xpath}/ram:GlobalID") ?? $this->firstNode("{$xpath}/ram:ID"),
            $this->firstNode("{$xpath}/ram:SpecifiedLegalOrganization/ram:ID")
        );
    }

    /**
     * Gegenstück zu {@see parseUblPaymentInstructions()} für CII.
     *
     * @return list<PaymentInstruction>
     */
    private function parseCiiPaymentInstructions(string $xpath): array {
        $instructions = [];
        foreach ($this->nodes($xpath) as $node) {
            $iban = StringHelper::trimToNull($this->firstText('ram:PayeePartyCreditorFinancialAccount/ram:IBANID', $node));
            if ($iban === null && $this->firstNode('ram:PayeePartyCreditorFinancialAccount/ram:ProprietaryID', $node) !== null) {
                $this->notices[] = 'Zahlungsanweisung: Konto ohne IBAN (ram:ProprietaryID), nicht übernommen.';
            }
            $instructions[] = new PaymentInstruction(
                trim((string) $this->firstText('ram:TypeCode', $node)),
                $iban,
                StringHelper::trimToNull($this->firstText('ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID', $node)),
                StringHelper::trimToNull($this->firstText('ram:PayeePartyCreditorFinancialAccount/ram:AccountName', $node))
            );
        }

        return $instructions;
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
        $unitPrice = $this->readUnitPrice($this->firstText("{$netPrice}/ram:ChargeAmount", $node), $currency, "Position {$id}: ram:ChargeAmount");

        $netAmount = $this->readAmount(
            $this->firstText("{$this->cii['lineSettlement']}/{$this->cii['lineSummation']}/ram:LineTotalAmount", $node),
            $currency,
            "Position {$id}: ram:LineTotalAmount"
        );

        $tax = "{$this->cii['lineSettlement']}/ram:ApplicableTradeTax";
        $taxCategoryCode = $this->firstText("{$tax}/ram:CategoryCode", $node);
        $taxPercent = $this->readTaxPercent($this->firstText("{$tax}/{$this->cii['percent']}", $node), $taxCategoryCode, "Position {$id}");

        $sellersItemId = $this->firstText('ram:SpecifiedTradeProduct/ram:SellerAssignedID', $node);
        $standardItemId = $this->firstNode('ram:SpecifiedTradeProduct/ram:GlobalID', $node);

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
            buyersItemId: $this->getNodeValue($node, 'ram:SpecifiedTradeProduct/ram:BuyerAssignedID'),
            standardItemId: $standardItemId !== null ? trim($standardItemId->textContent) : null,
            standardItemScheme: $this->attribute($standardItemId, 'schemeID'),
            note: $this->getNodeValue($node, 'ram:AssociatedDocumentLineDocument/ram:IncludedNote/ram:Content'),
            baseQuantity: $this->baseQuantity($this->firstText("{$netPrice}/ram:BasisQuantity", $node), $id),
            accountingCost: $this->getNodeValue($node, "{$this->cii['lineSettlement']}/ram:ReceivableSpecifiedTradeAccountingAccount/ram:ID"),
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
        $reasonCode = $this->getNodeValue($node, 'ram:ReasonCode');
        $reason = $this->getNodeValue($node, 'ram:Reason');
        $taxCategoryCode = $this->getNodeValue($node, 'ram:CategoryTradeTax/ram:CategoryCode');
        $taxPercent = $this->getNodeValue($node, "ram:CategoryTradeTax/{$this->cii['percent']}");

        return new AllowanceCharge(
            chargeIndicator: $this->isCharge($this->getNodeValue($node, 'ram:ChargeIndicator/udt:Indicator')),
            amount: $this->readAmount($this->getNodeValue($node, 'ram:ActualAmount'), $currency, 'Rabatt oder Zuschlag: ram:ActualAmount'),
            reasonCode: $this->reasonCode($reasonCode, $reason),
            reason: $reason,
            baseAmount: $this->readAmountOrNull($this->getNodeValue($node, 'ram:BasisAmount'), $currency, 'Rabatt oder Zuschlag: ram:BasisAmount'),
            percentage: $this->readPercentOrNull($this->getNodeValue($node, 'ram:CalculationPercent'), 'Rabatt oder Zuschlag'),
            taxCategory: $this->taxCategory($taxCategoryCode, 'Rabatt oder Zuschlag'),
            taxPercent: $this->readPercentOrNull($taxPercent, 'Rabatt oder Zuschlag')
        );
    }

    /**
     * Steuersumme (BT-110) aus der Kopfsumme mit Aufschlüsselung (BG-23). MINIMUM
     * kennt nur die Summe; eine zweite trägt die Steuer in Buchwährung (BT-111).
     */
    private function parseCiiTaxTotal(string $xpath, CurrencyCode $currency): ?TaxTotal {
        $subtotals = [];

        foreach ($this->nodes("{$xpath}/ram:ApplicableTradeTax") as $taxNode) {
            if (!$taxNode instanceof DOMElement) {
                continue;
            }
            $taxAmount = $this->readAmount($this->getNodeValue($taxNode, 'ram:CalculatedAmount'), $currency, 'Steueraufschlüsselung: ram:CalculatedAmount');
            $taxableAmount = $this->readAmount($this->getNodeValue($taxNode, 'ram:BasisAmount'), $currency, 'Steueraufschlüsselung: ram:BasisAmount');
            $categoryCode = $this->getNodeValue($taxNode, 'ram:CategoryCode');
            $percent = $this->readTaxPercent($this->getNodeValue($taxNode, $this->cii['percent']), $categoryCode, 'Steueraufschlüsselung');

            $subtotals[] = new TaxSubtotal(
                taxableAmount: $taxableAmount,
                taxAmount: $taxAmount,
                category: $this->taxCategory($categoryCode, 'Steueraufschlüsselung') ?? $this->missingTaxCategory('Steueraufschlüsselung'),
                percent: $percent,
                exemptionReason: $this->getNodeValue($taxNode, 'ram:ExemptionReason'),
                exemptionReasonCode: $this->getNodeValue($taxNode, 'ram:ExemptionReasonCode')
            );
        }

        $totals = "{$xpath}/{$this->cii['summation']}/ram:TaxTotalAmount";
        $total = $this->firstNode("{$totals}[@currencyID='{$currency->value}']") ?? $this->firstNode("{$totals}[not(@currencyID)]");
        $this->noticeForeignTaxAmount($totals, $total, $currency);
        $amount = $total !== null ? $this->readAmountOrNull($total->textContent, $currency, 'ram:TaxTotalAmount') : null;

        return $this->taxTotal($amount, $subtotals, $currency, 'ram:TaxTotalAmount');
    }

    private function parseCiiMonetaryTotal(string $xpath, CurrencyCode $currency): MonetaryTotal {
        return new MonetaryTotal(
            // Die Positionssumme kennt das Profil MINIMUM nicht, der Zahlbetrag ist erst seit ZUGFeRD 2.0 Pflicht.
            lineExtensionAmount: $this->readAmountOrNull($this->getCiiValue("{$xpath}/ram:LineTotalAmount"), $currency, 'ram:LineTotalAmount') ?? Money::zero($currency),
            taxExclusiveAmount: $this->readAmount($this->getCiiValue("{$xpath}/ram:TaxBasisTotalAmount"), $currency, 'ram:TaxBasisTotalAmount'),
            taxInclusiveAmount: $this->readAmount($this->getCiiValue("{$xpath}/ram:GrandTotalAmount"), $currency, 'ram:GrandTotalAmount'),
            payableAmount: $this->readAmount($this->getCiiValue("{$xpath}/ram:DuePayableAmount"), $currency, 'ram:DuePayableAmount'),
            allowanceTotalAmount: $this->readAmountOrNull($this->getCiiValue("{$xpath}/ram:AllowanceTotalAmount"), $currency, 'ram:AllowanceTotalAmount'),
            chargeTotalAmount: $this->readAmountOrNull($this->getCiiValue("{$xpath}/ram:ChargeTotalAmount"), $currency, 'ram:ChargeTotalAmount'),
            prepaidAmount: $this->readAmountOrNull($this->getCiiValue("{$xpath}/ram:TotalPrepaidAmount"), $currency, 'ram:TotalPrepaidAmount'),
            payableRoundingAmount: $this->readAmountOrNull($this->getCiiValue("{$xpath}/ram:RoundingAmount"), $currency, 'ram:RoundingAmount')
        );
    }

    // === Common Helpers ===

    /**
     * Rechnungsart (BT-3). Einen Code ohne eigenen Fall behält das Dokument
     * ({@see Document::getInvoiceTypeCode()}); ob Rechnung oder Gutschrift, sagt dann das Wurzelelement.
     */
    private function invoiceType(string $code, string $field): InvoiceType {
        $known = InvoiceType::fromCode($code);
        if ($known !== null) {
            return $known;
        }
        $type = $this->isCreditNote ? InvoiceType::CREDIT_NOTE : InvoiceType::INVOICE;
        $this->notices[] = "Rechnungsart ({$field}) " . ($code === '' ? 'fehlt' : 'ist unbekannt') . ", als {$type->label()} gelesen.";

        return $type;
    }

    /** Zuschlag oder Rabatt nach xsd:boolean; Unlesbares zählt mit Hinweis als Rabatt. */
    private function isCharge(?string $indicator): bool {
        $charge = StringHelper::parseBool($indicator, null, ['true', '1'], ['false', '0']);
        if ($charge === null) {
            $this->notices[] = 'Rabatt oder Zuschlag: Kennzeichen fehlt oder ist unlesbar, als Rabatt gelesen.';
        }

        return $charge ?? false;
    }

    private function payee(?string $name, ?DOMNode $identifier, ?DOMNode $registration): ?Party {
        if ((string) $name === '' && $identifier === null && $registration === null) {
            return null;
        }

        return new Party(
            name: (string) $name,
            legalEntityId: $identifier !== null ? trim($identifier->textContent) : null,
            legalEntityScheme: $this->attribute($identifier, 'schemeID'),
            legalRegistrationId: $registration !== null ? trim($registration->textContent) : null,
            legalRegistrationScheme: $this->attribute($registration, 'schemeID')
        );
    }

    /**
     * Bankverbindung der ersten Anweisung mit IBAN: Sie gehört dem abweichenden
     * Zahlungsempfänger (BG-10), sonst dem Verkäufer.
     *
     * @param list<PaymentInstruction> $instructions
     * @return array{Party, Party|null} Verkäufer und Zahlungsempfänger
     */
    private function withPaymentAccount(Party $seller, ?Party $payee, array $instructions): array {
        foreach ($instructions as $instruction) {
            if ($instruction->getIban() !== null) {
                $holder = ($payee ?? $seller)->withBankingInfo($instruction->getIban(), $instruction->getBic(), accountName: $instruction->getAccountName());

                return $payee === null ? [$holder, null] : [$seller, $holder];
            }
        }

        return [$seller, $payee];
    }

    /**
     * Zahlungsart (BT-81) der ersten Anweisung; ein unbekannter Code bleibt an ihr stehen.
     *
     * @param list<PaymentInstruction> $instructions
     */
    private function paymentMeansCode(array $instructions): ?PaymentMeansCode {
        foreach ($instructions as $instruction) {
            if ($instruction->getTypeCode() !== '' && $instruction->getPaymentMeansCode() === null) {
                $this->notices[] = 'Zahlungsart ist unbekannt, nur an der Zahlungsanweisung übernommen.';
            }
        }

        return ($instructions[0] ?? null)?->getPaymentMeansCode();
    }

    /**
     * @param list<PaymentInstruction> $instructions
     */
    private function addPayment(Document $document, array $instructions, DirectDebit $directDebit): void {
        foreach ($instructions as $instruction) {
            $document->addPaymentInstruction($instruction);
        }
        if ($directDebit->getMandateReference() !== null || $directDebit->getCreditorId() !== null || $directDebit->getDebitedIban() !== null) {
            $document->setDirectDebit($directDebit);
        }
    }

    /** Letztes Element eines XPath, für Hinweise. */
    private function fieldName(string $xpath): string {
        return basename($xpath);
    }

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
                $binary instanceof DOMElement ? $binary : null,
                $document->getProfile()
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
                $binary instanceof DOMElement ? $binary : null,
                $document->getProfile()
            ));
        }
    }

    /**
     * Baut eine Unterlage; ein Anhang über den Grenzen oder mit ungültigem
     * Base64 bleibt ohne Inhalt und hinterlässt einen Hinweis. Dateiname und
     * MIME-Code stammen vom Absender; der Name verliert Pfad und Steuerzeichen.
     */
    private function supportingDocument(string $reference, ?string $description, ?string $uri, ?DOMElement $binary, ERechnungProfile $profile): SupportingDocument {
        if ($binary === null) {
            return new SupportingDocument($reference, $description, $uri);
        }

        $mime = $binary->getAttribute('mimeCode') ?: null;
        $declaredName = $binary->getAttribute('filename') ?: null;
        $filename = $declaredName !== null ? File::sanitizeDisplayName($declaredName) : null;
        $label = $reference !== '' ? $reference : ($filename ?? '?');
        if ($filename !== $declaredName) {
            $this->notices[] = "Anhang {$label}: Dateiname enthielt Pfadanteile oder unzulässige Zeichen, bereinigt übernommen.";
        }
        if ($mime !== null && AttachmentMimeCode::tryFrom($mime)?->isAllowedFor($profile) !== true) {
            $this->notices[] = "Anhang {$label}: MIME-Code ist in diesem Profil nicht zugelassen, unverändert übernommen.";
        }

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
            $this->readDate($this->getNodeValue($node, 'cbc:StartDate'), 'cbc:StartDate'),
            $this->readDate($this->getNodeValue($node, 'cbc:EndDate'), 'cbc:EndDate')
        );
    }

    private function ciiPeriod(?DOMNode $node): ?Period {
        if (!$node instanceof DOMElement) {
            return null;
        }

        return new Period(
            $this->readDate($this->getNodeValue($node, 'ram:StartDateTime/udt:DateTimeString'), 'ram:StartDateTime'),
            $this->readDate($this->getNodeValue($node, 'ram:EndDateTime/udt:DateTimeString'), 'ram:EndDateTime')
        );
    }

    private function attribute(?DOMNode $node, string $name): ?string {
        if (!$node instanceof DOMElement) {
            return null;
        }
        $value = trim($node->getAttribute($name));

        return $value !== '' ? $value : null;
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
