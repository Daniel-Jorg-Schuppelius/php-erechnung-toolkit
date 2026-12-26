<?php
/*
 * Created on   : Tue Jun 24 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XRechnungConformanceTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Generators;

use DateTimeImmutable;
use ERechnungToolkit\Builders\ERechnungDocumentBuilder;
use ERechnungToolkit\Entities\Document;
use ERechnungToolkit\Enums\{ERechnungProfile, InvoiceType, PaymentMeansCode};
use ERechnungToolkit\Generators\ERechnungGenerator;
use ERechnungToolkit\Validators\KositValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\{BaseTestCase, XRechnungDocuments};

/**
 * Konformitäts-Roundtrip: eine vollständig aufgebaute XRechnung muss in beiden
 * Syntaxen (UBL und CII) vom offiziellen KoSIT-Validator akzeptiert werden —
 * einschließlich Warnungen, denn `isValid()` ist erst ohne jeden Befund wahr.
 */
class XRechnungConformanceTest extends BaseTestCase {
    use XRechnungDocuments;

    private KositValidator $validator;

    protected function setUp(): void {
        parent::setUp();
        $this->validator = new KositValidator;
    }

    public function test_generated_ubl_xrechnung_is_kosit_valid(): void {
        if (!$this->validator->isAvailable()) {
            $this->markTestSkipped('KoSIT-Validator nicht verfügbar (Java-Laufzeit fehlt).');
        }

        $leitwegId = '04011000-12345-67';
        $document = ERechnungDocumentBuilder::xrechnung('XR-2026-0815', $leitwegId)
            ->withIssueDate(new DateTimeImmutable('2026-01-15'))
            ->withDueDate(new DateTimeImmutable('2026-02-15'))
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withSellerAddress('Verkäuferstraße 1', '10115', 'Berlin')
            ->withSellerEndpoint('seller@example.com', 'EM')
            ->withSellerContact('Max Müller', '+49 30 123456', 'kontakt@verkaeufer.de')
            ->withSellerBankAccount('DE89370400440532013000', 'COBADEFFXXX')
            ->withBuyer('Öffentliche Verwaltung')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withBuyerLeitwegId($leitwegId)
            ->withPaymentMeans(PaymentMeansCode::SEPA_CREDIT_TRANSFER)
            ->withPaymentTermsNet30()
            ->addLine('Dienstleistung', 1, 1000.00)
            ->build();

        $ubl = (new ERechnungGenerator)->generateUbl($document);
        $result = $this->validator->validate($ubl);

        $this->assertTrue(
            $result->isValid(),
            'Generierte XRechnung ist nicht valide: ' . implode('; ', array_map(
                static fn ($e) => $e->getCode() . ' ' . $e->getText(),
                $result->getErrors()
            ))
        );
        $this->assertTrue($result->isAccepted());
        $this->assertStringContainsString('XRechnung', (string) $result->getScenarioName());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array {
        return [
            'Rechnung UBL' => ['ubl', 'invoice'],
            'Rechnung CII' => ['cii', 'invoice'],
            'Gutschrift UBL' => ['ubl', 'credit'],
            'Gutschrift CII' => ['cii', 'credit'],
            'Selbst ausgestellte Rechnung UBL' => ['ubl', 'self-billed'],
            'Selbst ausgestellte Rechnung CII' => ['cii', 'self-billed'],
            'Schlussrechnung Bau UBL' => ['ubl', 'construction'],
            'Schlussrechnung Bau CII' => ['cii', 'construction'],
            'Kleinunternehmer UBL' => ['ubl', 'small'],
            'Kleinunternehmer CII' => ['cii', 'small'],
            'Unterlagen UBL' => ['ubl', 'supporting'],
            'Unterlagen CII' => ['cii', 'supporting'],
            'Unterlagen Gutschrift UBL' => ['ubl', 'supporting-credit'],
            'Unterlagen Gutschrift CII' => ['cii', 'supporting-credit'],
            'Extension UBL' => ['ubl', 'extension'],
            'Extension CII' => ['cii', 'extension'],
            'Innergemeinschaftlich mit Lieferland UBL' => ['ubl', 'intra-community'],
            'Innergemeinschaftlich mit Lieferland CII' => ['cii', 'intra-community'],
            'Innergemeinschaftlich mit Lieferort UBL' => ['ubl', 'intra-community-location'],
            'Innergemeinschaftlich mit Lieferort CII' => ['cii', 'intra-community-location'],
            'Nicht steuerbar UBL' => ['ubl', 'not-subject'],
            'Nicht steuerbar CII' => ['cii', 'not-subject'],
            'Reverse Charge mit Registernummer UBL' => ['ubl', 'reverse-charge'],
            'Reverse Charge mit Registernummer CII' => ['cii', 'reverse-charge'],
            'Gemischte Kategorien UBL' => ['ubl', 'mixed'],
            'Gemischte Kategorien CII' => ['cii', 'mixed'],
            'Feine Preise und Preisbasismenge UBL' => ['ubl', 'fine-prices'],
            'Feine Preise und Preisbasismenge CII' => ['cii', 'fine-prices'],
            'Lastschrift UBL' => ['ubl', 'direct-debit'],
            'Lastschrift CII' => ['cii', 'direct-debit'],
            'Schlussrechnung mit Vorauszahlung UBL' => ['ubl', 'prepaid'],
            'Schlussrechnung mit Vorauszahlung CII' => ['cii', 'prepaid'],
            'Kleinunternehmer mit Nachlass und Versand UBL' => ['ubl', 'exempt-allowances'],
            'Kleinunternehmer mit Nachlass und Versand CII' => ['cii', 'exempt-allowances'],
        ];
    }

    #[DataProvider('documents')]
    public function test_fully_populated_xrechnung_is_kosit_valid(string $syntax, string $kind): void {
        if (!$this->validator->isAvailable()) {
            $this->markTestSkipped('KoSIT-Validator nicht verfügbar (Java-Laufzeit fehlt).');
        }

        $document = match ($kind) {
            'credit' => $this->fullXRechnung(creditNote: true),
            'self-billed' => $this->fullXRechnung(type: InvoiceType::SELF_BILLED_INVOICE),
            'construction' => $this->fullXRechnung(type: InvoiceType::FINAL_CONSTRUCTION_INVOICE),
            'small' => $this->smallBusinessXRechnung(),
            'supporting' => $this->supportingDocumentXRechnung(),
            'supporting-credit' => $this->supportingDocumentXRechnung(creditNote: true),
            'extension' => $this->fullXRechnung(profile: ERechnungProfile::XRECHNUNG_EXTENSION),
            'intra-community' => $this->intraCommunityXRechnung(),
            'intra-community-location' => $this->intraCommunityXRechnung(fullDeliveryParty: true),
            'not-subject' => $this->notSubjectXRechnung(),
            'reverse-charge' => $this->reverseChargeXRechnung(),
            'mixed' => $this->mixedCategoriesXRechnung(),
            'fine-prices' => $this->finePricesXRechnung(),
            'direct-debit' => $this->directDebitXRechnung(),
            'prepaid' => $this->prepaidXRechnung(),
            'exempt-allowances' => $this->exemptXRechnungWithAllowances(),
            default => $this->fullXRechnung(),
        };
        $xml = $this->generate($document, cii: $syntax === 'cii');
        $result = $this->validator->validate($xml);

        $this->assertTrue(
            $result->isValid(),
            "{$kind}/{$syntax} ist nicht valide: " . implode('; ', array_map(
                static fn ($e) => $e->getCode() . ' ' . $e->getText(),
                [...$result->getErrors(), ...$result->getWarnings()]
            ))
        );
        $this->assertStringContainsString($syntax === 'cii' ? '(CII)' : '(UBL', (string) $result->getScenarioName());
        if ($kind === 'extension') {
            $this->assertStringContainsStringIgnoringCase('extension', (string) $result->getScenarioName());
        }
    }

    /**
     * Fälligkeit (BT-9) ohne Zahlungsbedingungen (BT-20): CII trägt BT-9 nur
     * im Block SpecifiedTradePaymentTerms. Fehlte er, schlug BR-CO-25 an -
     * so erzeugte der CKonverter-Core bis 0.23.0 jede Rechnung mit
     * Zahlungsziel in Tagen.
     *
     * @return array<string, array{string}>
     */
    public static function syntaxes(): array {
        return ['UBL' => ['ubl'], 'CII' => ['cii']];
    }

    #[DataProvider('syntaxes')]
    public function test_due_date_without_payment_terms_is_kosit_valid(string $syntax): void {
        if (!$this->validator->isAvailable()) {
            $this->markTestSkipped('KoSIT-Validator nicht verfügbar (Java-Laufzeit fehlt).');
        }

        $document = ERechnungDocumentBuilder::create('XR-2026-0816')
            ->withProfile(ERechnungProfile::XRECHNUNG)
            ->withIssueDate(new DateTimeImmutable('2026-11-14'))
            ->withDueDate(new DateTimeImmutable('2026-11-28'))
            ->withSeller('Verkäufer GmbH', 'DE123456789')
            ->withSellerAddress('Verkäuferstraße 1', '10115', 'Berlin')
            ->withSellerEndpoint('seller@example.com', 'EM')
            ->withSellerContact('Max Müller', '+49 30 123456', 'kontakt@verkaeufer.de')
            ->withSellerBankAccount('DE89370400440532013000')
            ->withBuyer('Kunde AG')
            ->withBuyerAddress('Nebenweg 2', '80331', 'München')
            ->withBuyerEndpoint('eingang@kunde.example', 'EM')
            ->withBuyerReference('K-4711')
            ->addLine('Beratung', 2, 100.00)
            ->build();

        $this->assertNull($document->getPaymentTerms());
        $xml = $this->generate($document, cii: $syntax === 'cii');
        $result = $this->validator->validate($xml);

        $this->assertTrue(
            $result->isValid(),
            "{$syntax} ist nicht valide: " . implode('; ', array_map(
                static fn ($e) => $e->getCode() . ' ' . $e->getText(),
                [...$result->getErrors(), ...$result->getWarnings()]
            ))
        );
        if ($syntax === 'cii') {
            $this->assertMatchesRegularExpression('/<ram:DueDateDateTime[ >]/', $xml);
        }
    }

    /**
     * Gegenprobe: ohne Lieferanschrift weist KoSIT die innergemeinschaftliche
     * Lieferung nach BR-IC-12 ab — der Fall, den die Lieferanschrift schließt.
     */
    public function test_intra_community_supply_without_delivery_country_is_rejected(): void {
        if (!$this->validator->isAvailable()) {
            $this->markTestSkipped('KoSIT-Validator nicht verfügbar (Java-Laufzeit fehlt).');
        }

        $result = $this->validator->validate($this->generate($this->intraCommunityXRechnung(withDeliveryAddress: false), cii: false));

        $this->assertFalse($result->isValid());
        $this->assertContains('BR-IC-12', array_map(static fn ($e): string => $e->getCode(), $result->getErrors()));
    }

    private function generate(Document $document, bool $cii): string {
        $generator = new ERechnungGenerator;

        return $cii ? $generator->generateCii($document) : $generator->generateUbl($document);
    }
}
