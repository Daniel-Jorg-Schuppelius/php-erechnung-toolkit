<?php
/*
 * Created on   : Wed Aug 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : BisValidatorTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Peppol;

use DateTimeImmutable;
use ERechnungToolkit\Builders\ERechnungDocumentBuilder;
use ERechnungToolkit\Entities\SupportingDocument;
use ERechnungToolkit\Enums\{AttachmentMimeCode, ERechnungProfile, InvoiceType, TaxCategory};
use ERechnungToolkit\Peppol\{BisValidator, ParticipantId, Sbdh};
use ERechnungToolkit\Validators\{ValidationMessage, ValidationResult};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\{BaseTestCase, XRechnungDocuments};

/**
 * Kernregeln von Peppol BIS Billing 3.0 (Teilmenge ohne Schematron).
 */
class BisValidatorTest extends BaseTestCase {
    use XRechnungDocuments;

    private BisValidator $validator;

    protected function setUp(): void {
        parent::setUp();

        $this->validator = new BisValidator;
    }

    private function invoiceXml(TaxCategory $category = TaxCategory::STANDARD): string {
        return ERechnungDocumentBuilder::create('INV-2026-001')
            ->withIssueDate(new DateTimeImmutable('2026-08-26'))
            ->withProfile(ERechnungProfile::XRECHNUNG)
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withSellerEndpoint('DE123456789', '9930')
            ->withBuyer('Kunde AG', 'DE987654321')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->withBuyerEndpoint('04011000-12345-67', '0204')
            ->withBuyerReference('04011000-12345-67')
            ->addLine('Beratungsleistung', 10, 150.00, taxCategory: $category)
            ->build()
            ->toUblXml();
    }

    /**
     * @return list<string>
     */
    private function codes(ValidationResult $result): array {
        return array_values(array_map(static fn (ValidationMessage $message): string => $message->getCode(), $result->getMessages()));
    }

    public function test_generated_invoice_passes_the_core_rules(): void {
        $result = $this->validator->validate($this->invoiceXml());

        $this->assertSame([], $this->codes($result), 'Unerwartete Regelverstöße');
        $this->assertTrue($result->isValid());
        $this->assertTrue($result->isAccepted());
        $this->assertSame(BisValidator::SCENARIO, $result->getScenarioName());
        $this->assertTrue($this->validator->isAvailable());
    }

    public function test_missing_buyer_reference_and_order_reference_is_reported(): void {
        $xml = ERechnungDocumentBuilder::create('INV-2026-002')
            ->withIssueDate(new DateTimeImmutable('2026-08-26'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withSellerEndpoint('DE123456789', '9930')
            ->withBuyer('Kunde AG', 'DE987654321')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->withBuyerEndpoint('04011000-12345-67', '0204')
            ->addLine('Beratungsleistung', 1, 100.00, 19.0)
            ->build()
            ->toUblXml();

        $result = $this->validator->validate($xml);

        $this->assertContains('PEPPOL-EN16931-R003', $this->codes($result));
        $this->assertFalse($result->isValid());
    }

    public function test_missing_electronic_addresses_are_reported(): void {
        $xml = ERechnungDocumentBuilder::create('INV-2026-003')
            ->withIssueDate(new DateTimeImmutable('2026-08-26'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withBuyer('Kunde AG', 'DE987654321')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->withBuyerReference('04011000-12345-67')
            ->addLine('Beratungsleistung', 1, 100.00, 19.0)
            ->build()
            ->toUblXml();

        $codes = $this->codes($this->validator->validate($xml));

        $this->assertContains('PEPPOL-EN16931-R020', $codes);
        $this->assertContains('PEPPOL-EN16931-R010', $codes);
    }

    public function test_missing_mandatory_header_fields_are_reported(): void {
        $xml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
                 xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"
                 xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">
          <cbc:ID>INV-2026-004</cbc:ID>
        </Invoice>
        XML;

        $codes = $this->codes($this->validator->validate($xml));

        foreach (['BR-01', 'BR-03', 'BR-04', 'BR-05', 'BR-06', 'BR-07', 'BR-08', 'BR-09', 'BR-10', 'BR-11', 'BR-12', 'BR-13', 'BR-14', 'BR-15', 'BR-16'] as $code) {
            $this->assertContains($code, $codes, "Regel $code wurde nicht gemeldet");
        }
        $this->assertContains('PEPPOL-EN16931-R001', $codes);
        $this->assertNotContains('BR-02', $codes);
    }

    public function test_wrong_customization_prefix_is_reported(): void {
        $xml = str_replace(
            '<cbc:CustomizationID>' . ERechnungProfile::XRECHNUNG->value . '</cbc:CustomizationID>',
            '<cbc:CustomizationID>urn:example:eigenes-profil</cbc:CustomizationID>',
            $this->invoiceXml()
        );

        $this->assertContains('PEPPOL-EN16931-R004', $this->codes($this->validator->validate($xml)));
    }

    public function test_endpoint_without_scheme_identifier_is_reported(): void {
        $xml = str_replace(' schemeID="9930"', '', $this->invoiceXml());

        $this->assertContains('BR-62', $this->codes($this->validator->validate($xml)));
    }

    public function test_inconsistent_totals_are_reported(): void {
        // Der Generator schreibt die Namespace-Deklaration an jedes Element,
        // daher wird gezielt der Betrag im TaxInclusiveAmount ersetzt.
        $xml = preg_replace(
            '#(<cbc:TaxInclusiveAmount[^>]*>)1785\.00(</cbc:TaxInclusiveAmount>)#',
            '${1}1700.00${2}',
            $this->invoiceXml()
        );
        $this->assertIsString($xml);

        $this->assertContains('BR-CO-15', $this->codes($this->validator->validate($xml)));
    }

    public function test_non_ubl_input_is_rejected_with_a_single_message(): void {
        $result = $this->validator->validate('<html><body>keine Rechnung</body></html>');

        $this->assertFalse($result->isValid());
        $this->assertSame(['TK-PEPPOL-ROOT'], $this->codes($result));

        $broken = $this->validator->validate('<Invoice');
        $this->assertSame(['TK-PEPPOL-XML'], $this->codes($broken));
    }

    public function test_envelope_validation_checks_country_and_document_type(): void {
        $invoice = $this->invoiceXml();
        $sbdh = Sbdh::forUbl(
            $invoice,
            ParticipantId::germanVatId('DE123456789'),
            ParticipantId::leitwegId('04011000-12345-67'),
            'DE'
        );

        $this->assertTrue($this->validator->validateEnvelope($sbdh->envelope($invoice))->isValid());

        $withoutCountry = Sbdh::forUbl(
            $invoice,
            ParticipantId::germanVatId('DE123456789'),
            ParticipantId::leitwegId('04011000-12345-67')
        );

        $codes = $this->codes($this->validator->validateEnvelope($withoutCountry->envelope($invoice)));
        $this->assertContains('TK-PEPPOL-SBDH-C1', $codes);
    }

    public function test_envelope_with_mismatching_document_type_is_reported(): void {
        $invoice = $this->invoiceXml();
        $envelope = str_replace(
            ERechnungProfile::XRECHNUNG->value . '::2.1',
            'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0::2.1',
            Sbdh::forUbl(
                $invoice,
                ParticipantId::germanVatId('DE123456789'),
                ParticipantId::leitwegId('04011000-12345-67'),
                'DE'
            )->envelope($invoice)
        );

        $this->assertContains('TK-PEPPOL-SBDH-DOCID', $this->codes($this->validator->validateEnvelope($envelope)));
    }

    public function test_attachment_with_disallowed_mime_code_is_reported(): void {
        $invoice = str_replace('mimeCode="text/csv"', 'mimeCode="application/msword"', $this->invoiceWithAttachments('nachweis-1.pdf', 'nachweis-2.csv'));

        $this->assertContains('PEPPOL-EN16931-CL001', $this->codes($this->validator->validate($invoice)));
    }

    public function test_attachment_filenames_are_unique_between_german_parties(): void {
        $codes = $this->codes($this->validator->validate($this->invoiceWithAttachments('Nachweis.pdf', 'nachweis.PDF')));

        $this->assertContains('DE-R-022', $codes);
        $this->assertNotContains('PEPPOL-EN16931-CL001', $codes);
    }

    public function test_attachment_filename_rule_only_applies_within_germany(): void {
        $invoice = $this->invoiceWithAttachments('Nachweis.pdf', 'nachweis.PDF', buyerCountry: 'AT');

        $this->assertNotContains('DE-R-022', $this->codes($this->validator->validate($invoice)));
    }

    private function invoiceWithAttachments(string $first, string $second, string $buyerCountry = 'DE'): string {
        return ERechnungDocumentBuilder::create('INV-2026-002')
            ->withIssueDate(new DateTimeImmutable('2026-10-01'))
            ->withProfile(ERechnungProfile::XRECHNUNG)
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withSellerEndpoint('DE123456789', '9930')
            ->withBuyer('Kunde AG', 'DE987654321')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München', $buyerCountry)
            ->withBuyerEndpoint('04011000-12345-67', '0204')
            ->withBuyerReference('04011000-12345-67')
            ->addSupportingDocument(SupportingDocument::embedded('LN-1', "%PDF-1.4\n", AttachmentMimeCode::PDF, $first))
            ->addSupportingDocument(SupportingDocument::embedded('LN-2', "a;b\n", AttachmentMimeCode::CSV, $second))
            ->addLine('Beratungsleistung', 10, 150.00, 19.0)
            ->build()
            ->toUblXml();
    }

    /** Alles, was der KoSIT-Prüfer annimmt, müssen auch die eigenen Rechenregeln annehmen. */
    public function test_valid_documents_of_every_kind_pass_the_sum_rules(): void {
        foreach ([
            'Rechnung' => $this->fullXRechnung(),
            'Gutschrift' => $this->fullXRechnung(creditNote: true),
            'Extension' => $this->fullXRechnung(profile: ERechnungProfile::XRECHNUNG_EXTENSION),
            'Schlussrechnung Bau' => $this->fullXRechnung(type: InvoiceType::FINAL_CONSTRUCTION_INVOICE),
            'Kleinunternehmer' => $this->smallBusinessXRechnung(),
            'Kleinunternehmer mit Nachlass' => $this->exemptXRechnungWithAllowances(),
            'innergemeinschaftlich' => $this->intraCommunityXRechnung(),
            'nicht steuerbar' => $this->notSubjectXRechnung(),
            'Reverse Charge' => $this->reverseChargeXRechnung(),
            'gemischte Kategorien' => $this->mixedCategoriesXRechnung(),
            'feine Preise' => $this->finePricesXRechnung(),
            'Vorauszahlung' => $this->prepaidXRechnung(),
        ] as $kind => $document) {
            $codes = array_filter($this->codes($this->validator->validate($document->toUblXml())), static fn (string $code): bool => !str_starts_with($code, 'PEPPOL-'));
            $this->assertSame([], $codes, $kind);
        }
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function brokenAmounts(): array {
        return [
            'Zahlbetrag passt nicht' => ['PayableAmount', '5.00', ['BR-CO-16']],
            'Zahlbetrag um einen Cent daneben' => ['PayableAmount', '1785.01', ['BR-CO-16']],
            'Nettosumme passt nicht' => ['TaxExclusiveAmount', '900.00', ['BR-CO-13', 'BR-CO-15']],
            'Positionssumme passt nicht' => ['LineExtensionAmount', '1400.00', ['BR-CO-10', 'BR-CO-13']],
            'Komma statt Punkt' => ['LineExtensionAmount', '1500,00', ['TK-PEPPOL-AMOUNT']],
            'Zahl mit Tausenderpunkt' => ['PayableAmount', '1.785,00', ['TK-PEPPOL-AMOUNT']],
            'Nettobetrag der Kategorie passt nicht' => ['TaxableAmount', '1501.00', ['BR-S-08']],
            'Nettobetrag der Kategorie in der Toleranz' => ['TaxableAmount', '1500.99', []],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('brokenAmounts')]
    public function test_every_sum_is_checked(string $element, string $amount, array $expected): void {
        $xml = $this->withAmount($this->invoiceXml(), $element, $amount);

        $this->assertSame($expected, $this->codes($this->validator->validate($xml)));
    }

    public function test_the_tax_breakdown_is_checked(): void {
        // Der erste Betrag ist die Steuersumme, der zweite steht in der Aufschlüsselung.
        $broken = (string) preg_replace('~(<cac:TaxSubtotal.*?<cbc:TaxAmount[^>]*>)285\.00~s', '${1}1.00', $this->invoiceXml());
        $this->assertSame(['BR-CO-14', 'BR-CO-17'], $this->codes($this->validator->validate($broken)));

        // Weniger als eine Währungseinheit Abweichung lässt EN 16931 je Satz zu.
        $rounded = str_replace(['>285.00<', '>1785.00<'], ['>285.99<', '>1785.99<'], $this->invoiceXml());
        $this->assertSame([], $this->codes($this->validator->validate($rounded)));
        $tooMuch = str_replace(['>285.00<', '>1785.00<'], ['>286.00<', '>1786.00<'], $this->invoiceXml());
        $this->assertSame(['BR-CO-17'], $this->codes($this->validator->validate($tooMuch)));
    }

    public function test_an_untaxed_category_must_not_show_tax(): void {
        $xml = str_replace(['>0.00</cbc:TaxAmount>', '>1500.00</cbc:TaxInclusiveAmount>', '>1500.00</cbc:PayableAmount>'], ['>0.10</cbc:TaxAmount>', '>1500.10</cbc:TaxInclusiveAmount>', '>1500.10</cbc:PayableAmount>'], $this->invoiceXml(TaxCategory::ZERO_RATED));

        $this->assertSame(['BR-Z-09'], $this->codes($this->validator->validate($xml)));
    }

    public function test_the_categories_of_lines_and_breakdown_must_match(): void {
        $xml = (string) preg_replace('~(<cac:ClassifiedTaxCategory.*?<cbc:ID[^>]*>)S<~s', '${1}Z<', $this->invoiceXml());
        $this->assertSame(['BR-S-08', 'BR-Z-01'], $this->codes($this->validator->validate($xml)));

        $xml = (string) preg_replace('~(<cac:ClassifiedTaxCategory.*?<cbc:ID[^>]*>)S<~s', '${1}X<', $this->invoiceXml());
        $this->assertContains('BR-CL-18', $this->codes($this->validator->validate($xml)));
    }

    /** Nachlässe und Zuschläge zählen in Summe, Nettobetrag und Aufschlüsselung. */
    public function test_allowance_totals_are_checked(): void {
        $xml = $this->exemptXRechnungWithAllowances()->toUblXml();
        foreach (['AllowanceTotalAmount' => 'BR-CO-11', 'ChargeTotalAmount' => 'BR-CO-12'] as $element => $code) {
            $this->assertSame([$code, 'BR-CO-13'], $this->codes($this->validator->validate($this->withAmount($xml, $element, '1.23'))));

            $without = (string) preg_replace("~<cbc:{$element}.*?</cbc:{$element}>~s", '', $xml);
            $this->assertSame([$code, 'BR-CO-13'], $this->codes($this->validator->validate($without)));
        }
    }

    /** Die Steuer in Buchwährung (BT-111) darf vor der Rechnungssteuer stehen. */
    public function test_a_tax_amount_in_accounting_currency_is_not_the_invoice_tax(): void {
        $accounting = '<cac:TaxTotal><cbc:TaxAmount currencyID="CHF">270.00</cbc:TaxAmount></cac:TaxTotal>';
        $xml = str_replace('<cac:TaxTotal>', $accounting . '<cac:TaxTotal>', $this->invoiceXml());
        $this->assertSame([], $this->codes($this->validator->validate($xml)));

        $foreign = (string) preg_replace('~(<cac:TaxTotal>\s*<cbc:TaxAmount[^>]*currencyID=")EUR~', '${1}CHF', $this->invoiceXml());
        $this->assertSame(['BR-CO-15'], $this->codes($this->validator->validate($foreign)));
    }

    /** Die Extension rechnet Zahlungen für Dritte in den Zahlbetrag ein (BR-DEX-09). */
    public function test_the_amount_due_of_an_extension_invoice_is_left_open(): void {
        $xml = $this->withAmount($this->fullXRechnung(profile: ERechnungProfile::XRECHNUNG_EXTENSION)->toUblXml(), 'PayableAmount', '1.00');

        $this->assertNotContains('BR-CO-16', $this->codes($this->validator->validate($xml)));
    }

    public function test_type_and_currency_must_be_in_the_code_lists(): void {
        $xml = str_replace('>380<', '>999<', $this->invoiceXml());
        $this->assertSame(['BR-CL-01'], $this->codes($this->validator->validate($xml)));

        // Kleingeschrieben ist es kein Code; DEM ist aus ISO 4217 gestrichen.
        foreach (['eur', 'DEM'] as $currency) {
            $xml = str_replace(['>EUR<', '"EUR"'], [">{$currency}<", "\"{$currency}\""], $this->invoiceXml());
            $this->assertSame(['BR-CL-04', 'BR-CL-03'], $this->codes($this->validator->validate($xml)));
        }
    }

    private function withAmount(string $xml, string $element, string $amount): string {
        $changed = preg_replace("~(<cbc:{$element}[^>]*>)[^<]*(</cbc:{$element}>)~", '${1}' . $amount . '${2}', $xml, 1, $count);
        $this->assertSame(1, $count, "{$element} fehlt im Beleg");

        return (string) $changed;
    }
}
