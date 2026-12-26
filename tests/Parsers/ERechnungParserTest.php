<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ERechnungParserTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Enums\CurrencyCode;
use DateTimeImmutable;
use ERechnungToolkit\Builders\ERechnungDocumentBuilder;
use ERechnungToolkit\Enums\{ERechnungProfile, InvoiceType, PaymentMeansCode, TaxCategory};
use ERechnungToolkit\Exceptions\{MalformedXmlException, UnsupportedFormatException};
use ERechnungToolkit\Generators\ERechnungGenerator;
use ERechnungToolkit\Parsers\ERechnungParser;
use ERRORToolkit\Factories\ConsoleLoggerFactory;
use ERRORToolkit\LoggerRegistry;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\{BaseTestCase, XRechnungDocuments};

/**
 * Tests for E-Rechnung Parser.
 */
class ERechnungParserTest extends BaseTestCase {
    use XRechnungDocuments;

    private ERechnungParser $parser;
    private ERechnungGenerator $generator;

    protected function setUp(): void {
        parent::setUp();

        $this->parser = new ERechnungParser;
        $this->generator = new ERechnungGenerator;
    }

    public function test_parse_ubl_invoice(): void {
        $original = ERechnungDocumentBuilder::create('INV-2026-001')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withBuyer('Kunde AG', 'DE987654321')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->addLine('Beratungsleistung', 10, 150.00, 19.0)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        $this->assertEquals('INV-2026-001', $parsed->getId());
        $this->assertEquals('2026-01-22', $parsed->getIssueDate()->format('Y-m-d'));
        $this->assertEquals(InvoiceType::INVOICE, $parsed->getInvoiceType());
        $this->assertEquals(CurrencyCode::Euro, $parsed->getCurrency());
    }

    public function test_parse_ubl_seller_party(): void {
        $original = ERechnungDocumentBuilder::create('INV-2026-001')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withSellerContact('Max Mustermann', '+49 30 12345', 'max@muster.de')
            ->withBuyer('Kunde AG')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->addLine('Test', 1, 100.00)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        $seller = $parsed->getSeller();
        $this->assertEquals('Muster GmbH', $seller->getName());
        $this->assertEquals('DE123456789', $seller->getVatId());
        $this->assertNotNull($seller->getPostalAddress());
        $this->assertEquals('Musterstraße 1', $seller->getPostalAddress()->getStreetName());
        $this->assertEquals('12345', $seller->getPostalAddress()->getPostalCode());
        $this->assertEquals('Berlin', $seller->getPostalAddress()->getCity());
    }

    public function test_parse_ubl_buyer_party(): void {
        $original = ERechnungDocumentBuilder::create('INV-2026-001')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withBuyer('Kunde AG', 'DE987654321')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->addLine('Test', 1, 100.00)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        $buyer = $parsed->getBuyer();
        $this->assertEquals('Kunde AG', $buyer->getName());
        $this->assertEquals('DE987654321', $buyer->getVatId());
        $this->assertNotNull($buyer->getPostalAddress());
        $this->assertEquals('54321', $buyer->getPostalAddress()->getPostalCode());
        $this->assertEquals('München', $buyer->getPostalAddress()->getCity());
    }

    public function test_parse_ubl_invoice_lines(): void {
        $original = ERechnungDocumentBuilder::create('INV-2026-001')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withBuyer('Kunde AG')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->addLine('Beratungsleistung', 10, 150.00, 19.0)
            ->addLine('Software-Lizenz', 1, 499.00, 19.0)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        $lines = $parsed->getLines();
        $this->assertCount(2, $lines);

        $this->assertEquals('Beratungsleistung', $lines[0]->getItemName());
        $this->assertEquals(10.0, $lines[0]->getQuantity());
        $this->assertSame('150.00', $lines[0]->getUnitPrice()->getAmount());
        $this->assertSame('1500.00', $lines[0]->getNetAmount()->getAmount());
        $this->assertEquals(19.0, $lines[0]->getTaxPercent());

        $this->assertEquals('Software-Lizenz', $lines[1]->getItemName());
        $this->assertEquals(1.0, $lines[1]->getQuantity());
        $this->assertSame('499.00', $lines[1]->getNetAmount()->getAmount());
    }

    public function test_parse_ubl_tax_total(): void {
        $original = ERechnungDocumentBuilder::create('INV-2026-001')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withBuyer('Kunde AG')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->addLine('Produkt', 1, 100.00, 19.0)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        $taxTotal = $parsed->getTaxTotal();
        $this->assertNotNull($taxTotal);
        $this->assertSame('19.00', $taxTotal->getTaxAmount()->getAmount());

        $subtotals = $taxTotal->getSubtotals();
        $this->assertCount(1, $subtotals);
        $this->assertSame('100.00', $subtotals[0]->getTaxableAmount()->getAmount());
        $this->assertEquals(19.0, $subtotals[0]->getPercent());
    }

    public function test_parse_ubl_monetary_total(): void {
        $original = ERechnungDocumentBuilder::create('INV-2026-001')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withBuyer('Kunde AG')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->addLine('Produkt', 1, 100.00, 19.0)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        $total = $parsed->getMonetaryTotal();
        $this->assertNotNull($total);
        $this->assertSame('100.00', $total->getLineExtensionAmount()->getAmount());
        $this->assertSame('100.00', $total->getTaxExclusiveAmount()->getAmount());
        $this->assertSame('119.00', $total->getTaxInclusiveAmount()->getAmount());
        $this->assertSame('119.00', $total->getPayableAmount()->getAmount());
    }

    public function test_parse_cii_invoice(): void {
        $original = ERechnungDocumentBuilder::zugferd('ZF-2026-001', ERechnungProfile::EN16931)
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Lieferant GmbH', 'DE123456789')
            ->withSellerAddress('Lieferantenweg 5', '50667', 'Köln')
            ->withBuyer('Empfänger AG')
            ->withBuyerAddress('Empfängerstraße 10', '60311', 'Frankfurt')
            ->addLine('Ware A', 5, 100.00, 19.0)
            ->build();

        $xml = $this->generator->generateCii($original);
        $parsed = $this->parser->parse($xml);

        $this->assertEquals('ZF-2026-001', $parsed->getId());
        $this->assertEquals('2026-01-22', $parsed->getIssueDate()->format('Y-m-d'));
        $this->assertEquals(InvoiceType::INVOICE, $parsed->getInvoiceType());
    }

    public function test_parse_cii_seller_party(): void {
        $original = ERechnungDocumentBuilder::zugferd('ZF-2026-001', ERechnungProfile::EN16931)
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Lieferant GmbH', 'DE123456789')
            ->withSellerAddress('Lieferantenweg 5', '50667', 'Köln')
            ->withBuyer('Empfänger AG')
            ->withBuyerAddress('Empfängerstraße 10', '60311', 'Frankfurt')
            ->addLine('Test', 1, 100.00)
            ->build();

        $xml = $this->generator->generateCii($original);
        $parsed = $this->parser->parse($xml);

        $seller = $parsed->getSeller();
        $this->assertEquals('Lieferant GmbH', $seller->getName());
        $this->assertEquals('DE123456789', $seller->getVatId());
    }

    public function test_parse_cii_invoice_lines(): void {
        $original = ERechnungDocumentBuilder::zugferd('ZF-2026-001', ERechnungProfile::EN16931)
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Lieferant GmbH', 'DE123456789')
            ->withSellerAddress('Lieferantenweg 5', '50667', 'Köln')
            ->withBuyer('Empfänger AG')
            ->withBuyerAddress('Empfängerstraße 10', '60311', 'Frankfurt')
            ->addLine('Ware A', 5, 100.00, 19.0)
            ->addLine('Ware B', 10, 50.00, 19.0)
            ->build();

        $xml = $this->generator->generateCii($original);
        $parsed = $this->parser->parse($xml);

        $lines = $parsed->getLines();
        $this->assertCount(2, $lines);

        $this->assertEquals('Ware A', $lines[0]->getItemName());
        $this->assertEquals(5.0, $lines[0]->getQuantity());
        $this->assertSame('100.00', $lines[0]->getUnitPrice()->getAmount());
        $this->assertSame('500.00', $lines[0]->getNetAmount()->getAmount());
    }

    public function test_roundtrip_ubl(): void {
        $original = ERechnungDocumentBuilder::create('RT-UBL-001')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withDueDate(new DateTimeImmutable('2026-02-21'))
            ->withSeller('Roundtrip Seller GmbH', 'DE111111111')
            ->withSellerAddress('Sellerstraße 1', '10115', 'Berlin')
            ->withBuyer('Roundtrip Buyer AG', 'DE222222222')
            ->withBuyerAddress('Buyerweg 2', '80333', 'München')
            ->withOrderReference('ORDER-001')
            ->addLine('Produkt A', 5, 100.00, 19.0)
            ->addLine('Produkt B', 3, 200.00, 19.0)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        // Compare essential fields
        $this->assertEquals($original->getId(), $parsed->getId());
        $this->assertEquals(
            $original->getIssueDate()->format('Y-m-d'),
            $parsed->getIssueDate()->format('Y-m-d')
        );
        $this->assertEquals($original->getInvoiceType(), $parsed->getInvoiceType());
        $this->assertEquals($original->getCurrency(), $parsed->getCurrency());
        $this->assertEquals($original->countLines(), $parsed->countLines());
        $this->assertEquals($original->getOrderReference(), $parsed->getOrderReference());

        // Compare seller
        $this->assertEquals(
            $original->getSeller()->getName(),
            $parsed->getSeller()->getName()
        );
        $this->assertEquals(
            $original->getSeller()->getVatId(),
            $parsed->getSeller()->getVatId()
        );

        // Compare buyer
        $this->assertEquals(
            $original->getBuyer()->getName(),
            $parsed->getBuyer()->getName()
        );

        // Compare totals
        $this->assertEquals(
            $original->getMonetaryTotal()?->getLineExtensionAmount(),
            $parsed->getMonetaryTotal()?->getLineExtensionAmount()
        );
        $this->assertEquals(
            $original->getTaxTotal()?->getTaxAmount(),
            $parsed->getTaxTotal()?->getTaxAmount()
        );
    }

    public function test_roundtrip_cii(): void {
        $original = ERechnungDocumentBuilder::zugferd('RT-CII-001', ERechnungProfile::EN16931)
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('CII Seller GmbH', 'DE333333333')
            ->withSellerAddress('CII-Straße 1', '50667', 'Köln')
            ->withBuyer('CII Buyer AG')
            ->withBuyerAddress('CII-Weg 2', '60311', 'Frankfurt')
            ->addLine('CII Produkt', 2, 250.00, 19.0)
            ->build();

        $xml = $this->generator->generateCii($original);
        $parsed = $this->parser->parse($xml);

        $this->assertEquals($original->getId(), $parsed->getId());
        $this->assertEquals(
            $original->getIssueDate()->format('Y-m-d'),
            $parsed->getIssueDate()->format('Y-m-d')
        );
        $this->assertEquals(
            $original->getSeller()->getName(),
            $parsed->getSeller()->getName()
        );
        $this->assertEquals($original->countLines(), $parsed->countLines());
    }

    public function test_parse_x_rechnung_profile(): void {
        $original = ERechnungDocumentBuilder::xrechnung('XR-PARSE-001', '04011000-12345-67')
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('XRechnung Seller', 'DE444444444')
            ->withSellerAddress('XR-Straße 1', '10115', 'Berlin')
            ->withSellerEndpoint('seller@example.com', 'EM')
            ->withBuyer('Öffentliche Stelle')
            ->withBuyerAddress('Amtsweg 1', '80333', 'München')
            ->withBuyerLeitwegId('04011000-12345-67')
            ->addLine('Dienstleistung', 1, 1000.00)
            ->build();

        $xml = $this->generator->generateUbl($original);
        $parsed = $this->parser->parse($xml);

        $this->assertEquals(ERechnungProfile::XRECHNUNG, $parsed->getProfile());
    }

    public function test_parse_legacy_xoev_de_x_rechnung_profile_is_recognized(): void {
        // Older XRechnung 2.x files carry the deprecated "xoev-de:kosit"
        // authority. These must still be recognized as XRechnung when parsing.
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"'
            . ' xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"'
            . ' xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2">'
            . '<cbc:CustomizationID>urn:cen.eu:en16931:2017#compliant#urn:xoev-de:kosit:standard:xrechnung_3.0</cbc:CustomizationID>'
            . '<cbc:ID>XR-LEGACY-001</cbc:ID>'
            . '<cbc:IssueDate>2026-01-22</cbc:IssueDate>'
            . '<cbc:InvoiceTypeCode>380</cbc:InvoiceTypeCode>'
            . '<cbc:DocumentCurrencyCode>EUR</cbc:DocumentCurrencyCode>'
            . '<cac:AccountingSupplierParty><cac:Party><cac:PartyName><cbc:Name>Seller</cbc:Name></cac:PartyName></cac:Party></cac:AccountingSupplierParty>'
            . '<cac:AccountingCustomerParty><cac:Party><cac:PartyName><cbc:Name>Buyer</cbc:Name></cac:PartyName></cac:Party></cac:AccountingCustomerParty>'
            . '</Invoice>';

        $parsed = $this->parser->parse($xml);

        $this->assertEquals(ERechnungProfile::XRECHNUNG, $parsed->getProfile());
    }

    /** Gemeinsames Roundtrip-Dokument für die Zahlungs-/Rabatt-Features. */
    private function buildPaymentFeatureDocument(): \ERechnungToolkit\Entities\Document {
        $line = new \ERechnungToolkit\Entities\InvoiceLine(
            id: '1',
            quantity: 2.0,
            unitCode: \ERechnungToolkit\Enums\UnitCode::HOUR,
            netAmount: \CommonToolkit\ValueObjects\Money::of('190.00', CurrencyCode::Euro),
            itemName: 'Beratung',
            unitPrice: \CommonToolkit\ValueObjects\Money::of('100.00', CurrencyCode::Euro),
            taxCategory: \ERechnungToolkit\Enums\TaxCategory::STANDARD,
            taxPercent: 19.0
        );
        $line->addAllowanceCharge(\ERechnungToolkit\Entities\AllowanceCharge::discount(
            \CommonToolkit\ValueObjects\Money::of('10.00', CurrencyCode::Euro),
            'Rabatt',
            taxCategory: \ERechnungToolkit\Enums\TaxCategory::STANDARD,
            taxPercent: 19.0
        ));

        $document = ERechnungDocumentBuilder::create('INV-2026-077')
            ->withIssueDate(new DateTimeImmutable('2026-08-14'))
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withSellerAddress('Musterstraße 1', '12345', 'Berlin')
            ->withSellerBankAccount('DE89 3704 0044 0532 0130 00', 'COBADEFFXXX')
            ->withBuyer('Kunde AG', 'DE987654321')
            ->withBuyerAddress('Kundenweg 2', '54321', 'München')
            ->withPaymentTerms(new \ERechnungToolkit\Entities\PaymentTerms(
                note: '#SKONTO#TAGE=7#PROZENT=2.00#',
                netPaymentDays: 14,
                discountPercent: 2.0,
                discountDays: 7
            ))
            ->addInvoiceLine($line)
            ->build();

        $document->addAllowanceCharge(\ERechnungToolkit\Entities\AllowanceCharge::discount(
            \CommonToolkit\ValueObjects\Money::of('5.00', CurrencyCode::Euro),
            'Belegrabatt',
            taxCategory: \ERechnungToolkit\Enums\TaxCategory::STANDARD,
            taxPercent: 19.0
        ));
        $document->setRemittanceInformation('RE-2026-077');

        return $document;
    }

    public function test_parse_ubl_payment_details_line_and_document_allowances(): void {
        $xml = $this->generator->generateUbl($this->buildPaymentFeatureDocument());
        $parsed = $this->parser->parse($xml);

        $this->assertEquals('DE89370400440532013000', str_replace(' ', '', (string) $parsed->getSeller()->getIban()));
        $this->assertEquals('COBADEFFXXX', $parsed->getSeller()->getBic());
        $this->assertEquals('RE-2026-077', $parsed->getRemittanceInformation());

        $terms = $parsed->getPaymentTerms();
        $this->assertNotNull($terms);
        $this->assertEquals(2.0, $terms->getDiscountPercent());
        $this->assertEquals(7, $terms->getDiscountDays());

        $lines = $parsed->getLines();
        $this->assertCount(1, $lines);
        $this->assertCount(1, $lines[0]->getAllowanceCharges());
        $this->assertEquals('10.00', $lines[0]->getTotalAllowances()->getAmount());

        $documentAllowances = $parsed->getAllowanceCharges();
        $this->assertCount(1, $documentAllowances);
        $this->assertTrue($documentAllowances[0]->isAllowance());
        $this->assertEquals('5.00', $documentAllowances[0]->getAmount()->getAmount());
    }

    public function test_parse_cii_payment_details_line_and_document_allowances(): void {
        $xml = $this->generator->generateCii($this->buildPaymentFeatureDocument());
        $parsed = $this->parser->parse($xml);

        $this->assertEquals('DE89370400440532013000', str_replace(' ', '', (string) $parsed->getSeller()->getIban()));
        $this->assertEquals('COBADEFFXXX', $parsed->getSeller()->getBic());
        $this->assertEquals('RE-2026-077', $parsed->getRemittanceInformation());

        $terms = $parsed->getPaymentTerms();
        $this->assertNotNull($terms);
        $this->assertEquals(2.0, $terms->getDiscountPercent());
        $this->assertEquals(7, $terms->getDiscountDays());

        $lines = $parsed->getLines();
        $this->assertCount(1, $lines);
        $this->assertCount(1, $lines[0]->getAllowanceCharges());
        $this->assertEquals('10.00', $lines[0]->getTotalAllowances()->getAmount());

        $documentAllowances = $parsed->getAllowanceCharges();
        $this->assertCount(1, $documentAllowances);
        $this->assertEquals('5.00', $documentAllowances[0]->getAmount()->getAmount());
    }

    /** Kein XML (PDF oder Text unter XML-Namen) ist für Eingangskanäle Alltag: typisierte Exception, kein Fehlerprotokoll. */
    public function test_parse_invalid_xml_throws_malformed_xml_exception_without_error_log(): void {
        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        LoggerRegistry::setLogger($logger);
        try {
            $this->parser->parse('This is not valid XML');
            $this->fail('MalformedXmlException erwartet');
        } catch (MalformedXmlException $e) {
            $this->assertStringStartsWith('Failed to parse XML: Start tag expected', $e->getMessage());
        } finally {
            LoggerRegistry::setLogger(ConsoleLoggerFactory::getLogger());
        }
        $noise = array_values(array_filter($logger->records, static fn (array $r): bool => in_array($r[0], ['warning', 'error'], true)));
        $this->assertSame([], $noise, 'Nicht-XML ist kein Fehler des Parsers');
    }

    public function test_parse_unknown_format_throws_exception(): void {
        $this->expectException(UnsupportedFormatException::class);
        $this->expectExceptionMessage('Unknown E-Rechnung format (root <UnknownRoot> in namespace http://unknown.namespace)');

        $xml = '<?xml version="1.0"?><UnknownRoot xmlns="http://unknown.namespace"/>';
        $this->parser->parse($xml);
    }

    /** ZUGFeRD 1.0 (rsm:CrossIndustryDocument, 2014) — offizielles FeRD-Beispiel „COMFORT Einfach“. */
    public function test_parse_zugferd_1_0_comfort_sample(): void {
        $document = $this->parser->parseFile(__DIR__ . '/../resources/zugferd_1p0_comfort_einfach.xml');

        $this->assertSame('471102', $document->getId());
        $this->assertSame('2013-03-05', $document->getIssueDate()->format('Y-m-d'));
        $this->assertSame(InvoiceType::INVOICE, $document->getInvoiceType());
        $this->assertSame(ERechnungProfile::ZUGFERD1_COMFORT, $document->getProfile());
        $this->assertTrue($document->getProfile()->isLegacy());
        $this->assertSame(CurrencyCode::Euro, $document->getCurrency());
        $this->assertSame('2013-04-04', $document->getDueDate()?->format('Y-m-d'));
        $this->assertSame('2013-03-05', $document->getDeliveryDate()?->format('Y-m-d'));
        $this->assertSame('2013-471102', $document->getRemittanceInformation());
        $this->assertSame(PaymentMeansCode::DEBIT_TRANSFER, $document->getPaymentMeansCode());
        $this->assertCount(2, $document->getNotes());

        $seller = $document->getSeller();
        $this->assertSame('Lieferant GmbH', $seller->getName());
        $this->assertSame('DE123456789', $seller->getVatId());
        $this->assertSame('201/113/40209', $seller->getTaxRegistrationId());
        $this->assertSame('DE08 7009 0100 1234 5678 90', $seller->getIban());
        $this->assertSame('GENODEF1M04', $seller->getBic());
        $this->assertSame('München', $seller->getPostalAddress()?->getCity());
        $this->assertSame('Kunden AG Mitte', $document->getBuyer()->getName());
        $this->assertSame('Hans Muster', $document->getBuyer()->getContactName());

        $lines = $document->getLines();
        $this->assertCount(2, $lines);
        $this->assertSame('Trennblätter A4', $lines[0]->getItemName());
        $this->assertSame('TB100A4', $lines[0]->getSellersItemId());
        $this->assertSame(20.0, $lines[0]->getQuantity());
        $this->assertSame('9.90', $lines[0]->getUnitPrice()->withScale(2)->getAmount());
        $this->assertSame('198.00', $lines[0]->getNetAmount()->getAmount());
        $this->assertSame(19.0, $lines[0]->getTaxPercent());
        $this->assertSame(7.0, $lines[1]->getTaxPercent());

        $taxTotal = $document->getTaxTotal();
        $this->assertNotNull($taxTotal);
        $this->assertSame('56.87', $taxTotal->getTaxAmount()->getAmount());
        $this->assertCount(2, $taxTotal->getSubtotals());
        $totals = $document->getMonetaryTotal();
        $this->assertNotNull($totals);
        $this->assertSame('473.00', $totals->getLineExtensionAmount()->getAmount());
        $this->assertSame('529.87', $totals->getTaxInclusiveAmount()->getAmount());
        $this->assertSame('529.87', $totals->getPayableAmount()->getAmount());
    }

    /** Altprofile werden nur gelesen: der Generator schreibt das ZUGFeRD-2.x-Gegenstück. */
    public function test_legacy_zugferd_1_0_profile_is_generated_as_its_successor(): void {
        $document = ERechnungDocumentBuilder::zugferd('ZF1-2026-001', ERechnungProfile::ZUGFERD1_COMFORT)
            ->withIssueDate(new DateTimeImmutable('2026-01-22'))
            ->withSeller('Lieferant GmbH', 'DE123456789')
            ->withSellerAddress('Lieferantenweg 5', '50667', 'Köln')
            ->withBuyer('Empfänger AG')
            ->withBuyerAddress('Empfängerstraße 10', '60311', 'Frankfurt')
            ->addLine('Ware A', 5, 100.00, 19.0)
            ->build();

        $xml = $this->generator->generateCii($document);

        $this->assertStringContainsString('<ram:ID>urn:cen.eu:en16931:2017</ram:ID>', $xml);
        $this->assertStringNotContainsString('1p0:comfort', $xml);
        $this->assertSame(ERechnungProfile::EN16931, $this->parser->parse($xml)->getProfile());
    }

    /**
     * Test parsing real XRechnung sample file.
     */
    public function test_parse_real_x_rechnung_sample(): void {
        $samplePath = __DIR__ . '/../../.samples/E-Rechnung/01.01a-INVOICE_ubl.xml';

        // Die Datei liegt im Repo; fehlt sie, ist das ein Fehler und kein Grund zum Überspringen.
        $this->assertFileExists($samplePath);
        $doc = $this->parser->parseFile($samplePath);

        // Document metadata
        $this->assertEquals('123456XX', $doc->getId());
        $this->assertEquals('2016-04-04', $doc->getIssueDate()->format('Y-m-d'));
        $this->assertEquals(InvoiceType::INVOICE, $doc->getInvoiceType());
        $this->assertEquals(ERechnungProfile::XRECHNUNG, $doc->getProfile());
        $this->assertEquals(CurrencyCode::Euro, $doc->getCurrency());

        // Buyer reference (Leitweg-ID)
        $this->assertEquals('04011000-12345-03', $doc->getBuyerReference());

        // Seller
        $seller = $doc->getSeller();
        $this->assertEquals('[Seller trading name]', $seller->getName());
        $this->assertEquals('DE 123456789', $seller->getVatId());
        $this->assertNotNull($seller->getPostalAddress());
        $this->assertEquals('[Seller address line 1]', $seller->getPostalAddress()->getStreetName());
        $this->assertEquals('12345', $seller->getPostalAddress()->getPostalCode());
        $this->assertEquals('[Seller city]', $seller->getPostalAddress()->getCity());
        $this->assertEquals('seller@email.de', $seller->getEndpointId());
        // PartyLegalEntity/CompanyID ist die Registernummer (BT-30); früher stand sie als Steuernummer im Ergebnis.
        $this->assertSame('[HRA-Eintrag]', $seller->getLegalRegistrationId());
        $this->assertNull($seller->getTaxRegistrationId());

        // Buyer
        $buyer = $doc->getBuyer();
        $this->assertEquals('[Buyer name]', $buyer->getName());
        $this->assertNotNull($buyer->getPostalAddress());
        $this->assertEquals('[Buyer address line 1]', $buyer->getPostalAddress()->getStreetName());
        $this->assertEquals('12345', $buyer->getPostalAddress()->getPostalCode());
        $this->assertEquals('[Buyer city]', $buyer->getPostalAddress()->getCity());

        // Invoice lines
        $this->assertEquals(2, $doc->countLines());
        $lines = $doc->getLines();

        // Line 1: Zeitschrift
        $this->assertEquals('Zeitschrift [...]', $lines[0]->getItemName());
        $this->assertEquals(1, $lines[0]->getQuantity());
        $this->assertSame('288.79', $lines[0]->getUnitPrice()->getAmount());
        $this->assertSame('288.79', $lines[0]->getNetAmount()->getAmount());
        $this->assertEquals(7.0, $lines[0]->getTaxPercent());

        // Line 2: Porto
        $this->assertEquals('Porto + Versandkosten', $lines[1]->getItemName());
        $this->assertEquals(1, $lines[1]->getQuantity());
        $this->assertSame('26.07', $lines[1]->getUnitPrice()->getAmount());
        $this->assertSame('26.07', $lines[1]->getNetAmount()->getAmount());
        $this->assertEquals(7.0, $lines[1]->getTaxPercent());

        // Tax total
        $taxTotal = $doc->getTaxTotal();
        $this->assertNotNull($taxTotal);
        $this->assertSame('22.04', $taxTotal->getTaxAmount()->getAmount());

        // Monetary total
        $monetaryTotal = $doc->getMonetaryTotal();
        $this->assertNotNull($monetaryTotal);
        $this->assertSame('314.86', $monetaryTotal->getLineExtensionAmount()->getAmount());
        $this->assertSame('336.90', $monetaryTotal->getPayableAmount()->getAmount());
    }
    public function test_cii_credit_note_roundtrip_keeps_preceding_invoice_and_party_details(): void {
        $parsed = $this->parser->parse($this->generator->generateCii($this->fullXRechnung(creditNote: true)));

        $this->assertSame(InvoiceType::CREDIT_NOTE, $parsed->getInvoiceType());
        $this->assertSame('XR-2026-0815', $parsed->getPrecedingInvoiceReference());
        $this->assertSame(ERechnungProfile::XRECHNUNG, $parsed->getProfile());
        // Nach der Umstellung auf die XSD-Reihenfolge liest der Parser weiter alles.
        $seller = $parsed->getSeller();
        $this->assertSame('DE123456789', $seller->getVatId());
        $this->assertSame('Max Müller', $seller->getContactName());
        $this->assertSame('rechnung@verkaeufer.de', $seller->getEndpointId());
        $this->assertSame('Berlin', $seller->getPostalAddress()?->getCity());
        $this->assertSame($this->leitwegId, $parsed->getBuyer()->getEndpointId());
    }

    public function test_ubl_credit_note_roundtrip_keeps_due_date_from_payment_means(): void {
        $xml = $this->generator->generateUbl($this->fullXRechnung(creditNote: true));
        $parsed = $this->parser->parse($xml);

        $this->assertDoesNotMatchRegularExpression('#<cbc:DueDate[\s>]#', $xml);
        $this->assertMatchesRegularExpression('#<cbc:PaymentDueDate[^>]*>2026-10-17</cbc:PaymentDueDate>#', $xml);
        $this->assertSame('2026-10-17', $parsed->getDueDate()?->format('Y-m-d'));
        $this->assertSame('XR-2026-0815', $parsed->getPrecedingInvoiceReference());
    }

    public function test_ubl_credit_note_carries_project_reference_as_document_reference(): void {
        $credit = $this->generator->generateUbl($this->fullXRechnung(creditNote: true));
        $invoice = $this->generator->generateUbl($this->fullXRechnung());

        // UBL-CreditNote: TaxPointDate vor dem Typcode, BT-11 als Dokumentart 50.
        $this->assertStringNotContainsString('cac:ProjectReference', $credit);
        $this->assertMatchesRegularExpression('#<cbc:TaxPointDate>2026-09-10</cbc:TaxPointDate>\s*<cbc:CreditNoteTypeCode>#', $credit);
        $this->assertMatchesRegularExpression('#<cbc:ID[^>]*>PRJ-2026-03</cbc:ID>\s*<cbc:DocumentTypeCode[^>]*>50</cbc:DocumentTypeCode>#', $credit);
        $this->assertStringContainsString('<cac:ProjectReference', $invoice);

        foreach (['credit' => $credit, 'invoice' => $invoice] as $kind => $xml) {
            $parsed = $this->parser->parse($xml);
            $this->assertSame('PRJ-2026-03', $parsed->getProjectReference(), $kind);
            $this->assertSame('2026-09-10', $parsed->getTaxPointDate()?->format('Y-m-d'), $kind);
            $this->assertSame([], $parsed->getSupportingDocuments(), $kind);
        }
    }

    public function test_small_business_roundtrip_keeps_tax_number_apart_from_vat_id(): void {
        foreach (['ubl' => $this->generator->generateUbl(...), 'cii' => $this->generator->generateCii(...)] as $syntax => $generate) {
            $seller = $this->parser->parse($generate($this->smallBusinessXRechnung()))->getSeller();

            // Vorher stand im UBL-Zweig die Steuernummer als USt-IdNr. im Ergebnis.
            $this->assertNull($seller->getVatId(), $syntax);
            $this->assertSame('201/987/65432', $seller->getTaxRegistrationId(), $syntax);
            $this->assertSame('201/987/65432', $seller->getLegalEntityId(), $syntax);
        }
    }

    public function test_roundtrip_keeps_deliver_to_and_exemption_code(): void {
        foreach (['ubl' => $this->generator->generateUbl(...), 'cii' => $this->generator->generateCii(...)] as $syntax => $generate) {
            $parsed = $this->parser->parse($generate($this->intraCommunityXRechnung(fullDeliveryParty: true)));

            $delivery = $parsed->getDeliveryParty();
            $this->assertNotNull($delivery, $syntax);
            $this->assertSame('Lager Rotterdam', $delivery->getName(), $syntax);
            $this->assertSame('4012345000009', $delivery->getLegalEntityId(), $syntax);
            $this->assertSame('0088', $delivery->getLegalEntityScheme(), $syntax);
            $address = $delivery->getPostalAddress();
            $this->assertNotNull($address, $syntax);
            $this->assertSame('Havenweg 5', $address->getStreetName(), $syntax);
            $this->assertSame('3011 AA', $address->getPostalCode(), $syntax);
            $this->assertSame('Rotterdam', $address->getCity(), $syntax);
            $this->assertSame('Zuid-Holland', $address->getCountrySubdivision(), $syntax);
            $this->assertSame('NL', $address->getCountryCode(), $syntax);
            $this->assertSame('2026-11-10', $parsed->getDeliveryDate()?->format('Y-m-d'), $syntax);

            $subtotal = $parsed->getTaxTotal()?->getSubtotals()[0];
            $this->assertNotNull($subtotal, $syntax);
            $this->assertSame(TaxCategory::INTRA_COMMUNITY, $subtotal->getCategory(), $syntax);
            $this->assertSame('Steuerfreie innergemeinschaftliche Lieferung', $subtotal->getExemptionReason(), $syntax);
            $this->assertSame('VATEX-EU-IC', $subtotal->getExemptionReasonCode(), $syntax);
        }
    }

    public function test_deliver_to_address_without_street_is_read(): void {
        $document = ERechnungDocumentBuilder::create('INV-2026-020')
            ->withSeller('Muster GmbH', 'DE123456789')
            ->withBuyer('Kunde AG')
            ->withDeliveryAddress(null, '75001', 'Paris', 'FR')
            ->addLine('Ware', 1, 100.00)
            ->build();

        foreach (['ubl' => $this->generator->generateUbl($document), 'cii' => $this->generator->generateCii($document)] as $syntax => $xml) {
            $delivery = $this->parser->parse($xml)->getDeliveryParty();
            $this->assertNotNull($delivery, $syntax);
            $this->assertSame('', $delivery->getName(), $syntax);
            $address = $delivery->getPostalAddress();
            $this->assertNotNull($address, $syntax);
            $this->assertNull($address->getStreetName(), $syntax);
            $this->assertSame('Paris', $address->getCity(), $syntax);
            $this->assertSame('FR', $address->getCountryCode(), $syntax);
        }

        $withoutDelivery = $this->parser->parse($this->generator->generateUbl($this->fullXRechnung()));
        $this->assertNull($withoutDelivery->getDeliveryParty(), 'Nur ein Lieferdatum ist keine Lieferpartei');
    }

    public function test_legal_registration_is_read_apart_from_the_tax_number(): void {
        foreach (['ubl' => $this->generator->generateUbl(...), 'cii' => $this->generator->generateCii(...)] as $syntax => $generate) {
            $reverseCharge = $this->parser->parse($generate($this->reverseChargeXRechnung()));
            $this->assertSame('HRB 98765', $reverseCharge->getBuyer()->getLegalRegistrationId(), $syntax);
            $this->assertNull($reverseCharge->getBuyer()->getTaxRegistrationId(), $syntax);
            $this->assertNull($reverseCharge->getBuyer()->getVatId(), $syntax);
            $this->assertSame('VATEX-EU-AE', $reverseCharge->getTaxTotal()?->getSubtotals()[0]->getExemptionReasonCode(), $syntax);

            $notSubject = $this->parser->parse($generate($this->notSubjectXRechnung()));
            $this->assertSame('HRB 12345', $notSubject->getSeller()->getLegalRegistrationId(), $syntax);
            $this->assertSame('201/123/45678', $notSubject->getSeller()->getTaxRegistrationId(), $syntax);
            $this->assertSame(0.0, $notSubject->getLines()[0]->getTaxPercent(), $syntax);
            $this->assertSame('VATEX-EU-O', $notSubject->getTaxTotal()?->getSubtotals()[0]->getExemptionReasonCode(), $syntax);
        }
    }
}
