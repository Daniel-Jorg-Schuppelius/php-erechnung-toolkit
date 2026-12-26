<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ERechnungGenerator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Generators;

use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use ERechnungToolkit\Entities\{AllowanceCharge, Document, InvoiceLine, Party, PaymentInstruction, Period, PostalAddress};
use ERechnungToolkit\Enums\{ERechnungProfile, PaymentMeansCode, TaxCategory, UnitCode};
use ERechnungToolkit\Helper\{DecimalText, SupportingDocumentXml, XmlText};
use ERRORToolkit\Traits\ErrorLog;
use RuntimeException;

/**
 * Generator for E-Rechnung XML output.
 *
 * Supports:
 * - UBL 2.1 (Universal Business Language) for XRechnung
 * - UN/CEFACT CII D16B (Cross Industry Invoice) for ZUGFeRD/Factur-X
 */
final class ERechnungGenerator {
    use ErrorLog;
    private const UBL_NS = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
    private const UBL_CN_NS = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
    private const CAC_NS = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
    private const CBC_NS = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    private const CII_NS = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
    private const RAM_NS = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
    private const QDT_NS = 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100';
    private const UDT_NS = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';

    /** Geschäftsprozess (BT-23) nach Peppol BIS Billing 3.0. */
    private const PEPPOL_BILLING_PROCESS = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

    private ?UblSerializer $ublSerializer = null;

    /**
     * Shared UBL building blocks (party, address, allowance, element/amount).
     */
    private function ubl(): UblSerializer {
        return $this->ublSerializer ??= new UblSerializer;
    }

    /**
     * Generates UBL XML for XRechnung.
     */
    public function generateUbl(Document $document): string {
        $this->logDebug('Generating UBL XML', ['id' => $document->getId(), 'type' => $document->getInvoiceType()->name]);

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $isCredit = $document->getInvoiceType()->isCredit();
        $rootNs = $isCredit ? self::UBL_CN_NS : self::UBL_NS;
        $rootTag = $isCredit ? 'CreditNote' : 'Invoice';

        $root = $dom->createElementNS($rootNs, $rootTag);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::CAC_NS);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::CBC_NS);
        $dom->appendChild($root);

        // CustomizationID (Profile)
        $this->addUblElement($dom, $root, 'cbc:CustomizationID', $document->getProfile()->successor()->value);

        // ProfileID
        $this->addUblElement($dom, $root, 'cbc:ProfileID', self::PEPPOL_BILLING_PROCESS);

        // ID (Invoice number)
        $this->addUblElement($dom, $root, 'cbc:ID', $document->getId());

        // IssueDate
        $this->addUblElement($dom, $root, 'cbc:IssueDate', $document->getIssueDate()->format('Y-m-d'));

        // DueDate — eine UBL-CreditNote kennt kein cbc:DueDate; dort trägt
        // cac:PaymentMeans/cbc:PaymentDueDate die Fälligkeit (BT-9).
        if (!$isCredit && $document->getDueDate() !== null) {
            $this->addUblElement($dom, $root, 'cbc:DueDate', $document->getDueDate()->format('Y-m-d'));
        }

        // TaxPointDate: die CreditNote führt es vor dem Typcode, die Invoice nach den Bemerkungen.
        $taxPointDate = $document->getTaxPointDate()?->format('Y-m-d');
        if ($isCredit && $taxPointDate !== null) {
            $this->addUblElement($dom, $root, 'cbc:TaxPointDate', $taxPointDate);
        }

        // InvoiceTypeCode / CreditNoteTypeCode
        $typeTag = $isCredit ? 'cbc:CreditNoteTypeCode' : 'cbc:InvoiceTypeCode';
        $this->addUblElement($dom, $root, $typeTag, $document->getInvoiceTypeCode());

        // Notes
        foreach ($document->getNotes() as $note) {
            $this->addUblElement($dom, $root, 'cbc:Note', $note);
        }

        if (!$isCredit && $taxPointDate !== null) {
            $this->addUblElement($dom, $root, 'cbc:TaxPointDate', $taxPointDate);
        }

        // DocumentCurrencyCode
        $this->addUblElement($dom, $root, 'cbc:DocumentCurrencyCode', $document->getCurrency()->value);

        // BuyerReference
        if ($document->getBuyerReference() !== null) {
            $this->addUblElement($dom, $root, 'cbc:BuyerReference', $document->getBuyerReference());
        }

        // InvoicePeriod (BG-14)
        $invoicingPeriod = $document->getInvoicingPeriod();
        if ($invoicingPeriod !== null && !$invoicingPeriod->isEmpty()) {
            $root->appendChild($this->createUblPeriod($dom, $invoicingPeriod));
        }

        // OrderReference
        if ($document->getOrderReference() !== null) {
            $orderRef = $dom->createElementNS(self::CAC_NS, 'cac:OrderReference');
            $this->addUblElement($dom, $orderRef, 'cbc:ID', $document->getOrderReference());
            $root->appendChild($orderRef);
        }

        // BillingReference (for credit notes)
        if ($document->getPrecedingInvoiceReference() !== null) {
            $billingRef = $dom->createElementNS(self::CAC_NS, 'cac:BillingReference');
            $invoiceDocRef = $dom->createElementNS(self::CAC_NS, 'cac:InvoiceDocumentReference');
            $this->addUblElement($dom, $invoiceDocRef, 'cbc:ID', $document->getPrecedingInvoiceReference());
            $billingRef->appendChild($invoiceDocRef);
            $root->appendChild($billingRef);
        }

        // ContractDocumentReference
        if ($document->getContractReference() !== null) {
            $contractRef = $dom->createElementNS(self::CAC_NS, 'cac:ContractDocumentReference');
            $this->addUblElement($dom, $contractRef, 'cbc:ID', $document->getContractReference());
            $root->appendChild($contractRef);
        }

        // AdditionalDocumentReference: Projekt (BT-11, nur CreditNote), Objektkennung (BT-18) und Unterlagen (BG-24)
        if ($isCredit && $document->getProjectReference() !== null) {
            $projectRef = $dom->createElementNS(self::CAC_NS, 'cac:AdditionalDocumentReference');
            $this->addUblElement($dom, $projectRef, 'cbc:ID', $document->getProjectReference());
            $this->addUblElement($dom, $projectRef, 'cbc:DocumentTypeCode', SupportingDocumentXml::DOCUMENT_TYPE_PROJECT);
            $root->appendChild($projectRef);
        }
        if ($document->getInvoicedObjectIdentifier() !== null) {
            $root->appendChild($this->createUblObjectReference(
                $dom,
                'cac:AdditionalDocumentReference',
                $document->getInvoicedObjectIdentifier(),
                $document->getInvoicedObjectScheme()
            ));
        }
        foreach ($document->getSupportingDocuments() as $supportingDocument) {
            SupportingDocumentXml::ubl($root, $supportingDocument);
        }

        // ProjectReference
        if (!$isCredit && $document->getProjectReference() !== null) {
            $projectRef = $dom->createElementNS(self::CAC_NS, 'cac:ProjectReference');
            $this->addUblElement($dom, $projectRef, 'cbc:ID', $document->getProjectReference());
            $root->appendChild($projectRef);
        }

        // AccountingSupplierParty (Seller); die Gläubiger-ID (BT-90) steht am Zahlungsempfänger, ohne ihn am Verkäufer.
        $payee = $document->getPayee();
        $creditorId = $document->getDirectDebit()?->getCreditorId();
        $supplierParty = $dom->createElementNS(self::CAC_NS, 'cac:AccountingSupplierParty');
        $supplierParty->appendChild($this->ubl()->party($dom, $document->getSeller(), $payee === null ? $creditorId : null));
        $root->appendChild($supplierParty);

        // AccountingCustomerParty (Buyer)
        $customerParty = $dom->createElementNS(self::CAC_NS, 'cac:AccountingCustomerParty');
        $this->addUblParty($dom, $customerParty, $document->getBuyer());
        $root->appendChild($customerParty);

        // PayeeParty (BG-10)
        if ($payee !== null) {
            $root->appendChild($this->ubl()->payeeParty($dom, $payee, $creditorId));
        }

        // Delivery (BG-13): Lieferdatum (BT-72), Lieferort (BT-71, BG-15), Empfänger (BT-70)
        $delivery = $dom->createElementNS(self::CAC_NS, 'cac:Delivery');
        if ($document->getDeliveryDate() !== null) {
            $this->addUblElement($dom, $delivery, 'cbc:ActualDeliveryDate', $document->getDeliveryDate()->format('Y-m-d'));
        }
        if ($document->getDeliveryParty() !== null) {
            $this->addUblDeliverTo($dom, $delivery, $document->getDeliveryParty());
        }
        if ($delivery->hasChildNodes()) {
            $root->appendChild($delivery);
        }

        // PaymentMeans (BG-16)
        $directDebitCarrier = $this->directDebitCarrier($document);
        foreach ($this->paymentInstructions($document) as $index => $instruction) {
            $paymentMeans = $dom->createElementNS(self::CAC_NS, 'cac:PaymentMeans');
            $this->addUblElement($dom, $paymentMeans, 'cbc:PaymentMeansCode', $instruction->getTypeCode());

            // Die Fälligkeit gibt es je Beleg nur einmal (UBL-SR-45).
            if ($isCredit && $index === 0 && $document->getDueDate() !== null) {
                $this->addUblElement($dom, $paymentMeans, 'cbc:PaymentDueDate', $document->getDueDate()->format('Y-m-d'));
            }

            // PaymentID / Verwendungszweck (BT-83)
            if ($document->getRemittanceInformation() !== null) {
                $this->addUblElement($dom, $paymentMeans, 'cbc:PaymentID', $document->getRemittanceInformation());
            }

            if ($instruction->getIban() !== null) {
                $payeeAccount = $dom->createElementNS(self::CAC_NS, 'cac:PayeeFinancialAccount');
                $this->addUblElement($dom, $payeeAccount, 'cbc:ID', $this->normalizeIban($instruction->getIban()));
                if ($instruction->getAccountName() !== null) {
                    $this->addUblElement($dom, $payeeAccount, 'cbc:Name', $instruction->getAccountName());
                }
                if ($instruction->getBic() !== null) {
                    $finInst = $dom->createElementNS(self::CAC_NS, 'cac:FinancialInstitutionBranch');
                    $this->addUblElement($dom, $finInst, 'cbc:ID', $instruction->getBic());
                    $payeeAccount->appendChild($finInst);
                }
                $paymentMeans->appendChild($payeeAccount);
            }
            if ($index === $directDebitCarrier) {
                $this->addUblMandate($dom, $paymentMeans, $document);
            }
            $root->appendChild($paymentMeans);
        }

        // PaymentTerms
        if ($document->getPaymentTerms() !== null && $document->getPaymentTerms()->getNote() !== null) {
            $paymentTerms = $dom->createElementNS(self::CAC_NS, 'cac:PaymentTerms');
            $this->addUblElement($dom, $paymentTerms, 'cbc:Note', $document->getPaymentTerms()->getNote());
            $root->appendChild($paymentTerms);
        }

        // AllowanceCharge (document level)
        foreach ($document->getAllowanceCharges() as $ac) {
            $acElem = $this->createUblAllowanceCharge($dom, $ac, $document->getCurrency()->value);
            $root->appendChild($acElem);
        }

        // TaxTotal
        if ($document->getTaxTotal() !== null) {
            $taxTotal = $dom->createElementNS(self::CAC_NS, 'cac:TaxTotal');
            $taxAmount = $this->addUblElement(
                $dom,
                $taxTotal,
                'cbc:TaxAmount',
                $this->formatAmount($document->getTaxTotal()->getTaxAmount())
            );
            $taxAmount->setAttribute('currencyID', $document->getCurrency()->value);

            foreach ($document->getTaxTotal()->getSubtotals() as $subtotal) {
                $taxSubtotal = $dom->createElementNS(self::CAC_NS, 'cac:TaxSubtotal');

                $taxableAmount = $this->addUblElement(
                    $dom,
                    $taxSubtotal,
                    'cbc:TaxableAmount',
                    $this->formatAmount($subtotal->getTaxableAmount())
                );
                $taxableAmount->setAttribute('currencyID', $document->getCurrency()->value);

                $subTaxAmount = $this->addUblElement(
                    $dom,
                    $taxSubtotal,
                    'cbc:TaxAmount',
                    $this->formatAmount($subtotal->getTaxAmount())
                );
                $subTaxAmount->setAttribute('currencyID', $document->getCurrency()->value);

                $taxCategory = $dom->createElementNS(self::CAC_NS, 'cac:TaxCategory');
                $this->addUblElement($dom, $taxCategory, 'cbc:ID', $subtotal->getCategoryCode());
                // BT-119 auch bei „nicht steuerbar“: EN 16931 erlaubt das Weglassen (BR-48), XRechnung verlangt ihn (BR-DE-14).
                $this->addUblElement($dom, $taxCategory, 'cbc:Percent', $this->formatAmount($subtotal->getPercent()));

                if ($subtotal->getExemptionReasonCode() !== null) {
                    $this->addUblElement($dom, $taxCategory, 'cbc:TaxExemptionReasonCode', $subtotal->getExemptionReasonCode());
                }
                if ($subtotal->getExemptionReason() !== null) {
                    $this->addUblElement($dom, $taxCategory, 'cbc:TaxExemptionReason', $subtotal->getExemptionReason());
                }

                $taxScheme = $dom->createElementNS(self::CAC_NS, 'cac:TaxScheme');
                $this->addUblElement($dom, $taxScheme, 'cbc:ID', 'VAT');
                $taxCategory->appendChild($taxScheme);

                $taxSubtotal->appendChild($taxCategory);
                $taxTotal->appendChild($taxSubtotal);
            }
            $root->appendChild($taxTotal);
        }

        // LegalMonetaryTotal
        if ($document->getMonetaryTotal() !== null) {
            $monetaryTotal = $dom->createElementNS(self::CAC_NS, 'cac:LegalMonetaryTotal');
            $currency = $document->getCurrency()->value;

            $lineExt = $this->addUblElement(
                $dom,
                $monetaryTotal,
                'cbc:LineExtensionAmount',
                $this->formatAmount($document->getMonetaryTotal()->getLineExtensionAmount())
            );
            $lineExt->setAttribute('currencyID', $currency);

            $taxExcl = $this->addUblElement(
                $dom,
                $monetaryTotal,
                'cbc:TaxExclusiveAmount',
                $this->formatAmount($document->getMonetaryTotal()->getTaxExclusiveAmount())
            );
            $taxExcl->setAttribute('currencyID', $currency);

            $taxIncl = $this->addUblElement(
                $dom,
                $monetaryTotal,
                'cbc:TaxInclusiveAmount',
                $this->formatAmount($document->getMonetaryTotal()->getTaxInclusiveAmount())
            );
            $taxIncl->setAttribute('currencyID', $currency);

            if ($document->getMonetaryTotal()->getAllowanceTotalAmount()->isPositive()) {
                $allowance = $this->addUblElement(
                    $dom,
                    $monetaryTotal,
                    'cbc:AllowanceTotalAmount',
                    $this->formatAmount($document->getMonetaryTotal()->getAllowanceTotalAmount())
                );
                $allowance->setAttribute('currencyID', $currency);
            }

            if ($document->getMonetaryTotal()->getChargeTotalAmount()->isPositive()) {
                $charge = $this->addUblElement(
                    $dom,
                    $monetaryTotal,
                    'cbc:ChargeTotalAmount',
                    $this->formatAmount($document->getMonetaryTotal()->getChargeTotalAmount())
                );
                $charge->setAttribute('currencyID', $currency);
            }

            if ($document->getMonetaryTotal()->getPrepaidAmount()->isPositive()) {
                $prepaid = $this->addUblElement(
                    $dom,
                    $monetaryTotal,
                    'cbc:PrepaidAmount',
                    $this->formatAmount($document->getMonetaryTotal()->getPrepaidAmount())
                );
                $prepaid->setAttribute('currencyID', $currency);
            }

            if (!$document->getMonetaryTotal()->getPayableRoundingAmount()->isZero()) {
                $rounding = $this->addUblElement(
                    $dom,
                    $monetaryTotal,
                    'cbc:PayableRoundingAmount',
                    $this->formatAmount($document->getMonetaryTotal()->getPayableRoundingAmount())
                );
                $rounding->setAttribute('currencyID', $currency);
            }

            $payable = $this->addUblElement(
                $dom,
                $monetaryTotal,
                'cbc:PayableAmount',
                $this->formatAmount($document->getMonetaryTotal()->getPayableAmount())
            );
            $payable->setAttribute('currencyID', $currency);

            $root->appendChild($monetaryTotal);
        }

        // Invoice Lines
        $lineTag = $isCredit ? 'cac:CreditNoteLine' : 'cac:InvoiceLine';
        foreach ($document->getLines() as $line) {
            $lineElem = $this->createUblInvoiceLine($dom, $line, $document->getCurrency()->value, $lineTag);
            $root->appendChild($lineElem);
        }

        return $this->serialize($dom);
    }

    /**
     * Generates UN/CEFACT CII XML for ZUGFeRD/Factur-X.
     *
     * Was das Profil nicht kennt, entfällt mit einer Warnung im Protokoll: MINIMUM
     * trägt nur Nummer, Datum, Parteien und Gesamtbeträge, BASIC WL keine Positionen.
     */
    public function generateCii(Document $document): string {
        $this->logDebug('Generating CII XML', ['id' => $document->getId(), 'type' => $document->getInvoiceType()->name]);

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $root = $dom->createElementNS(self::CII_NS, 'rsm:CrossIndustryInvoice');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ram', self::RAM_NS);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:qdt', self::QDT_NS);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:udt', self::UDT_NS);
        $dom->appendChild($root);

        // ExchangedDocumentContext
        $context = $dom->createElementNS(self::CII_NS, 'rsm:ExchangedDocumentContext');
        // Geschäftsprozess (BT-23): für XRechnung Pflicht (PEPPOL-EN16931-R001), wie cbc:ProfileID im UBL-Zweig.
        if ($document->getProfile()->isXRechnung()) {
            $businessProcess = $dom->createElementNS(self::RAM_NS, 'ram:BusinessProcessSpecifiedDocumentContextParameter');
            $this->addCiiElement($dom, $businessProcess, 'ram:ID', self::PEPPOL_BILLING_PROCESS);
            $context->appendChild($businessProcess);
        }
        $guideline = $dom->createElementNS(self::RAM_NS, 'ram:GuidelineSpecifiedDocumentContextParameter');
        // Altprofile (ZUGFeRD 1.0) werden nur gelesen; geschrieben wird stets das ZUGFeRD-2.x-Gegenstück.
        $this->addCiiElement($dom, $guideline, 'ram:ID', $document->getProfile()->successor()->value);
        $context->appendChild($guideline);
        $root->appendChild($context);

        // ExchangedDocument
        $exchangedDoc = $dom->createElementNS(self::CII_NS, 'rsm:ExchangedDocument');
        $this->addCiiElement($dom, $exchangedDoc, 'ram:ID', $document->getId());
        $this->addCiiElement($dom, $exchangedDoc, 'ram:TypeCode', $document->getInvoiceTypeCode());

        $issueDateTime = $dom->createElementNS(self::RAM_NS, 'ram:IssueDateTime');
        $dateTimeString = $dom->createElementNS(self::UDT_NS, 'udt:DateTimeString');
        $dateTimeString->setAttribute('format', '102');
        $dateTimeString->textContent = $document->getIssueDate()->format('Ymd');
        $issueDateTime->appendChild($dateTimeString);
        $exchangedDoc->appendChild($issueDateTime);

        $profile = $document->getProfile();
        if (!$profile->supportsLines() && $document->getLines() !== []) {
            $this->logWarning('Profil ohne Positionen: Rechnungspositionen entfallen', ['profile' => $profile->name]);
        }
        if ($profile->successor() === ERechnungProfile::MINIMUM) {
            $root->appendChild($exchangedDoc);
            $root->appendChild($this->createCiiMinimumTransaction($dom, $document));

            return $this->serialize($dom);
        }

        foreach ($document->getNotes() as $note) {
            $includedNote = $dom->createElementNS(self::RAM_NS, 'ram:IncludedNote');
            $this->addCiiElement($dom, $includedNote, 'ram:Content', $note);
            $exchangedDoc->appendChild($includedNote);
        }
        $root->appendChild($exchangedDoc);

        // SupplyChainTradeTransaction
        $transaction = $dom->createElementNS(self::CII_NS, 'rsm:SupplyChainTradeTransaction');

        // Invoice Lines
        foreach ($profile->supportsLines() ? $document->getLines() : [] as $line) {
            $lineItem = $this->createCiiLineItem($dom, $line, $document->getCurrency()->value, $profile);
            $transaction->appendChild($lineItem);
        }

        // ApplicableHeaderTradeAgreement
        $agreement = $dom->createElementNS(self::RAM_NS, 'ram:ApplicableHeaderTradeAgreement');

        if ($document->getBuyerReference() !== null) {
            $this->addCiiElement($dom, $agreement, 'ram:BuyerReference', $document->getBuyerReference());
        }

        // Seller
        $sellerParty = $dom->createElementNS(self::RAM_NS, 'ram:SellerTradeParty');
        $this->addCiiParty($dom, $sellerParty, $document->getSeller(), $profile);
        $agreement->appendChild($sellerParty);

        // Buyer
        $buyerParty = $dom->createElementNS(self::RAM_NS, 'ram:BuyerTradeParty');
        $this->addCiiParty($dom, $buyerParty, $document->getBuyer(), $profile);
        $agreement->appendChild($buyerParty);

        if ($document->getOrderReference() !== null) {
            $buyerOrderRef = $dom->createElementNS(self::RAM_NS, 'ram:BuyerOrderReferencedDocument');
            $this->addCiiElement($dom, $buyerOrderRef, 'ram:IssuerAssignedID', $document->getOrderReference());
            $agreement->appendChild($buyerOrderRef);
        }

        if ($document->getContractReference() !== null) {
            $contractRef = $dom->createElementNS(self::RAM_NS, 'ram:ContractReferencedDocument');
            $this->addCiiElement($dom, $contractRef, 'ram:IssuerAssignedID', $document->getContractReference());
            $agreement->appendChild($contractRef);
        }

        // AdditionalReferencedDocument: Unterlagen (BG-24) und Objektkennung (BT-18).
        // MINIMUM bis BASIC kennen das Element nicht; DocumentRulesValidator meldet das.
        if ($document->getProfile()->supportsReferencedDocuments()) {
            foreach ($document->getSupportingDocuments() as $supportingDocument) {
                SupportingDocumentXml::cii($agreement, $supportingDocument);
            }
            if ($document->getInvoicedObjectIdentifier() !== null) {
                $agreement->appendChild($this->createCiiObjectReference(
                    $dom,
                    $document->getInvoicedObjectIdentifier(),
                    $document->getInvoicedObjectScheme()
                ));
            }
        } elseif ($document->getSupportingDocuments() !== [] || $document->getInvoicedObjectIdentifier() !== null) {
            $this->logWarning('Profil ohne AdditionalReferencedDocument: Unterlagen und Objektkennung entfallen', ['profile' => $document->getProfile()->name]);
        }

        // SpecifiedProcuringProject: Projekt (BT-11); CII verlangt neben der Kennung einen Namen.
        if ($document->getProjectReference() !== null && $document->getProfile()->supportsFullModel()) {
            $project = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedProcuringProject');
            $this->addCiiElement($dom, $project, 'ram:ID', $document->getProjectReference());
            $this->addCiiElement($dom, $project, 'ram:Name', 'Project reference');
            $agreement->appendChild($project);
        }

        $transaction->appendChild($agreement);

        // ApplicableHeaderTradeDelivery — XSD-Sequenz: ShipToTradeParty vor ActualDeliverySupplyChainEvent.
        $delivery = $dom->createElementNS(self::RAM_NS, 'ram:ApplicableHeaderTradeDelivery');
        if ($document->getDeliveryParty() !== null) {
            if ($document->getProfile()->supportsDeliverTo()) {
                $delivery->appendChild($this->createCiiShipToParty($dom, $document->getDeliveryParty()));
            } else {
                $this->logWarning('Profil ohne Lieferpartei: Lieferort und Lieferanschrift entfallen', ['profile' => $document->getProfile()->name]);
            }
        }
        if ($document->getDeliveryDate() !== null) {
            $occurrence = $dom->createElementNS(self::RAM_NS, 'ram:ActualDeliverySupplyChainEvent');
            $occurrenceDateTime = $dom->createElementNS(self::RAM_NS, 'ram:OccurrenceDateTime');
            $dateTimeStr = $dom->createElementNS(self::UDT_NS, 'udt:DateTimeString');
            $dateTimeStr->setAttribute('format', '102');
            $dateTimeStr->textContent = $document->getDeliveryDate()->format('Ymd');
            $occurrenceDateTime->appendChild($dateTimeStr);
            $occurrence->appendChild($occurrenceDateTime);
            $delivery->appendChild($occurrence);
        }
        $transaction->appendChild($delivery);

        // ApplicableHeaderTradeSettlement
        $settlement = $dom->createElementNS(self::RAM_NS, 'ram:ApplicableHeaderTradeSettlement');

        // CreditorReferenceID / Gläubiger-ID (BT-90)
        $supportsPayment = $document->getProfile()->supportsPayment();
        $creditorId = $document->getDirectDebit()?->getCreditorId();
        if ($creditorId !== null && $supportsPayment) {
            $this->addCiiElement($dom, $settlement, 'ram:CreditorReferenceID', $creditorId);
        }

        // PaymentReference / Verwendungszweck (BT-83)
        if ($document->getRemittanceInformation() !== null) {
            $this->addCiiElement($dom, $settlement, 'ram:PaymentReference', $document->getRemittanceInformation());
        }

        $this->addCiiElement($dom, $settlement, 'ram:InvoiceCurrencyCode', $document->getCurrency()->value);

        // PayeeTradeParty (BG-10)
        if ($document->getPayee() !== null) {
            if ($supportsPayment) {
                $settlement->appendChild($this->createCiiPayee($dom, $document->getPayee()));
            } else {
                $this->logWarning('Profil ohne Zahlungsempfänger: PayeeTradeParty entfällt', ['profile' => $document->getProfile()->name]);
            }
        }

        // PaymentMeans (BG-16)
        $directDebitCarrier = $this->directDebitCarrier($document);
        foreach ($this->paymentInstructions($document) as $index => $instruction) {
            $paymentMeans = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTradeSettlementPaymentMeans');
            $this->addCiiElement($dom, $paymentMeans, 'ram:TypeCode', $instruction->getTypeCode());

            $debitedIban = $index === $directDebitCarrier ? $document->getDirectDebit()?->getDebitedIban() : null;
            if ($debitedIban !== null) {
                $payerAccount = $dom->createElementNS(self::RAM_NS, 'ram:PayerPartyDebtorFinancialAccount');
                $this->addCiiElement($dom, $payerAccount, 'ram:IBANID', $this->normalizeIban($debitedIban));
                $paymentMeans->appendChild($payerAccount);
            }

            if ($instruction->getIban() !== null) {
                $payeeAccount = $dom->createElementNS(self::RAM_NS, 'ram:PayeePartyCreditorFinancialAccount');
                $this->addCiiElement($dom, $payeeAccount, 'ram:IBANID', $this->normalizeIban($instruction->getIban()));
                if ($instruction->getAccountName() !== null && $profile->supportsFullModel()) {
                    $this->addCiiElement($dom, $payeeAccount, 'ram:AccountName', $instruction->getAccountName());
                }
                $paymentMeans->appendChild($payeeAccount);
            }
            if ($instruction->getIban() !== null && $instruction->getBic() !== null && $profile->supportsFullModel()) {
                $payeeInst = $dom->createElementNS(self::RAM_NS, 'ram:PayeeSpecifiedCreditorFinancialInstitution');
                $this->addCiiElement($dom, $payeeInst, 'ram:BICID', $instruction->getBic());
                $paymentMeans->appendChild($payeeInst);
            }
            $settlement->appendChild($paymentMeans);
        }

        // Tax
        if ($document->getTaxTotal() !== null) {
            foreach ($document->getTaxTotal()->getSubtotals() as $subtotal) {
                $tax = $dom->createElementNS(self::RAM_NS, 'ram:ApplicableTradeTax');
                $this->addCiiElement($dom, $tax, 'ram:CalculatedAmount', $this->formatAmount($subtotal->getTaxAmount()));
                $this->addCiiElement($dom, $tax, 'ram:TypeCode', 'VAT');
                if ($subtotal->getExemptionReason() !== null) {
                    $this->addCiiElement($dom, $tax, 'ram:ExemptionReason', $subtotal->getExemptionReason());
                }
                $this->addCiiElement($dom, $tax, 'ram:BasisAmount', $this->formatAmount($subtotal->getTaxableAmount()));
                $this->addCiiElement($dom, $tax, 'ram:CategoryCode', $subtotal->getCategoryCode());
                if ($subtotal->getExemptionReasonCode() !== null) {
                    $this->addCiiElement($dom, $tax, 'ram:ExemptionReasonCode', $subtotal->getExemptionReasonCode());
                }
                // Steuerdatum (BT-7): CII führt es je Steuergruppe, für alle gleich.
                if ($document->getTaxPointDate() !== null && $document->getProfile()->supportsFullModel()) {
                    $taxPoint = $dom->createElementNS(self::RAM_NS, 'ram:TaxPointDate');
                    $this->addCiiElement($dom, $taxPoint, 'udt:DateString', $document->getTaxPointDate()->format('Ymd'))->setAttribute('format', '102');
                    $tax->appendChild($taxPoint);
                }
                // BT-119 auch bei „nicht steuerbar“ (BR-DE-14), wie im UBL-Zweig.
                $this->addCiiElement($dom, $tax, 'ram:RateApplicablePercent', $this->formatAmount($subtotal->getPercent()));
                $settlement->appendChild($tax);
            }
        }

        // Rechnungszeitraum (BG-14) — XSD-Sequenz: nach ApplicableTradeTax, vor den Rabatten.
        $invoicingPeriod = $document->getInvoicingPeriod();
        if ($invoicingPeriod !== null && !$invoicingPeriod->isEmpty() && $document->getProfile()->supportsInvoicingPeriod()) {
            $settlement->appendChild($this->createCiiPeriod($dom, $invoicingPeriod));
        }

        // Dokument-Rabatte/-Zuschläge (BG-20/BG-21) — nach ApplicableTradeTax,
        // vor SpecifiedTradePaymentTerms (XSD-Sequenz TradeSettlementType).
        foreach ($document->getAllowanceCharges() as $ac) {
            $settlement->appendChild($this->createCiiAllowanceCharge($dom, $ac, withTax: true));
        }

        // PaymentTerms — die Fälligkeit (BT-9) steht in CII nur hier. Eine
        // Rechnung mit Fälligkeit, aber ohne Zahlungsbedingungen braucht den
        // Block trotzdem, sonst fehlt BT-9 und BR-CO-25 schlägt an (UBL trägt
        // BT-9 als cbc:DueDate im Kopf).
        $mandate = $supportsPayment ? $this->mandateReference($document) : null;
        if ($document->getPaymentTerms() !== null || $document->getDueDate() !== null || $mandate !== null) {
            $paymentTerms = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTradePaymentTerms');
            if ($document->getPaymentTerms()?->getNote() !== null) {
                $this->addCiiElement($dom, $paymentTerms, 'ram:Description', $document->getPaymentTerms()->getNote());
            }
            if ($document->getDueDate() !== null) {
                $dueDateTime = $dom->createElementNS(self::RAM_NS, 'ram:DueDateDateTime');
                $dateTimeStr = $dom->createElementNS(self::UDT_NS, 'udt:DateTimeString');
                $dateTimeStr->setAttribute('format', '102');
                $dateTimeStr->textContent = $document->getDueDate()->format('Ymd');
                $dueDateTime->appendChild($dateTimeStr);
                $paymentTerms->appendChild($dueDateTime);
            }
            if ($mandate !== null) {
                $this->addCiiElement($dom, $paymentTerms, 'ram:DirectDebitMandateID', $mandate);
            }
            $settlement->appendChild($paymentTerms);
        }

        // MonetaryTotal
        if ($document->getMonetaryTotal() !== null) {
            $summation = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTradeSettlementHeaderMonetarySummation');
            $this->addCiiElement(
                $dom,
                $summation,
                'ram:LineTotalAmount',
                $this->formatAmount($document->getMonetaryTotal()->getLineExtensionAmount())
            );

            if ($document->getMonetaryTotal()->getChargeTotalAmount()->isPositive()) {
                $this->addCiiElement(
                    $dom,
                    $summation,
                    'ram:ChargeTotalAmount',
                    $this->formatAmount($document->getMonetaryTotal()->getChargeTotalAmount())
                );
            }
            if ($document->getMonetaryTotal()->getAllowanceTotalAmount()->isPositive()) {
                $this->addCiiElement(
                    $dom,
                    $summation,
                    'ram:AllowanceTotalAmount',
                    $this->formatAmount($document->getMonetaryTotal()->getAllowanceTotalAmount())
                );
            }

            $this->addCiiElement(
                $dom,
                $summation,
                'ram:TaxBasisTotalAmount',
                $this->formatAmount($document->getMonetaryTotal()->getTaxExclusiveAmount())
            );

            $taxTotal = $this->addCiiElement(
                $dom,
                $summation,
                'ram:TaxTotalAmount',
                $this->formatAmount($document->getTaxTotal()?->getTaxAmount())
            );
            $taxTotal->setAttribute('currencyID', $document->getCurrency()->value);

            // Rundungsbetrag (BT-114): ohne ihn geht der Zahlbetrag nicht auf (BR-CO-16).
            if (!$document->getMonetaryTotal()->getPayableRoundingAmount()->isZero()) {
                if ($document->getProfile()->supportsFullModel()) {
                    $this->addCiiElement(
                        $dom,
                        $summation,
                        'ram:RoundingAmount',
                        $this->formatAmount($document->getMonetaryTotal()->getPayableRoundingAmount())
                    );
                } else {
                    $this->logWarning('Profil ohne Rundungsbetrag: BT-114 entfällt', ['profile' => $document->getProfile()->name]);
                }
            }

            $this->addCiiElement(
                $dom,
                $summation,
                'ram:GrandTotalAmount',
                $this->formatAmount($document->getMonetaryTotal()->getTaxInclusiveAmount())
            );

            if ($document->getMonetaryTotal()->getPrepaidAmount()->isPositive()) {
                $this->addCiiElement(
                    $dom,
                    $summation,
                    'ram:TotalPrepaidAmount',
                    $this->formatAmount($document->getMonetaryTotal()->getPrepaidAmount())
                );
            }

            $this->addCiiElement(
                $dom,
                $summation,
                'ram:DuePayableAmount',
                $this->formatAmount($document->getMonetaryTotal()->getPayableAmount())
            );

            $settlement->appendChild($summation);
        }

        // Rechnungsbezug einer Gutschrift/Korrektur (BT-25) — letztes Element
        // der XSD-Sequenz, nach der Summenzeile.
        if ($document->getPrecedingInvoiceReference() !== null) {
            $invoiceRef = $dom->createElementNS(self::RAM_NS, 'ram:InvoiceReferencedDocument');
            $this->addCiiElement($dom, $invoiceRef, 'ram:IssuerAssignedID', $document->getPrecedingInvoiceReference());
            $settlement->appendChild($invoiceRef);
        }

        $transaction->appendChild($settlement);
        $root->appendChild($transaction);

        return $this->serialize($dom);
    }

    /**
     * Rechnungskopf im Profil MINIMUM: Käuferreferenz (BT-10), Name und
     * Registernummer der Parteien, Land und Steuerkennungen des Verkäufers,
     * Bestellnummer (BT-13), Währung und Gesamtbeträge.
     */
    private function createCiiMinimumTransaction(DOMDocument $dom, Document $document): DOMElement {
        $transaction = $dom->createElementNS(self::CII_NS, 'rsm:SupplyChainTradeTransaction');

        $agreement = $dom->createElementNS(self::RAM_NS, 'ram:ApplicableHeaderTradeAgreement');
        if ($document->getBuyerReference() !== null) {
            $this->addCiiElement($dom, $agreement, 'ram:BuyerReference', $document->getBuyerReference());
        }

        $seller = $document->getSeller();
        $sellerParty = $dom->createElementNS(self::RAM_NS, 'ram:SellerTradeParty');
        $this->addCiiElement($dom, $sellerParty, 'ram:Name', $seller->getName());
        $this->addCiiLegalOrganization($dom, $sellerParty, $seller);
        $country = $seller->getPostalAddress()?->getCountryCode();
        if ($country !== null) {
            $address = $dom->createElementNS(self::RAM_NS, 'ram:PostalTradeAddress');
            $this->addCiiElement($dom, $address, 'ram:CountryID', $country);
            $sellerParty->appendChild($address);
        }
        $this->addCiiTaxRegistrations($dom, $sellerParty, $seller);
        $agreement->appendChild($sellerParty);

        $buyerParty = $dom->createElementNS(self::RAM_NS, 'ram:BuyerTradeParty');
        $this->addCiiElement($dom, $buyerParty, 'ram:Name', $document->getBuyer()->getName());
        $this->addCiiLegalOrganization($dom, $buyerParty, $document->getBuyer());
        $agreement->appendChild($buyerParty);

        if ($document->getOrderReference() !== null) {
            $order = $dom->createElementNS(self::RAM_NS, 'ram:BuyerOrderReferencedDocument');
            $this->addCiiElement($dom, $order, 'ram:IssuerAssignedID', $document->getOrderReference());
            $agreement->appendChild($order);
        }
        $transaction->appendChild($agreement);
        $transaction->appendChild($dom->createElementNS(self::RAM_NS, 'ram:ApplicableHeaderTradeDelivery'));

        $settlement = $dom->createElementNS(self::RAM_NS, 'ram:ApplicableHeaderTradeSettlement');
        $this->addCiiElement($dom, $settlement, 'ram:InvoiceCurrencyCode', $document->getCurrency()->value);
        $total = $document->getMonetaryTotal();
        if ($total !== null) {
            $summation = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTradeSettlementHeaderMonetarySummation');
            $this->addCiiElement($dom, $summation, 'ram:TaxBasisTotalAmount', $this->formatAmount($total->getTaxExclusiveAmount()));
            $this->addCiiElement($dom, $summation, 'ram:TaxTotalAmount', $this->formatAmount($document->getTaxAmount()))
                ->setAttribute('currencyID', $document->getCurrency()->value);
            $this->addCiiElement($dom, $summation, 'ram:GrandTotalAmount', $this->formatAmount($total->getTaxInclusiveAmount()));
            $this->addCiiElement($dom, $summation, 'ram:DuePayableAmount', $this->formatAmount($total->getPayableAmount()));
            $settlement->appendChild($summation);
        }
        $transaction->appendChild($settlement);

        return $transaction;
    }

    // === Helper Methods ===

    private function serialize(DOMDocument $dom): string {
        $xml = $dom->saveXML();
        if ($xml === false) {
            self::logErrorAndThrow(RuntimeException::class, 'XML-Dokument konnte nicht serialisiert werden.');
        }

        return $xml;
    }

    private function addUblElement(DOMDocument $dom, DOMElement $parent, string $name, string $value): DOMElement {
        return $this->ubl()->element($dom, $parent, $name, $value);
    }

    private function addCiiElement(DOMDocument $dom, DOMElement $parent, string $name, string $value): DOMElement {
        [$prefix, $localName] = explode(':', $name);
        $ns = match ($prefix) {
            'ram' => self::RAM_NS,
            'udt' => self::UDT_NS,
            'qdt' => self::QDT_NS,
            default => self::CII_NS,
        };
        $elem = $dom->createElementNS($ns, $name, XmlText::escape($value));
        $parent->appendChild($elem);
        return $elem;
    }

    /**
     * Normalizes an IBAN for XML emission per EN 16931: no spaces, uppercase.
     *
     * The Party entity stores the IBAN in human-readable 4-character blocks for
     * display/HTML output; for the UBL/CII payload it must be emitted without
     * separators.
     */
    private function normalizeIban(?string $iban): string {
        return $this->ubl()->normalizeIban($iban);
    }

    /**
     * Zahlungsanweisungen (BG-16): die am Beleg, sonst eine aus Zahlungsart und
     * Bankverbindung des Zahlungsempfängers oder des Verkäufers, bei Lastschrift ohne diese.
     *
     * @return list<PaymentInstruction>
     */
    private function paymentInstructions(Document $document): array {
        $given = $document->getPaymentInstructions();
        if ($given !== []) {
            // Ohne Zahlungsart wäre der Beleg ungültig (BR-49).
            return array_map(static fn (PaymentInstruction $i): PaymentInstruction => $i->getTypeCode() !== '' ? $i : new PaymentInstruction(
                PaymentMeansCode::CREDIT_TRANSFER->value,
                $i->getIban(),
                $i->getBic(),
                $i->getAccountName()
            ), $given);
        }

        $payee = $document->getPayee();
        $account = $payee !== null && $payee->hasBankingInfo() ? $payee : $document->getSeller();
        $code = $document->getPaymentMeansCode();
        if ($code?->isDirectDebit() === true) {
            // Eingezogen wird vom Konto des Käufers (BT-91); ein Überweisungskonto (BG-17) wäre falsch (BR-DE-25-b).
            return [new PaymentInstruction($code->value)];
        }
        if ($code === null && !$account->hasBankingInfo()) {
            return [];
        }

        return [new PaymentInstruction(
            ($code ?? PaymentMeansCode::CREDIT_TRANSFER)->value,
            $account->getIban(),
            $account->getBic(),
            $account->getPaymentAccountName()
        )];
    }

    /** Anweisung, die die Lastschrift (BG-19) trägt: die erste mit Lastschriftcode, sonst die erste. */
    private function directDebitCarrier(Document $document): int {
        foreach ($this->paymentInstructions($document) as $index => $instruction) {
            if ($instruction->getPaymentMeansCode()?->isDirectDebit() === true) {
                return $index;
            }
        }

        return 0;
    }

    /** Mandatsreferenz (BT-89) der Lastschrift oder der Zahlungsbedingungen. */
    private function mandateReference(Document $document): ?string {
        return $document->getDirectDebit()?->getMandateReference() ?? $document->getPaymentTerms()?->getMandateReference();
    }

    private function addUblMandate(DOMDocument $dom, DOMElement $paymentMeans, Document $document): void {
        $reference = $this->mandateReference($document);
        $debitedIban = $document->getDirectDebit()?->getDebitedIban();
        if ($reference === null && $debitedIban === null) {
            return;
        }

        $mandate = $dom->createElementNS(self::CAC_NS, 'cac:PaymentMandate');
        if ($reference !== null) {
            $this->addUblElement($dom, $mandate, 'cbc:ID', $reference);
        }
        if ($debitedIban !== null) {
            $payerAccount = $dom->createElementNS(self::CAC_NS, 'cac:PayerFinancialAccount');
            $this->addUblElement($dom, $payerAccount, 'cbc:ID', $this->normalizeIban($debitedIban));
            $mandate->appendChild($payerAccount);
        }
        $paymentMeans->appendChild($mandate);
    }

    private function addUblParty(DOMDocument $dom, DOMElement $parent, Party $party): void {
        $parent->appendChild($this->ubl()->party($dom, $party));
    }

    /**
     * CII-Partei in XSD-Sequenz (TradePartyType D16B): ID, Name,
     * SpecifiedLegalOrganization, DefinedTradeContact, PostalTradeAddress,
     * URIUniversalCommunication, SpecifiedTaxRegistration.
     */
    private function addCiiParty(DOMDocument $dom, DOMElement $parent, Party $party, ERechnungProfile $profile): void {
        if ($party->getLegalEntityId() !== null) {
            $id = $this->addCiiElement($dom, $parent, 'ram:ID', $party->getLegalEntityId());
            if ($party->getLegalEntityScheme() !== null) {
                $id->setAttribute('schemeID', $party->getLegalEntityScheme());
            }
        }

        $this->addCiiElement($dom, $parent, 'ram:Name', $party->getName());

        $this->addCiiLegalOrganization($dom, $parent, $party);

        if ($party->hasContactInfo() && $profile->supportsFullModel()) {
            $contact = $dom->createElementNS(self::RAM_NS, 'ram:DefinedTradeContact');
            if ($party->getContactName() !== null) {
                $this->addCiiElement($dom, $contact, 'ram:PersonName', $party->getContactName());
            }
            if ($party->getContactPhone() !== null) {
                $phone = $dom->createElementNS(self::RAM_NS, 'ram:TelephoneUniversalCommunication');
                $this->addCiiElement($dom, $phone, 'ram:CompleteNumber', $party->getContactPhone());
                $contact->appendChild($phone);
            }
            if ($party->getContactEmail() !== null) {
                $email = $dom->createElementNS(self::RAM_NS, 'ram:EmailURIUniversalCommunication');
                $this->addCiiElement($dom, $email, 'ram:URIID', $party->getContactEmail());
                $contact->appendChild($email);
            }
            $parent->appendChild($contact);
        }

        if ($party->getPostalAddress() !== null) {
            $parent->appendChild($this->createCiiAddress($dom, $party->getPostalAddress()));
        }

        if ($party->hasEndpoint()) {
            $uriComm = $dom->createElementNS(self::RAM_NS, 'ram:URIUniversalCommunication');
            $uriId = $this->addCiiElement($dom, $uriComm, 'ram:URIID', $party->getEndpointId() ?? '');
            $uriId->setAttribute('schemeID', $party->getEndpointScheme() ?? '');
            $parent->appendChild($uriComm);
        }

        $this->addCiiTaxRegistrations($dom, $parent, $party);
    }

    /** Rechtliche Registrierung (BT-30, BT-47). */
    private function addCiiLegalOrganization(DOMDocument $dom, DOMElement $parent, Party $party): void {
        if ($party->getLegalRegistrationId() === null) {
            return;
        }

        $legalOrganization = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedLegalOrganization');
        $legalId = $this->addCiiElement($dom, $legalOrganization, 'ram:ID', $party->getLegalRegistrationId());
        if ($party->getLegalRegistrationScheme() !== null) {
            $legalId->setAttribute('schemeID', $party->getLegalRegistrationScheme());
        }
        $parent->appendChild($legalOrganization);
    }

    /** USt-IdNr. (BT-31, BT-48) und Steuernummer (BT-32). */
    private function addCiiTaxRegistrations(DOMDocument $dom, DOMElement $parent, Party $party): void {
        if ($party->hasVatId()) {
            $taxReg = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTaxRegistration');
            $taxId = $this->addCiiElement($dom, $taxReg, 'ram:ID', $party->getVatId() ?? '');
            $taxId->setAttribute('schemeID', 'VA');
            $parent->appendChild($taxReg);
        }

        // National tax registration / Steuernummer (BT-32) with schemeID = FC.
        if ($party->getTaxRegistrationId() !== null) {
            $taxRegFc = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTaxRegistration');
            $taxIdFc = $this->addCiiElement($dom, $taxRegFc, 'ram:ID', $party->getTaxRegistrationId());
            $taxIdFc->setAttribute('schemeID', 'FC');
            $parent->appendChild($taxRegFc);
        }
    }

    /**
     * CII-Anschrift (`ram:PostalTradeAddress`) in XSD-Sequenz: PostcodeCode,
     * LineOne, LineTwo, CityName, CountryID, CountrySubDivisionName.
     */
    private function createCiiAddress(DOMDocument $dom, PostalAddress $addr): DOMElement {
        $address = $dom->createElementNS(self::RAM_NS, 'ram:PostalTradeAddress');
        if ($addr->getPostalCode() !== null) {
            $this->addCiiElement($dom, $address, 'ram:PostcodeCode', $addr->getPostalCode());
        }
        if ($addr->getStreetName() !== null) {
            $this->addCiiElement($dom, $address, 'ram:LineOne', $addr->getStreetName());
        }
        if ($addr->getAdditionalStreetName() !== null) {
            $this->addCiiElement($dom, $address, 'ram:LineTwo', $addr->getAdditionalStreetName());
        }
        if ($addr->getCity() !== null) {
            $this->addCiiElement($dom, $address, 'ram:CityName', $addr->getCity());
        }
        if ($addr->getCountryCode() !== null) {
            $this->addCiiElement($dom, $address, 'ram:CountryID', $addr->getCountryCode());
        }
        if ($addr->getCountrySubdivision() !== null) {
            $this->addCiiElement($dom, $address, 'ram:CountrySubDivisionName', $addr->getCountrySubdivision());
        }

        return $address;
    }

    /**
     * Lieferpartei (BG-13) als `ram:ShipToTradeParty`: Ortskennung (BT-71) mit
     * Schema als GlobalID, sonst als ID; Name (BT-70); Anschrift (BG-15).
     */
    private function createCiiShipToParty(DOMDocument $dom, Party $party): DOMElement {
        $shipTo = $dom->createElementNS(self::RAM_NS, 'ram:ShipToTradeParty');
        $locationId = $party->getLegalEntityId();
        if ($locationId !== null) {
            $scheme = $party->getLegalEntityScheme();
            $id = $this->addCiiElement($dom, $shipTo, $scheme !== null ? 'ram:GlobalID' : 'ram:ID', $locationId);
            if ($scheme !== null) {
                $id->setAttribute('schemeID', $scheme);
            }
        }
        if ($party->getName() !== '') {
            $this->addCiiElement($dom, $shipTo, 'ram:Name', $party->getName());
        }
        if ($party->getPostalAddress() !== null) {
            $shipTo->appendChild($this->createCiiAddress($dom, $party->getPostalAddress()));
        }

        return $shipTo;
    }

    /**
     * Zahlungsempfänger (BG-10) als `ram:PayeeTradeParty`: Kennung (BT-60) mit
     * Schema als GlobalID, sonst als ID; Name (BT-59); Registernummer (BT-61).
     */
    private function createCiiPayee(DOMDocument $dom, Party $payee): DOMElement {
        $elem = $dom->createElementNS(self::RAM_NS, 'ram:PayeeTradeParty');
        $scheme = $payee->getLegalEntityScheme();
        if ($payee->getLegalEntityId() !== null) {
            $id = $this->addCiiElement($dom, $elem, $scheme !== null ? 'ram:GlobalID' : 'ram:ID', $payee->getLegalEntityId());
            if ($scheme !== null) {
                $id->setAttribute('schemeID', $scheme);
            }
        }
        $this->addCiiElement($dom, $elem, 'ram:Name', $payee->getName());
        if ($payee->getLegalRegistrationId() !== null) {
            $organization = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedLegalOrganization');
            $legalId = $this->addCiiElement($dom, $organization, 'ram:ID', $payee->getLegalRegistrationId());
            if ($payee->getLegalRegistrationScheme() !== null) {
                $legalId->setAttribute('schemeID', $payee->getLegalRegistrationScheme());
            }
            $elem->appendChild($organization);
        }

        return $elem;
    }

    /**
     * Lieferort (BT-71, BG-15) und Empfänger (BT-70) in der UBL-Sequenz von
     * cac:Delivery: DeliveryLocation vor DeliveryParty.
     */
    private function addUblDeliverTo(DOMDocument $dom, DOMElement $delivery, Party $party): void {
        $locationId = $party->getLegalEntityId();
        $address = $party->getPostalAddress();
        if ($locationId !== null || $address !== null) {
            $location = $dom->createElementNS(self::CAC_NS, 'cac:DeliveryLocation');
            if ($locationId !== null) {
                $id = $this->addUblElement($dom, $location, 'cbc:ID', $locationId);
                if ($party->getLegalEntityScheme() !== null) {
                    $id->setAttribute('schemeID', $party->getLegalEntityScheme());
                }
            }
            if ($address !== null) {
                $location->appendChild($this->ubl()->postalAddress($dom, $address, 'cac:Address'));
            }
            $delivery->appendChild($location);
        }

        if ($party->getName() !== '') {
            $deliveryParty = $dom->createElementNS(self::CAC_NS, 'cac:DeliveryParty');
            $partyName = $dom->createElementNS(self::CAC_NS, 'cac:PartyName');
            $this->addUblElement($dom, $partyName, 'cbc:Name', $party->getName());
            $deliveryParty->appendChild($partyName);
            $delivery->appendChild($deliveryParty);
        }
    }

    private function createUblAllowanceCharge(DOMDocument $dom, AllowanceCharge $ac, string $currency, bool $withTax = true): DOMElement {
        return $this->ubl()->allowanceCharge($dom, $ac, $currency, $withTax);
    }

    private function createUblInvoiceLine(DOMDocument $dom, InvoiceLine $line, string $currency, string $lineTag): DOMElement {
        $lineElem = $dom->createElementNS(self::CAC_NS, $lineTag);

        $this->addUblElement($dom, $lineElem, 'cbc:ID', $line->getId());

        if ($line->getNote() !== null) {
            $this->addUblElement($dom, $lineElem, 'cbc:Note', $line->getNote());
        }

        $qtyTag = str_contains($lineTag, 'CreditNote') ? 'cbc:CreditedQuantity' : 'cbc:InvoicedQuantity';
        $qty = $this->addUblElement($dom, $lineElem, $qtyTag, $this->formatAmount($line->getQuantity()));
        $qty->setAttribute('unitCode', UnitCode::toRec20($line->getUnitCodeValue()));

        $lineExtAmount = $this->addUblElement(
            $dom,
            $lineElem,
            'cbc:LineExtensionAmount',
            $this->formatAmount($line->getNetAmount())
        );
        $lineExtAmount->setAttribute('currencyID', $currency);

        if ($line->getAccountingCost() !== null) {
            $this->addUblElement($dom, $lineElem, 'cbc:AccountingCost', $line->getAccountingCost());
        }

        // InvoicePeriod (BG-26)
        if ($line->getPeriod() !== null && !$line->getPeriod()->isEmpty()) {
            $lineElem->appendChild($this->createUblPeriod($dom, $line->getPeriod()));
        }

        // DocumentReference: Objektkennung der Position (BT-128)
        if ($line->getObjectIdentifier() !== null) {
            $lineElem->appendChild($this->createUblObjectReference(
                $dom,
                'cac:DocumentReference',
                $line->getObjectIdentifier(),
                $line->getObjectIdentifierScheme()
            ));
        }

        // OrderLineReference
        // ItemAllowanceCharge
        // Positionsrabatte/-zuschläge ohne cac:TaxCategory (UBL-CR-558) — wie im CII-Zweig.
        foreach ($line->getAllowanceCharges() as $ac) {
            $acElem = $this->createUblAllowanceCharge($dom, $ac, $currency, withTax: false);
            $lineElem->appendChild($acElem);
        }

        // Item
        $item = $dom->createElementNS(self::CAC_NS, 'cac:Item');
        if ($line->getItemDescription() !== null) {
            $this->addUblElement($dom, $item, 'cbc:Description', $line->getItemDescription());
        }
        $this->addUblElement($dom, $item, 'cbc:Name', $line->getItemName());

        if ($line->getBuyersItemId() !== null) {
            $buyersItem = $dom->createElementNS(self::CAC_NS, 'cac:BuyersItemIdentification');
            $this->addUblElement($dom, $buyersItem, 'cbc:ID', $line->getBuyersItemId());
            $item->appendChild($buyersItem);
        }

        if ($line->getSellersItemId() !== null) {
            $sellersItem = $dom->createElementNS(self::CAC_NS, 'cac:SellersItemIdentification');
            $this->addUblElement($dom, $sellersItem, 'cbc:ID', $line->getSellersItemId());
            $item->appendChild($sellersItem);
        }

        if ($line->getStandardItemId() !== null) {
            $standardItem = $dom->createElementNS(self::CAC_NS, 'cac:StandardItemIdentification');
            $stdId = $this->addUblElement($dom, $standardItem, 'cbc:ID', $line->getStandardItemId());
            if ($line->getStandardItemScheme() !== null) {
                $stdId->setAttribute('schemeID', $line->getStandardItemScheme());
            }
            $item->appendChild($standardItem);
        }

        // ClassifiedTaxCategory
        $taxCategory = $dom->createElementNS(self::CAC_NS, 'cac:ClassifiedTaxCategory');
        $this->addUblElement($dom, $taxCategory, 'cbc:ID', $line->getTaxCategoryCode());
        if (TaxCategory::codeHasRate($line->getTaxCategoryCode())) {
            $this->addUblElement($dom, $taxCategory, 'cbc:Percent', $this->formatAmount($line->getTaxPercent()));
        }
        $taxScheme = $dom->createElementNS(self::CAC_NS, 'cac:TaxScheme');
        $this->addUblElement($dom, $taxScheme, 'cbc:ID', 'VAT');
        $taxCategory->appendChild($taxScheme);
        $item->appendChild($taxCategory);

        $lineElem->appendChild($item);

        // Price
        $price = $dom->createElementNS(self::CAC_NS, 'cac:Price');
        $priceAmount = $this->addUblElement($dom, $price, 'cbc:PriceAmount', $this->formatAmount($line->getUnitPrice()));
        $priceAmount->setAttribute('currencyID', $currency);
        if ($line->getBaseQuantity() !== null && $line->getBaseQuantity() !== 1.0) {
            $baseQty = $this->addUblElement($dom, $price, 'cbc:BaseQuantity', $this->formatAmount($line->getBaseQuantity()));
            $baseQty->setAttribute('unitCode', UnitCode::toRec20($line->getUnitCodeValue()));
        }
        $lineElem->appendChild($price);

        return $lineElem;
    }

    private function createCiiLineItem(DOMDocument $dom, InvoiceLine $line, string $currency, ERechnungProfile $profile): DOMElement {
        $lineItem = $dom->createElementNS(self::RAM_NS, 'ram:IncludedSupplyChainTradeLineItem');

        // AssociatedDocumentLineDocument
        $assocDoc = $dom->createElementNS(self::RAM_NS, 'ram:AssociatedDocumentLineDocument');
        $this->addCiiElement($dom, $assocDoc, 'ram:LineID', $line->getId());
        if ($line->getNote() !== null) {
            $note = $dom->createElementNS(self::RAM_NS, 'ram:IncludedNote');
            $this->addCiiElement($dom, $note, 'ram:Content', $line->getNote());
            $assocDoc->appendChild($note);
        }
        $lineItem->appendChild($assocDoc);

        // SpecifiedTradeProduct
        // XSD-Sequenz TradeProductType: GlobalID vor SellerAssignedID/BuyerAssignedID.
        $product = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTradeProduct');
        if ($line->getStandardItemId() !== null) {
            $globalId = $this->addCiiElement($dom, $product, 'ram:GlobalID', $line->getStandardItemId());
            if ($line->getStandardItemScheme() !== null) {
                $globalId->setAttribute('schemeID', $line->getStandardItemScheme());
            }
        }
        if ($line->getSellersItemId() !== null && $profile->supportsFullModel()) {
            $this->addCiiElement($dom, $product, 'ram:SellerAssignedID', $line->getSellersItemId());
        }
        if ($line->getBuyersItemId() !== null && $profile->supportsFullModel()) {
            $this->addCiiElement($dom, $product, 'ram:BuyerAssignedID', $line->getBuyersItemId());
        }
        $this->addCiiElement($dom, $product, 'ram:Name', $line->getItemName());
        if ($line->getItemDescription() !== null && $profile->supportsFullModel()) {
            $this->addCiiElement($dom, $product, 'ram:Description', $line->getItemDescription());
        }
        $lineItem->appendChild($product);

        // SpecifiedLineTradeAgreement
        $agreement = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedLineTradeAgreement');
        $netPrice = $dom->createElementNS(self::RAM_NS, 'ram:NetPriceProductTradePrice');
        $chargeAmount = $this->addCiiElement($dom, $netPrice, 'ram:ChargeAmount', $this->formatAmount($line->getUnitPrice()));
        if ($line->getBaseQuantity() !== null && $line->getBaseQuantity() !== 1.0) {
            $basisQty = $dom->createElementNS(self::RAM_NS, 'ram:BasisQuantity');
            $basisQty->setAttribute('unitCode', UnitCode::toRec20($line->getUnitCodeValue()));
            $basisQty->textContent = $this->formatAmount($line->getBaseQuantity());
            $netPrice->appendChild($basisQty);
        }
        $agreement->appendChild($netPrice);
        $lineItem->appendChild($agreement);

        // SpecifiedLineTradeDelivery
        $delivery = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedLineTradeDelivery');
        $billedQty = $dom->createElementNS(self::RAM_NS, 'ram:BilledQuantity');
        $billedQty->setAttribute('unitCode', UnitCode::toRec20($line->getUnitCodeValue()));
        $billedQty->textContent = $this->formatAmount($line->getQuantity());
        $delivery->appendChild($billedQty);
        $lineItem->appendChild($delivery);

        // SpecifiedLineTradeSettlement
        $settlement = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedLineTradeSettlement');

        // ApplicableTradeTax
        $tax = $dom->createElementNS(self::RAM_NS, 'ram:ApplicableTradeTax');
        $this->addCiiElement($dom, $tax, 'ram:TypeCode', 'VAT');
        $this->addCiiElement($dom, $tax, 'ram:CategoryCode', $line->getTaxCategoryCode());
        if (TaxCategory::codeHasRate($line->getTaxCategoryCode())) {
            $this->addCiiElement($dom, $tax, 'ram:RateApplicablePercent', $this->formatAmount($line->getTaxPercent()));
        }
        $settlement->appendChild($tax);

        // Positionszeitraum (BG-26)
        if ($line->getPeriod() !== null && !$line->getPeriod()->isEmpty() && $profile->supportsLinePeriod()) {
            $settlement->appendChild($this->createCiiPeriod($dom, $line->getPeriod()));
        }

        // Positionsrabatte/-zuschläge (BG-27/BG-28) — ohne CategoryTradeTax
        // (EN-16931-Mapping kennt die Steuerkategorie nur auf Dokumentebene).
        foreach ($line->getAllowanceCharges() as $ac) {
            $settlement->appendChild($this->createCiiAllowanceCharge($dom, $ac, withTax: false));
        }

        // SpecifiedTradeSettlementLineMonetarySummation
        $summation = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTradeSettlementLineMonetarySummation');
        $this->addCiiElement($dom, $summation, 'ram:LineTotalAmount', $this->formatAmount($line->getNetAmount()));
        $settlement->appendChild($summation);

        // Objektkennung der Position (BT-128) — in CII unter der Positionsabrechnung.
        if ($line->getObjectIdentifier() !== null && $profile->supportsReferencedDocuments()) {
            $settlement->appendChild($this->createCiiObjectReference($dom, $line->getObjectIdentifier(), $line->getObjectIdentifierScheme()));
        }

        // Kontierung der Position (BT-133)
        if ($line->getAccountingCost() !== null && $profile->supportsFullModel()) {
            $account = $dom->createElementNS(self::RAM_NS, 'ram:ReceivableSpecifiedTradeAccountingAccount');
            $this->addCiiElement($dom, $account, 'ram:ID', $line->getAccountingCost());
            $settlement->appendChild($account);
        }

        $lineItem->appendChild($settlement);

        return $lineItem;
    }

    /**
     * CII-Rabatt/-Zuschlag (`ram:SpecifiedTradeAllowanceCharge`) in
     * XSD-Sequenz: ChargeIndicator, CalculationPercent?, BasisAmount?,
     * ActualAmount, ReasonCode?, Reason?, CategoryTradeTax?.
     */
    private function createCiiAllowanceCharge(DOMDocument $dom, AllowanceCharge $ac, bool $withTax): DOMElement {
        $acElem = $dom->createElementNS(self::RAM_NS, 'ram:SpecifiedTradeAllowanceCharge');

        $indicator = $dom->createElementNS(self::RAM_NS, 'ram:ChargeIndicator');
        $this->addCiiElement($dom, $indicator, 'udt:Indicator', $ac->isCharge() ? 'true' : 'false');
        $acElem->appendChild($indicator);

        if ($ac->getPercentage() !== null) {
            $this->addCiiElement($dom, $acElem, 'ram:CalculationPercent', $this->formatAmount($ac->getPercentage()));
        }
        if ($ac->getBaseAmount() !== null) {
            $this->addCiiElement($dom, $acElem, 'ram:BasisAmount', $this->formatAmount($ac->getBaseAmount()));
        }
        $this->addCiiElement($dom, $acElem, 'ram:ActualAmount', $this->formatAmount($ac->getAmount()));
        $reasonCode = $ac->getReasonCode()?->code();
        if ($reasonCode !== null) {
            $this->addCiiElement($dom, $acElem, 'ram:ReasonCode', $reasonCode);
        }
        if ($ac->getReason() !== null) {
            $this->addCiiElement($dom, $acElem, 'ram:Reason', $ac->getReason());
        }

        if ($withTax && $ac->getTaxCategoryCode() !== null) {
            $categoryTax = $dom->createElementNS(self::RAM_NS, 'ram:CategoryTradeTax');
            $this->addCiiElement($dom, $categoryTax, 'ram:TypeCode', 'VAT');
            $this->addCiiElement($dom, $categoryTax, 'ram:CategoryCode', $ac->getTaxCategoryCode());
            if ($ac->getTaxPercent() !== null && TaxCategory::codeHasRate($ac->getTaxCategoryCode())) {
                $this->addCiiElement($dom, $categoryTax, 'ram:RateApplicablePercent', $this->formatAmount($ac->getTaxPercent()));
            }
            $acElem->appendChild($categoryTax);
        }

        return $acElem;
    }

    private function createUblPeriod(DOMDocument $dom, Period $period): DOMElement {
        $element = $dom->createElementNS(self::CAC_NS, 'cac:InvoicePeriod');
        if ($period->getStart() !== null) {
            $this->addUblElement($dom, $element, 'cbc:StartDate', $period->getStart()->format('Y-m-d'));
        }
        if ($period->getEnd() !== null) {
            $this->addUblElement($dom, $element, 'cbc:EndDate', $period->getEnd()->format('Y-m-d'));
        }

        return $element;
    }

    private function createUblObjectReference(DOMDocument $dom, string $tag, string $identifier, ?string $scheme): DOMElement {
        $element = $dom->createElementNS(self::CAC_NS, $tag);
        $id = $this->addUblElement($dom, $element, 'cbc:ID', $identifier);
        if ($scheme !== null && $scheme !== '') {
            $id->setAttribute('schemeID', $scheme);
        }
        $this->addUblElement($dom, $element, 'cbc:DocumentTypeCode', SupportingDocumentXml::DOCUMENT_TYPE_INVOICED_OBJECT);

        return $element;
    }

    private function createCiiPeriod(DOMDocument $dom, Period $period): DOMElement {
        $element = $dom->createElementNS(self::RAM_NS, 'ram:BillingSpecifiedPeriod');
        if ($period->getStart() !== null) {
            $this->addCiiDate($dom, $element, 'ram:StartDateTime', $period->getStart());
        }
        if ($period->getEnd() !== null) {
            $this->addCiiDate($dom, $element, 'ram:EndDateTime', $period->getEnd());
        }

        return $element;
    }

    private function createCiiObjectReference(DOMDocument $dom, string $identifier, ?string $scheme): DOMElement {
        $element = $dom->createElementNS(self::RAM_NS, 'ram:AdditionalReferencedDocument');
        $this->addCiiElement($dom, $element, 'ram:IssuerAssignedID', $identifier);
        $this->addCiiElement($dom, $element, 'ram:TypeCode', SupportingDocumentXml::DOCUMENT_TYPE_INVOICED_OBJECT);
        if ($scheme !== null && $scheme !== '') {
            $this->addCiiElement($dom, $element, 'ram:ReferenceTypeCode', $scheme);
        }

        return $element;
    }

    private function addCiiDate(DOMDocument $dom, DOMElement $parent, string $name, DateTimeImmutable $date): void {
        $element = $dom->createElementNS(self::RAM_NS, $name);
        $dateTimeString = $dom->createElementNS(self::UDT_NS, 'udt:DateTimeString');
        $dateTimeString->setAttribute('format', '102');
        $dateTimeString->textContent = $date->format('Ymd');
        $element->appendChild($dateTimeString);
        $parent->appendChild($element);
    }

    /**
     * Formatiert Werte für UBL/CII: Money liefert seinen kanonischen Betrag
     * (kein float-Zwischenschritt); Mengen und Prozentsätze stehen mit ihren
     * eigenen Stellen, mindestens zwei.
     */
    private function formatAmount(Money|float|int|null $amount): string {
        if ($amount instanceof Money) {
            return $amount->getAmount();
        }

        return DecimalText::format($amount ?? 0);
    }
}
