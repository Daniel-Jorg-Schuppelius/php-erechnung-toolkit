<?php
/*
 * Created on   : Thu Sep 17 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XRechnungDocuments.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Contracts;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use ERechnungToolkit\Builders\ERechnungDocumentBuilder;
use ERechnungToolkit\Entities\{AllowanceCharge, Document, InvoiceLine, Party, Period, PostalAddress, SupportingDocument};
use ERechnungToolkit\Enums\{AttachmentMimeCode, ERechnungProfile, InvoiceType, PaymentMeansCode, TaxCategory, UnitCode};

/**
 * Testdokumente für die Konformitätsprüfungen beider Syntaxen: eine XRechnung,
 * die jede optionale Partei- und Positionsangabe trägt, deren Elementfolge im
 * CII-Schema festgelegt ist.
 */
trait XRechnungDocuments {
    private string $leitwegId = '04011000-12345-03';

    private function fullXRechnung(bool $creditNote = false, ?ERechnungProfile $profile = null, ?InvoiceType $type = null): Document {
        $euro = CurrencyCode::Euro;
        $consulting = new InvoiceLine(
            id: '1',
            quantity: 3.0,
            unitCode: UnitCode::HOUR,
            netAmount: Money::of('270.00', $euro),
            itemName: 'Beratung',
            unitPrice: Money::of('100.00', $euro),
            taxCategory: TaxCategory::STANDARD,
            taxPercent: 19.0,
            itemDescription: 'Beratung zur Einführung der E-Rechnung',
            sellersItemId: 'B-100',
            buyersItemId: 'K-9',
            standardItemId: '4006381333931',
            standardItemScheme: '0160',
            note: 'Termin vor Ort',
        );
        $consulting->addAllowanceCharge(AllowanceCharge::discount(
            Money::of('30.00', $euro),
            'Rabatt',
            taxCategory: TaxCategory::STANDARD,
            taxPercent: 19.0,
        ));

        $builder = ERechnungDocumentBuilder::xrechnung($creditNote ? 'GS-2026-0007' : 'XR-2026-0816', $this->leitwegId)
            ->withIssueDate(new DateTimeImmutable('2026-09-17'))
            ->withDueDate(new DateTimeImmutable('2026-10-17'))
            ->withDeliveryDate(new DateTimeImmutable('2026-09-10'))
            ->withTaxPointDate(new DateTimeImmutable('2026-09-10'))
            ->withOrderReference('PO-4711')
            ->withContractReference('V-2026-01')
            ->withProjectReference('PRJ-2026-03')
            ->withSeller('Verkäufer GmbH', 'DE123456789', '201/123/45678')
            ->withSellerAddress('Verkäuferstraße 1', '10115', 'Berlin')
            ->withSellerEndpoint('rechnung@verkaeufer.de', 'EM')
            ->withSellerContact('Max Müller', '+49 30 123456', 'kontakt@verkaeufer.de')
            ->withSellerBankAccount('DE89370400440532013000', 'COBADEFFXXX')
            ->withBuyer('Öffentliche Verwaltung', 'DE987654321')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withBuyerLeitwegId($this->leitwegId)
            ->withPaymentMeans(PaymentMeansCode::SEPA_CREDIT_TRANSFER)
            ->withPaymentTermsNet30()
            ->withRemittanceInformation('XR-2026-0816')
            ->addNote('Vielen Dank für Ihren Auftrag.')
            ->addInvoiceLine($consulting)
            ->addLine('Kabel NYM-J 3x1,5', 2, 50.00, 19.0, UnitCode::PIECE, null, null, 'NYM-315')
            ->addDiscount(10.00, 'Treuerabatt');

        if ($creditNote) {
            $builder->withInvoiceType(InvoiceType::CREDIT_NOTE)
                ->withPrecedingInvoiceReference('XR-2026-0815');
        }
        if ($type !== null) {
            $builder->withInvoiceType($type);
        }
        if ($profile !== null) {
            $builder->withProfile($profile);
        }

        return $builder->build();
    }

    /**
     * XRechnung mit Leistungsnachweis: Rechnungszeitraum (BG-14), Objektkennung
     * (BT-18), zwei eingebettete Unterlagen und ein Link (BG-24), Positionen mit
     * Zeitraum (BG-26) und Ticketnummer (BT-128) sowie ein Rabatt, damit die
     * CII-Folge Steuer -> Zeitraum -> Rabatt geprüft wird.
     */
    private function supportingDocumentXRechnung(bool $creditNote = false): Document {
        $euro = CurrencyCode::Euro;
        $remote = new InvoiceLine(
            id: '1',
            quantity: 2.5,
            unitCode: UnitCode::HOUR,
            netAmount: Money::of('250.00', $euro),
            itemName: 'Fernwartung',
            unitPrice: Money::of('100.00', $euro),
            taxCategory: TaxCategory::STANDARD,
            taxPercent: 19.0,
            itemDescription: 'Fernwartung Server, drei Einsätze',
            note: '3 Einsätze, 02.09.–09.09.2026',
            period: Period::between(new DateTimeImmutable('2026-09-02'), new DateTimeImmutable('2026-09-09')),
            objectIdentifier: 'TICKET-4711',
        );
        $travel = new InvoiceLine(
            id: '2',
            quantity: 1.0,
            unitCode: UnitCode::LUMP_SUM,
            netAmount: Money::of('50.00', $euro),
            itemName: 'Anfahrt',
            unitPrice: Money::of('50.00', $euro),
            taxCategory: TaxCategory::STANDARD,
            taxPercent: 19.0,
            period: Period::day(new DateTimeImmutable('2026-09-02')),
        );

        $builder = ERechnungDocumentBuilder::xrechnung($creditNote ? 'GS-2026-0008' : 'XR-2026-0818', $this->leitwegId)
            ->withIssueDate(new DateTimeImmutable('2026-10-01'))
            ->withDueDate(new DateTimeImmutable('2026-10-31'))
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withSellerAddress('Verkäuferstraße 1', '10115', 'Berlin')
            ->withSellerEndpoint('rechnung@verkaeufer.de', 'EM')
            ->withSellerContact('Max Müller', '+49 30 123456', 'kontakt@verkaeufer.de')
            ->withSellerBankAccount('DE89370400440532013000', 'COBADEFFXXX')
            ->withBuyer('Öffentliche Verwaltung', 'DE987654321')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withBuyerLeitwegId($this->leitwegId)
            ->withPaymentMeans(PaymentMeansCode::SEPA_CREDIT_TRANSFER)
            ->withPaymentTermsNet30()
            ->withInvoicingPeriod(new DateTimeImmutable('2026-09-01'), new DateTimeImmutable('2026-09-30'))
            ->withInvoicedObject('SLA-2026-01', 'AAJ')
            ->addNote('Leistungsnachweis siehe Anlage LN-1.')
            ->addSupportingDocument(SupportingDocument::embedded('LN-1', $this->samplePdf(), AttachmentMimeCode::PDF, 'nachweis-1.pdf', 'Leistungsnachweis September 2026'))
            ->addSupportingDocument(SupportingDocument::embedded('LN-2', $this->sampleCsv(), AttachmentMimeCode::CSV, 'nachweis-2.csv', 'Stundenaufstellung'))
            ->addSupportingDocument(SupportingDocument::external('LN-3', 'https://rechnung.example.org/anlage/123', 'Große Anlage'))
            ->addInvoiceLine($remote)
            ->addInvoiceLine($travel)
            ->addDiscount(10.00, 'Treuerabatt');

        if ($creditNote) {
            $builder->withInvoiceType(InvoiceType::CREDIT_NOTE)
                ->withPrecedingInvoiceReference('XR-2026-0815');
        }

        return $builder->build();
    }

    private function samplePdf(): string {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }

    private function sampleCsv(): string {
        return "datum;person;minuten\n2026-09-02;MM;90\n2026-09-09;MM;60\n";
    }

    /**
     * Kleinunternehmer (§ 19 UStG) ohne USt-IdNr.: Kategorie E mit
     * Befreiungsgrund, Steuernummer als BT-32 **und** als Verkäuferkennung
     * BT-29. Ohne BT-29 weist KoSIT die Rechnung nach BR-CO-26 ab.
     */
    private function smallBusinessXRechnung(): Document {
        return ERechnungDocumentBuilder::xrechnung('XR-2026-0817', $this->leitwegId)
            ->withIssueDate(new DateTimeImmutable('2026-09-17'))
            ->withDueDate(new DateTimeImmutable('2026-10-01'))
            ->withSeller('Kleinbetrieb Anna Schmidt', '', '201/987/65432')
            ->withSellerIdentifier('201/987/65432')
            ->withSellerAddress('Werkstattweg 3', '50667', 'Köln')
            ->withSellerEndpoint('anna@kleinbetrieb.de', 'EM')
            ->withSellerContact('Anna Schmidt', '+49 221 55555', 'anna@kleinbetrieb.de')
            ->withSellerBankAccount('DE89370400440532013000')
            ->withBuyer('Öffentliche Verwaltung')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withBuyerLeitwegId($this->leitwegId)
            ->withPaymentMeans(PaymentMeansCode::SEPA_CREDIT_TRANSFER)
            ->withPaymentTermsNet30()
            ->withTaxExemptionReason('Kein Ausweis von Umsatzsteuer, da Kleinunternehmer gemäß § 19 UStG')
            ->addLine('Reparatur', 1, 180.00, 0.0, UnitCode::LUMP_SUM, TaxCategory::EXEMPT)
            ->build();
    }

    /**
     * Innergemeinschaftliche Lieferung (K) mit Lieferland (BT-80, BR-IC-12),
     * Lieferdatum (BR-IC-11), USt-IdNrn. beider Seiten (BR-IC-02) und eigenem
     * Befreiungsgrund samt Code. Ohne Lieferanschrift scheitert KoSIT an BR-IC-12.
     * `$fullDeliveryParty` setzt die Lieferpartei mit Ortskennung (BT-71, GLN) und
     * Region statt der einfachen Anschrift.
     */
    private function intraCommunityXRechnung(bool $withDeliveryAddress = true, bool $fullDeliveryParty = false): Document {
        $builder = $this->publicBuyerBuilder('XR-2026-0901')
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withBuyer('Koper B.V.', 'NL123456789B01')
            ->withBuyerAddress('Kerkstraat 1', '1012 AB', 'Amsterdam', 'NL')
            ->withTaxExemptionReasonFor(TaxCategory::INTRA_COMMUNITY, 'Steuerfreie innergemeinschaftliche Lieferung', 'VATEX-EU-IC')
            ->addLine('Werkbank', 2, 1250.00, 0.0, UnitCode::PIECE, TaxCategory::INTRA_COMMUNITY);

        if ($fullDeliveryParty) {
            $builder->withDeliveryParty(new Party(
                name: 'Lager Rotterdam',
                postalAddress: new PostalAddress(
                    streetName: 'Havenweg 5',
                    postalCode: '3011 AA',
                    city: 'Rotterdam',
                    countrySubdivision: 'Zuid-Holland',
                    country: 'NL'
                ),
                legalEntityId: '4012345000009',
                legalEntityScheme: '0088'
            ));
        } elseif ($withDeliveryAddress) {
            $builder->withDeliveryAddress('Havenweg 5', '3011 AA', 'Rotterdam', 'NL', name: 'Lager Rotterdam');
        }

        $document = $builder->build();
        $document->addAllowanceCharge(AllowanceCharge::discount(
            Money::of('50.00', CurrencyCode::Euro),
            'Rabatt',
            taxCategory: TaxCategory::INTRA_COMMUNITY,
            taxPercent: 0.0,
        ));

        return $document;
    }

    /**
     * Nicht steuerbare Leistung (O) an einen Käufer im Drittland: keine
     * USt-IdNrn. (BR-O-02), Verkäufer über Steuernummer und Registernummer
     * (BT-30, BR-CO-26), kein Satz an Positionen, Rabatt und Zuschlag
     * (BR-O-05 bis BR-O-07), Befreiungsgrund (BR-O-10).
     */
    private function notSubjectXRechnung(): Document {
        $euro = CurrencyCode::Euro;
        $consulting = new InvoiceLine(
            id: '1',
            quantity: 8.0,
            unitCode: UnitCode::HOUR,
            netAmount: Money::of('900.00', $euro),
            itemName: 'Beratung',
            unitPrice: Money::of('120.00', $euro),
            taxCategory: TaxCategory::OUT_OF_SCOPE,
            taxPercent: 0.0,
        );
        $consulting->addAllowanceCharge(AllowanceCharge::discount(
            Money::of('60.00', $euro),
            'Rabatt',
            taxCategory: TaxCategory::OUT_OF_SCOPE,
            taxPercent: 0.0,
        ));

        $document = $this->publicBuyerBuilder('XR-2026-0902')
            ->withSeller('Verkäufer GmbH', '', '201/123/45678')
            ->withSellerLegalRegistration('HRB 12345')
            ->withBuyer('Client Inc.')
            ->withBuyerAddress('1 Main Street', '10001', 'New York', 'US')
            ->withTaxExemptionReasonFor(TaxCategory::OUT_OF_SCOPE, 'Nicht im Inland steuerbare Leistung', 'VATEX-EU-O')
            ->addInvoiceLine($consulting)
            ->build();
        $document->addAllowanceCharge(AllowanceCharge::discount(Money::of('20.00', $euro), 'Treuerabatt', taxCategory: TaxCategory::OUT_OF_SCOPE, taxPercent: 0.0));
        $document->addAllowanceCharge(AllowanceCharge::surcharge(Money::of('15.00', $euro), 'Reisekosten', taxCategory: TaxCategory::OUT_OF_SCOPE, taxPercent: null));

        return $document;
    }

    /**
     * Steuerschuldumkehr nach § 13b UStG an einen Käufer ohne USt-IdNr.: die
     * Registernummer BT-47 erfüllt BR-AE-02. Der Grund kommt über den
     * bisherigen Weg „ein Grund für alles“.
     */
    private function reverseChargeXRechnung(): Document {
        return $this->publicBuyerBuilder('XR-2026-0903')
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withBuyer('Baubetrieb Muster GmbH')
            ->withBuyerLegalRegistration('HRB 98765')
            ->withBuyerAddress('Bauhofweg 2', '80333', 'München')
            ->withTaxExemptionReason('Steuerschuldnerschaft des Leistungsempfängers (§ 13b UStG)', 'VATEX-EU-AE')
            ->addLine('Elektroinstallation Rohbau', 1, 4800.00, 0.0, UnitCode::LUMP_SUM, TaxCategory::REVERSE_CHARGE)
            ->build();
    }

    /**
     * Regelsatz, Nullsatz und Befreiung nebeneinander: der Grund für alle Kategorien
     * erreicht weder Z (BR-Z-10) noch S (BR-S-10); E trägt seinen eigenen.
     */
    private function mixedCategoriesXRechnung(): Document {
        return $this->publicBuyerBuilder('XR-2026-0904')
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withBuyer('Öffentliche Verwaltung')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withTaxExemptionReason('Steuerfrei')
            ->withTaxExemptionReasonFor(TaxCategory::EXEMPT, 'Steuerfreie Heilbehandlung nach § 4 Nr. 14 UStG', 'VATEX-EU-132-1C')
            ->addLine('Wartung', 1, 300.00, 19.0, UnitCode::LUMP_SUM)
            ->addLine('Photovoltaikmodul', 2, 200.00, 0.0, UnitCode::PIECE, TaxCategory::ZERO_RATED)
            ->addLine('Therapieeinheit', 1, 90.00, 0.0, UnitCode::PIECE, TaxCategory::EXEMPT)
            ->build();
    }

    /**
     * Einzelpreise mit mehr als zwei Nachkommastellen (BT-146), eine Preisbasismenge
     * (BT-149), eine Menge mit drei Stellen und Einheiten aus Rec 20 und 21: der
     * Betrag muss zu Menge x Preis passen (PEPPOL-EN16931-R120).
     */
    private function finePricesXRechnung(): Document {
        return $this->publicBuyerBuilder('XR-2026-0905')
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withBuyer('Öffentliche Verwaltung')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->addLine('Kraftstoff', 40, 1.659, 19.0, UnitCode::LITRE)
            ->addLine('Arbeitspreis', 1234.567, 0.0456, 19.0, UnitCode::KILOWATT_HOUR)
            ->addLine('Kleinteil', 3, 0.335, 19.0, UnitCode::PACKAGE)
            ->addLine('Leistungspreis', 0.125, 1000, 19.0, 'KWT')
            ->addLine('Etikett', 1000, 0.004)
            ->addLine('Schraube', 250, 4.565, baseQuantity: 100.0)
            ->build();
    }

    /**
     * SEPA-Lastschrift (BG-19) trotz Bankverbindung des Verkäufers: Mandat,
     * Gläubigerkennung und Käuferkonto statt eines Überweisungskontos (BR-DE-25).
     */
    private function directDebitXRechnung(): Document {
        return $this->publicBuyerBuilder('XR-2026-0906')
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withBuyer('Öffentliche Verwaltung')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withSepaDirectDebit('MANDAT-1', 'DE98ZZZ09999999999', 'DE02120300000000202051')
            ->addLine('Wartung', 1, 300.00)
            ->build();
    }

    /**
     * Schlussrechnung mit angerechneten Abschlägen (BT-113) und Rundungsbetrag (BT-114).
     */
    private function prepaidXRechnung(): Document {
        return $this->publicBuyerBuilder('XR-2026-0907')
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withBuyer('Öffentliche Verwaltung')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withPrepaidAmount(119.00)
            ->addLine('Wartung', 1, 300.10)
            ->build()
            ->setPayableRoundingAmount(Money::of('-0.12', CurrencyCode::Euro));
    }

    /**
     * Kleinunternehmer mit Prozentnachlass, Versand und Verpackung ohne Angabe
     * einer Steuerkategorie: alles muss in den Aufriss der Positionen (E) fallen.
     */
    private function exemptXRechnungWithAllowances(): Document {
        return $this->publicBuyerBuilder('XR-2026-0908')
            ->withSeller('Kleinbetrieb Muster', '', '201/987/65432')
            ->withSellerIdentifier('201/987/65432')
            ->withBuyer('Öffentliche Verwaltung')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withTaxExemptionReason('Kein Ausweis von Umsatzsteuer, da Kleinunternehmer gemäß § 19 UStG')
            ->addPercentageDiscount(10.0)
            ->addLine('Reparatur', 1, 180.00, unitCode: UnitCode::LUMP_SUM, taxCategory: TaxCategory::EXEMPT)
            ->addLine('Ersatzteil', 2, 10.00, taxCategory: TaxCategory::EXEMPT)
            ->addShipping(5.90)
            ->addPacking(2.10)
            ->build();
    }

    private function publicBuyerBuilder(string $id): ERechnungDocumentBuilder {
        return ERechnungDocumentBuilder::xrechnung($id, $this->leitwegId)
            ->withIssueDate(new DateTimeImmutable('2026-11-12'))
            ->withDueDate(new DateTimeImmutable('2026-12-12'))
            ->withDeliveryDate(new DateTimeImmutable('2026-11-10'))
            ->withSellerAddress('Verkäuferstraße 1', '10115', 'Berlin')
            ->withSellerEndpoint('rechnung@verkaeufer.de', 'EM')
            ->withSellerContact('Max Müller', '+49 30 123456', 'kontakt@verkaeufer.de')
            ->withSellerBankAccount('DE89370400440532013000', 'COBADEFFXXX')
            ->withBuyerLeitwegId($this->leitwegId)
            ->withPaymentMeans(PaymentMeansCode::SEPA_CREDIT_TRANSFER)
            ->withPaymentTermsNet30();
    }
}
