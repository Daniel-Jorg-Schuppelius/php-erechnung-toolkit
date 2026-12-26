<?php
/*
 * Created on   : Wed Jan 22 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ZugferdPdfParserTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use ERechnungToolkit\Generators\ERechnungGenerator;
use ERechnungToolkit\Parsers\ZugferdPdfParser;
use ERRORToolkit\Factories\ConsoleLoggerFactory;
use ERRORToolkit\LoggerRegistry;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\Contracts\{BaseTestCase, XRechnungDocuments};

/**
 * Tests for ZUGFeRD PDF Parser.
 */
class ZugferdPdfParserTest extends BaseTestCase {
    use XRechnungDocuments;

    private ZugferdPdfParser $parser;

    protected function setUp(): void {
        parent::setUp();
        $this->parser = new ZugferdPdfParser;
    }

    public function test_is_available_returns_bool(): void {
        $result = $this->parser->isAvailable();
        $this->assertContains($result, [true, false]);
    }

    public function test_parse_file_with_pdf_toolkit(): void {
        if (!$this->parser->isAvailable()) {
            $this->markTestSkipped('PDF Toolkit is not installed or pdfdetach/pdftk not available');
        }

        // Ohne echte ZUGFeRD-PDF testen wir null-Rückgabe
        $tempPdf = $this->createTempPdf();

        try {
            $document = $this->parser->parseFile($tempPdf);
            // Normale PDF ohne ZUGFeRD sollte null zurückgeben
            $this->assertNull($document);
        } finally {
            unlink($tempPdf);
        }
    }

    public function test_is_zugferd_pdf_with_non_zugferd_pdf(): void {
        if (!$this->parser->isAvailable()) {
            $this->markTestSkipped('PDF Toolkit is not installed');
        }

        $tempPdf = $this->createTempPdf();

        try {
            $result = $this->parser->isZugferdPdf($tempPdf);
            $this->assertFalse($result);
        } finally {
            unlink($tempPdf);
        }
    }

    public function test_extract_xml_returns_null_for_non_zugferd_pdf(): void {
        if (!$this->parser->isAvailable()) {
            $this->markTestSkipped('PDF Toolkit is not installed');
        }

        $tempPdf = $this->createTempPdf();

        try {
            $xml = $this->parser->extractXml($tempPdf);
            $this->assertNull($xml);
        } finally {
            unlink($tempPdf);
        }
    }

    public function test_list_attachments_returns_array(): void {
        if (!$this->parser->isAvailable()) {
            $this->markTestSkipped('PDF Toolkit is not installed');
        }

        $tempPdf = $this->createTempPdf();

        try {
            $attachments = $this->parser->listAttachments($tempPdf);
            $this->assertEmpty($attachments, 'Regular PDF should have no attachments');
        } finally {
            unlink($tempPdf);
        }
    }

    public function test_parse_xml_with_valid_cii(): void {
        // Test mit gültigem CII XML (ohne PDF)
        $ciiXml = $this->getSampleCiiXml();

        $document = $this->parser->parseXml($ciiXml);

        $this->assertNotNull($document);
        $this->assertEquals('ZF-TEST-001', $document->getId());
    }

    /** Kaputte XML unter Rechnungs-Dateinamen: null mit Warnung, ohne Fehler und Stacktrace. */
    public function test_parse_xml_with_invalid_xml(): void {
        $logger = new class extends AbstractLogger {
            /** @var list<array{0: string, 1: string}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        LoggerRegistry::setLogger($logger);
        try {
            $document = $this->parser->parseXml('invalid xml content');
        } finally {
            LoggerRegistry::setLogger(ConsoleLoggerFactory::getLogger());
        }

        $this->assertNull($document);
        $this->assertSame([], array_values(array_filter($logger->records, static fn (array $r): bool => $r[0] === 'error')));
        $this->assertNotSame([], array_filter($logger->records, static fn (array $r): bool => $r[0] === 'warning'));
    }

    /** Fremde XML unter Rechnungs-Dateinamen: null ohne Fehlerprotokoll (Warnung statt Stacktrace). */
    public function test_parse_xml_with_unknown_root_returns_null(): void {
        $this->assertNull($this->parser->parseXml('<?xml version="1.0"?><Katalog xmlns="urn:example:katalog"/>'));
    }

    /** Hinweise des XML-Lesers und der Grund einer Ablehnung bleiben für den Aufrufer lesbar. */
    public function test_notices_of_the_embedded_invoice_are_passed_on(): void {
        $xml = $this->getSampleCiiXml();

        $this->assertNotNull($this->parser->parseXml((string) preg_replace('~(<ram:InvoiceCurrencyCode>)EUR(</)~', '$1$2', $xml, 1, $replaced)));
        $this->assertSame(1, $replaced);
        $this->assertNotSame([], array_filter($this->parser->getNotices(), static fn (string $n): bool => str_contains($n, 'Belegwährung')));

        $this->assertNull($this->parser->parseXml(str_replace('<ram:InvoiceCurrencyCode>EUR<', '<ram:InvoiceCurrencyCode>XYZ<', $xml)));
        $this->assertSame(['Unsupported currency code XYZ in ram:InvoiceCurrencyCode.'], $this->parser->getNotices());

        $this->assertNull($this->parser->parseString(''));
        $this->assertSame([], $this->parser->getNotices());
    }

    public function test_missing_invoice_date_is_named_as_the_reason(): void {
        $xml = (string) preg_replace('~(<udt:DateTimeString format="102">)\d{8}<~', '${1}20261340<', $this->getSampleCiiXml(), 1, $replaced);
        $this->assertSame(1, $replaced);

        $this->assertNull($this->parser->parseXml($xml));
        $this->assertSame(['Missing or invalid ram:IssueDateTime'], $this->parser->getNotices());
    }

    public function test_attachment_limits_reach_the_reader(): void {
        $xml = (new ERechnungGenerator)->generateCii($this->supportingDocumentXRechnung());

        $parser = new ZugferdPdfParser(maxAttachmentBytes: 40);
        $this->assertNull($parser->parseXml($xml)?->getSupportingDocuments()[0]->getContent());
        $this->assertCount(2, $parser->getNotices());

        $parser = new ZugferdPdfParser(maxAttachments: 1);
        $documents = $parser->parseXml($xml)?->getSupportingDocuments() ?? [];
        $this->assertNotNull($documents[0]->getContent());
        $this->assertNull($documents[1]->getContent());
    }

    public function test_string_entry_points_reject_empty_content(): void {
        $this->assertFalse($this->parser->isZugferdPdfContent(''));
        $this->assertNull($this->parser->parseString(''));
        $this->assertNull($this->parser->extractXmlFromString(''));
    }

    public function test_parse_string_returns_null_for_plain_pdf_and_leaves_no_temp_file(): void {
        if (!$this->parser->isAvailable()) {
            $this->markTestSkipped('PDF Toolkit is not installed');
        }

        $path = $this->createTempPdf();
        $content = (string) file_get_contents($path);
        unlink($path);
        $before = glob(sys_get_temp_dir() . '/zugferd_*') ?: [];

        $this->assertFalse($this->parser->isZugferdPdfContent($content));
        $this->assertNull($this->parser->parseString($content));
        $this->assertSame($before, glob(sys_get_temp_dir() . '/zugferd_*') ?: []);
    }

    /**
     * Creates a minimal PDF for testing.
     */
    private function createTempPdf(): string {
        $tempFile = sys_get_temp_dir() . '/test_' . uniqid() . '.pdf';

        // Minimales gültiges PDF
        $pdf = "%PDF-1.4\n";
        $pdf .= "1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n";
        $pdf .= "2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n";
        $pdf .= "3 0 obj<</Type/Page/MediaBox[0 0 612 792]/Parent 2 0 R>>endobj\n";
        $pdf .= "xref\n0 4\n0000000000 65535 f\n0000000009 00000 n\n0000000052 00000 n\n0000000101 00000 n\n";
        $pdf .= "trailer<</Size 4/Root 1 0 R>>\nstartxref\n178\n%%EOF";

        file_put_contents($tempFile, $pdf);

        return $tempFile;
    }

    /**
     * Returns a sample CII XML for testing.
     */
    private function getSampleCiiXml(): string {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
    xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100"
    xmlns:qdt="urn:un:unece:uncefact:data:standard:QualifiedDataType:100"
    xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">
    <rsm:ExchangedDocumentContext>
        <ram:GuidelineSpecifiedDocumentContextParameter>
            <ram:ID>urn:cen.eu:en16931:2017</ram:ID>
        </ram:GuidelineSpecifiedDocumentContextParameter>
    </rsm:ExchangedDocumentContext>
    <rsm:ExchangedDocument>
        <ram:ID>ZF-TEST-001</ram:ID>
        <ram:TypeCode>380</ram:TypeCode>
        <ram:IssueDateTime>
            <udt:DateTimeString format="102">20260122</udt:DateTimeString>
        </ram:IssueDateTime>
    </rsm:ExchangedDocument>
    <rsm:SupplyChainTradeTransaction>
        <ram:ApplicableHeaderTradeAgreement>
            <ram:SellerTradeParty>
                <ram:Name>Test Seller GmbH</ram:Name>
                <ram:SpecifiedTaxRegistration>
                    <ram:ID schemeID="VA">DE123456789</ram:ID>
                </ram:SpecifiedTaxRegistration>
                <ram:PostalTradeAddress>
                    <ram:LineOne>Teststraße 1</ram:LineOne>
                    <ram:PostcodeCode>12345</ram:PostcodeCode>
                    <ram:CityName>Berlin</ram:CityName>
                    <ram:CountryID>DE</ram:CountryID>
                </ram:PostalTradeAddress>
            </ram:SellerTradeParty>
            <ram:BuyerTradeParty>
                <ram:Name>Test Buyer AG</ram:Name>
                <ram:PostalTradeAddress>
                    <ram:LineOne>Kundenweg 2</ram:LineOne>
                    <ram:PostcodeCode>54321</ram:PostcodeCode>
                    <ram:CityName>München</ram:CityName>
                    <ram:CountryID>DE</ram:CountryID>
                </ram:PostalTradeAddress>
            </ram:BuyerTradeParty>
        </ram:ApplicableHeaderTradeAgreement>
        <ram:ApplicableHeaderTradeDelivery/>
        <ram:ApplicableHeaderTradeSettlement>
            <ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode>
            <ram:SpecifiedTradeSettlementHeaderMonetarySummation>
                <ram:LineTotalAmount>100.00</ram:LineTotalAmount>
                <ram:TaxBasisTotalAmount>100.00</ram:TaxBasisTotalAmount>
                <ram:TaxTotalAmount currencyID="EUR">19.00</ram:TaxTotalAmount>
                <ram:GrandTotalAmount>119.00</ram:GrandTotalAmount>
                <ram:DuePayableAmount>119.00</ram:DuePayableAmount>
            </ram:SpecifiedTradeSettlementHeaderMonetarySummation>
        </ram:ApplicableHeaderTradeSettlement>
        <ram:IncludedSupplyChainTradeLineItem>
            <ram:AssociatedDocumentLineDocument>
                <ram:LineID>1</ram:LineID>
            </ram:AssociatedDocumentLineDocument>
            <ram:SpecifiedTradeProduct>
                <ram:Name>Test Artikel</ram:Name>
            </ram:SpecifiedTradeProduct>
            <ram:SpecifiedLineTradeAgreement>
                <ram:NetPriceProductTradePrice>
                    <ram:ChargeAmount>100.00</ram:ChargeAmount>
                </ram:NetPriceProductTradePrice>
            </ram:SpecifiedLineTradeAgreement>
            <ram:SpecifiedLineTradeDelivery>
                <ram:BilledQuantity unitCode="C62">1</ram:BilledQuantity>
            </ram:SpecifiedLineTradeDelivery>
            <ram:SpecifiedLineTradeSettlement>
                <ram:ApplicableTradeTax>
                    <ram:TypeCode>VAT</ram:TypeCode>
                    <ram:CategoryCode>S</ram:CategoryCode>
                    <ram:RateApplicablePercent>19</ram:RateApplicablePercent>
                </ram:ApplicableTradeTax>
                <ram:SpecifiedTradeSettlementLineMonetarySummation>
                    <ram:LineTotalAmount>100.00</ram:LineTotalAmount>
                </ram:SpecifiedTradeSettlementLineMonetarySummation>
            </ram:SpecifiedLineTradeSettlement>
        </ram:IncludedSupplyChainTradeLineItem>
    </rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>
XML;
    }
}
