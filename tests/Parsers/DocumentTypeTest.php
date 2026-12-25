<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DocumentTypeTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use ERechnungToolkit\Builders\{DespatchAdviceBuilder, ERechnungDocumentBuilder, OrderBuilder};
use ERechnungToolkit\Entities\SupportingDocument;
use ERechnungToolkit\Exceptions\{AugmentException, MalformedXmlException};
use ERechnungToolkit\Generators\{DespatchAdviceGenerator, OpenTransOrderGenerator, SupportingDocumentAugmenter};
use ERechnungToolkit\Helper\XmlLoader;
use ERechnungToolkit\Parsers\{BmecatParser, DespatchAdviceParser, ERechnungParser, GaebCostingParser, GaebDaXmlParser, IdsCartParser, OpenTransOrderParser, OrderParser, OrderXParser};
use ERechnungToolkit\Peppol\{BisValidator, DocumentTypeId, ParticipantId, Sbdh};
use ERechnungToolkit\Validators\{CiiSchemaValidator, GaebSchemaValidator, UblSchemaValidator};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;

/**
 * Eine Dokumenttypdeklaration kann Entitäten vereinbaren: der Beleg liest sich
 * dann anders, als er aussieht. Kein Leser nimmt sie an, gleich in welcher Kodierung.
 */
class DocumentTypeTest extends BaseTestCase {
    private const GAEB = '<GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA83/3.3"><Award><DP>83</DP><BoQ><BoQBody><Itemlist><Item RNoPart="1"><Qty>1</Qty><QU>Stk</QU></Item></Itemlist></BoQBody></BoQ></Award></GAEB>';

    private const COSTING = '<GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA50/3.3"><ElementalCosting><ECInfo><Name>Kosten</Name></ECInfo><ECBody/></ElementalCosting></GAEB>';

    private const CART = '<Warenkorb><Order><OrderItem><ArtNo>1</ArtNo><Qty>1</Qty><QU>PCE</QU></OrderItem></Order></Warenkorb>';

    private const CATALOG = '<BMECAT version="1.2"><HEADER><CATALOG><CATALOG_ID>K</CATALOG_ID></CATALOG></HEADER><T_NEW_CATALOG><ARTICLE><SUPPLIER_AID>1</SUPPLIER_AID></ARTICLE></T_NEW_CATALOG></BMECAT>';

    /** @return array<string, array{callable(string): mixed, string, class-string<\Throwable>}> */
    public static function readers(): array {
        $invoice = ERechnungDocumentBuilder::create('R-1')->withSeller('Verkäufer GmbH', 'DE123456789')->withBuyer('Käufer AG')->addLine('Ware', 1.0, 10.0)->build();
        $order = OrderBuilder::create('B-1')->withBuyer('Käufer AG')->withSeller('Verkäufer GmbH')->addLine('Ware', 1.0, 10.0)->build();
        $advice = DespatchAdviceBuilder::create('L-1')->withSupplier('Verkäufer GmbH')->withCustomer('Käufer AG')->addLine('Ware', 1.0)->build();
        $ubl = $invoice->toUblXml();

        return [
            'Rechnung UBL' => [static fn (string $xml) => (new ERechnungParser)->parse($xml), $ubl, MalformedXmlException::class],
            'Rechnung CII' => [static fn (string $xml) => (new ERechnungParser)->parse($xml), $invoice->toCiiXml(), MalformedXmlException::class],
            'Bestellung UBL' => [static fn (string $xml) => (new OrderParser)->parse($xml), $order->toXml(), MalformedXmlException::class],
            'Order-X' => [static fn (string $xml) => (new OrderXParser)->parse($xml), $order->toOrderXXml(), MalformedXmlException::class],
            'openTRANS' => [static fn (string $xml) => (new OpenTransOrderParser)->parse($xml), (new OpenTransOrderGenerator)->generateOrder($order), MalformedXmlException::class],
            'Lieferavis' => [static fn (string $xml) => (new DespatchAdviceParser)->parse($xml), (new DespatchAdviceGenerator)->generateUbl($advice), MalformedXmlException::class],
            'BMEcat' => [static fn (string $xml) => (new BmecatParser)->parse($xml), self::CATALOG, MalformedXmlException::class],
            'IDS-Warenkorb' => [static fn (string $xml) => (new IdsCartParser)->parse($xml), self::CART, RuntimeException::class],
            'GAEB' => [static fn (string $xml) => (new GaebDaXmlParser)->parse($xml), self::GAEB, InvalidArgumentException::class],
            'GAEB-Kosten' => [static fn (string $xml) => (new GaebCostingParser)->parse($xml), self::COSTING, InvalidArgumentException::class],
            'Dokumentkennung' => [static fn (string $xml) => DocumentTypeId::fromUbl($xml), $ubl, InvalidArgumentException::class],
            'SBDH' => [static fn (string $xml) => Sbdh::parse($xml), Sbdh::forUbl($ubl, ParticipantId::parse('9930:de123456789'), ParticipantId::parse('0204:991-1234512345-06'), 'DE')->envelope($ubl), InvalidArgumentException::class],
            'Unterlagen ergänzen' => [static fn (string $xml) => (new SupportingDocumentAugmenter)->augment($xml, [SupportingDocument::embedded('A-1', '%PDF-1.4', 'application/pdf', 'aufmass.pdf')]), $ubl, AugmentException::class],
        ];
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('readers')]
    public function test_readers_refuse_a_document_type_in_any_encoding(callable $read, string $xml, string $exception): void {
        $read($xml);

        $forged = $this->withDoctype($xml, '[<!ENTITY betrag "9999.00">]');
        foreach (['UTF-8' => $forged, 'UTF-16' => $this->utf16($forged)] as $encoding => $source) {
            try {
                $read($source);
                $this->fail("DOCTYPE in {$encoding} wurde gelesen");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($exception, $e, $encoding . ': ' . $e::class . ' ' . $e->getMessage());
                $this->assertStringNotContainsString('9999', $e->getMessage());
            }
        }
    }

    /**
     * Ein Verweis auf eine fremde DTD wird ebenso wenig gelesen - außer bei BMEcat 1.2, das so spezifiziert ist.
     *
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('readers')]
    public function test_only_bmecat_may_point_to_its_dtd(callable $read, string $xml, string $exception): void {
        $source = $this->withDoctype($xml, 'SYSTEM "bmecat_new_catalog.dtd"');
        if (str_starts_with($xml, '<BMECAT')) {
            $this->assertCount(1, $read($source)->getArticles());

            return;
        }

        $this->expectException($exception);
        $read($source);
    }

    /** Als Text darf „<!DOCTYPE“ vorkommen, etwa HTML in einer Bemerkung. */
    public function test_doctype_as_text_is_no_declaration(): void {
        $ubl = self::readers()['Rechnung UBL'][1];
        $xml = (string) preg_replace('~(<cbc:IssueDate>.*?</cbc:InvoiceTypeCode>)~s', '$1<cbc:Note><![CDATA[<!DOCTYPE html><p>Danke</p>]]></cbc:Note>', $ubl);

        $this->assertSame(['<!DOCTYPE html><p>Danke</p>'], (new ERechnungParser)->parse($xml)->getNotes());
    }

    public function test_validators_report_the_document_type(): void {
        $sources = self::readers();
        $ubl = $this->withDoctype($sources['Rechnung UBL'][1], '[<!ENTITY a "b">]');
        $gaeb = $this->withDoctype(self::GAEB, '[<!ENTITY a "b">]');

        $this->assertSame(['XML mit Dokumenttypdeklaration (DOCTYPE) wird nicht geprüft.'], (new UblSchemaValidator)->validate($ubl));
        $this->assertSame(['XML mit Dokumenttypdeklaration (DOCTYPE) wird nicht geprüft.'], (new CiiSchemaValidator)->validate($this->withDoctype($sources['Rechnung CII'][1], '[<!ENTITY a "b">]')));
        $this->assertNull((new GaebSchemaValidator)->detect($gaeb));
        $this->assertNotNull((new GaebSchemaValidator)->detect(self::GAEB));
        $this->assertSame(['XML mit Dokumenttypdeklaration (DOCTYPE) wird nicht geprüft.'], (new GaebSchemaValidator)->validateAs($gaeb, '83'));
        $result = (new BisValidator)->validate($ubl);
        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('DOCTYPE', $result->getErrors()[0]->getText());
    }

    /** Der Grund ist die Deklaration, auch wenn libxml schon am Laden scheitert - bei vielen Entitäten je nach Fassung. */
    public function test_the_document_type_is_named_even_if_loading_fails(): void {
        $declaration = '<?xml version="1.0" encoding="UTF-8"?><!-- Export --><!DOCTYPE a SYSTEM "a.dtd" [<!ENTITY e "' . str_repeat('9', 20_000) . '">]>';
        $many = $declaration . '<a>' . str_repeat('<b>&e;</b>', 1_000) . '</a>';
        $broken = $declaration . '<a>&e;';
        foreach ([$many, $broken, $this->utf16($many), $this->utf16($broken)] as $xml) {
            foreach ([false, true] as $externalDtdAllowed) {
                $this->assertSame(MalformedXmlException::DOCUMENT_TYPE, $this->loadingError($xml, $externalDtdAllowed)->getCode());
                $this->assertStringNotContainsString('9999', $this->loadingError($xml, $externalDtdAllowed)->getMessage());
            }
        }

        $external = '<!DOCTYPE a SYSTEM "a.dtd"><a>';
        $this->assertSame(MalformedXmlException::DOCUMENT_TYPE, $this->loadingError($external)->getCode());
        $this->assertStringStartsWith('Failed to parse XML: ', $this->loadingError($external, true)->getMessage());
        $this->assertStringStartsWith('Failed to parse XML: ', $this->loadingError('<!-- <!DOCTYPE a> --><a>')->getMessage());
    }

    public function test_empty_input_is_malformed_xml(): void {
        $this->expectException(MalformedXmlException::class);
        (new ERechnungParser)->parse('');
    }

    /** Der Leser lässt die Fehlerbehandlung von libxml so zurück, wie er sie vorfand. */
    public function test_loader_restores_the_libxml_state(): void {
        $before = libxml_use_internal_errors(false);
        try {
            XmlLoader::load('<a>');
            $this->fail('kein XML');
        } catch (MalformedXmlException $e) {
            $this->assertNotSame(MalformedXmlException::DOCUMENT_TYPE, $e->getCode());
        } finally {
            $this->assertFalse(libxml_use_internal_errors($before));
        }
        $this->assertSame([], libxml_get_errors());
    }

    private function loadingError(string $xml, bool $externalDtdAllowed = false): MalformedXmlException {
        try {
            XmlLoader::load($xml, externalDtdAllowed: $externalDtdAllowed);
        } catch (MalformedXmlException $e) {
            return $e;
        }
        $this->fail('Das Dokument wurde gelesen.');
    }

    private function withDoctype(string $xml, string $declaration): string {
        $body = (string) preg_replace('~^<\?xml[^>]*\?>\s*~', '', $xml);
        $root = substr($body, 1, strcspn($body, " \n>", 1));

        return '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE ' . $root . ' ' . $declaration . '>' . $body;
    }

    private function utf16(string $xml): string {
        return "\xFF\xFE" . mb_convert_encoding(str_replace('encoding="UTF-8"', 'encoding="UTF-16"', $xml), 'UTF-16LE', 'UTF-8');
    }
}
