<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : UnknownCodesTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\Helper\FileSystem\File;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Builders\{DespatchAdviceBuilder, ERechnungDocumentBuilder, OrderBuilder};
use ERechnungToolkit\Entities\{AllowanceCharge, Document, InvoiceLine, OrderResponse, OrderResponseLine, Party, PaymentTerms, TaxSubtotal};
use ERechnungToolkit\Enums\{TaxCategory, UnitCode};
use ERechnungToolkit\Exceptions\UnsupportedCodeException;
use ERechnungToolkit\Generators\{DespatchAdviceGenerator, InvoiceHtmlGenerator, OpenTransDispatchNotificationGenerator, OpenTransOrderGenerator, OpenTransOrderResponseGenerator, UglGenerator};
use ERechnungToolkit\Parsers\{BmecatParser, DatanormParser, DespatchAdviceParser, ERechnungParser, IdsCartParser, OpenTransDispatchNotificationParser, OpenTransOrderParser, OpenTransOrderResponseParser, OrderParser, OrderXParser, UglParser};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Mengen, Einheiten, Steuerkategorien und Währungen, die das Toolkit nicht kennt:
 * sie bleiben erhalten oder werden gemeldet, nie still durch Stück, S oder EUR ersetzt.
 */
class UnknownCodesTest extends BaseTestCase {
    /** @return array<string, array{string}> */
    public static function syntaxes(): array {
        return ['UBL' => ['ubl'], 'CII' => ['cii']];
    }

    /** @return array<string, array{float, string}> */
    public static function quantities(): array {
        return [
            'ganze Zahl' => [1.0, '1.00'],
            'zwei Stellen' => [2.5, '2.50'],
            'drei Stellen' => [0.125, '0.125'],
            'Zählerstand' => [1234.5678, '1234.5678'],
            'Binärrauschen' => [0.1 + 0.2, '0.30'],
            'Storno' => [-0.125, '-0.125'],
        ];
    }

    #[DataProvider('quantities')]
    public function test_quantities_keep_their_decimals(float $quantity, string $expected): void {
        $document = $this->invoice(fn (ERechnungDocumentBuilder $b) => $b->addLine('Ware', $quantity, 10.0, 8.875, 'KWT'));

        $ubl = $document->toUblXml();
        $this->assertMatchesRegularExpression('~<cbc:InvoicedQuantity [^>]*unitCode="KWT">' . preg_quote($expected, '~') . '<~', $ubl);
        $this->assertMatchesRegularExpression('~<cbc:Percent[^>]*>8\.875<~', $ubl);
        $cii = $document->toCiiXml();
        $this->assertMatchesRegularExpression('~<ram:BilledQuantity unitCode="KWT">' . preg_quote($expected, '~') . '<~', $cii);
        $this->assertMatchesRegularExpression('~<ram:RateApplicablePercent>8\.875<~', $cii);
        foreach ([$ubl, $cii] as $xml) {
            $this->assertEqualsWithDelta($quantity, (new ERechnungParser)->parse($xml)->getLines()[0]->getQuantity(), 1e-12);
        }
    }

    #[DataProvider('syntaxes')]
    public function test_unknown_unit_code_survives_reading_and_writing(string $syntax): void {
        $xml = $this->xml($syntax, 'unitCode="C62"', 'unitCode="KWT"');
        $parser = new ERechnungParser;
        $document = $parser->parse($xml);
        $line = $document->getLines()[0];

        $this->assertSame('KWT', $line->getUnitCodeValue());
        $this->assertSame('KWT', $line->getUnitLabel());
        $this->assertSame('KWT', $line->getUnitAbbreviation());
        $this->assertSame(UnitCode::PIECE, $line->getUnitCode());
        $this->assertSame([], $parser->getNotices());
        $this->assertStringContainsString('unitCode="KWT"', $document->toUblXml());
        $this->assertStringContainsString('unitCode="KWT"', $document->toCiiXml());
    }

    #[DataProvider('syntaxes')]
    public function test_text_instead_of_a_unit_code_is_reported(string $syntax): void {
        $cases = [
            'unitCode="kg"' => ['KGM', 'als KGM gelesen'],
            'unitCode="ST"' => ['C62', 'als C62 gelesen'],
            'unitCode="Fass &amp; Deckel"' => ['Fass & Deckel', 'unverändert übernommen'],
            '' => ['C62', 'Mengeneinheit fehlt'],
        ];
        foreach ($cases as $attribute => [$code, $notice]) {
            $parser = new ERechnungParser;
            $document = $parser->parse($this->xml($syntax, 'unitCode="C62"', $attribute));

            $this->assertSame($code, $document->getLines()[0]->getUnitCodeValue());
            $this->assertCount(1, $parser->getNotices());
            $this->assertStringContainsString($notice, $parser->getNotices()[0]);
            $this->assertStringNotContainsString('Fass', $parser->getNotices()[0]);
            $this->assertSame($code, (new ERechnungParser)->parse($document->toUblXml())->getLines()[0]->getUnitCodeValue());
        }
    }

    #[DataProvider('syntaxes')]
    public function test_quantity_that_is_not_a_plain_number(string $syntax): void {
        $parser = new ERechnungParser;
        $this->assertSame(1.5, $parser->parse($this->xml($syntax, '>7.00</', '>1,5</'))->getLines()[0]->getQuantity());
        $this->assertSame([], $parser->getNotices());

        $this->assertSame(0.0, $parser->parse($this->xml($syntax, '>7.00</', '>sieben</'))->getLines()[0]->getQuantity());
        $this->assertSame(['Position 1: Menge ist keine Zahl, als 0 gelesen.'], $parser->getNotices());
    }

    /** Verpackungen nach Rec 21 weist BR-CL-23 ohne vorangestelltes X ab. */
    public function test_packaging_units_are_written_with_their_prefix(): void {
        $document = $this->invoice(fn (ERechnungDocumentBuilder $b) => $b->addLine('Ware', 1.0, 10.0, 19.0, UnitCode::PACKAGE));

        foreach ([$document->toUblXml(), $document->toCiiXml()] as $xml) {
            $this->assertStringContainsString('unitCode="XPK"', $xml);
            $line = (new ERechnungParser)->parse($xml)->getLines()[0];
            $this->assertSame(UnitCode::PACKAGE, $line->getUnitCode());
            $this->assertSame('Paket', $line->getUnitLabel());
        }
    }

    /** Ein gültiger Code nach Rec 20 darf nicht als deutsche Abkürzung gelesen werden. */
    public function test_text_aliases_never_shadow_a_valid_code(): void {
        $rules = File::read(dirname(__DIR__, 2) . '/data/kosit/resources/ubl/2.1/xsl/EN16931-UBL-validation.xsl');
        $codes = [];
        preg_match_all('~ (?:[A-Z0-9]{2,3} ){50,}~', $rules, $lists);
        foreach ($lists[0] as $list) {
            $list = explode(' ', trim($list));
            if (in_array('KGM', $list, true)) {
                $codes = [...$codes, ...$list];
            }
        }
        $this->assertGreaterThan(2000, count(array_unique($codes)));

        foreach (array_unique($codes) as $code) {
            $this->assertSame($code, UnitCode::normalizeCode($code));
        }
        foreach (UnitCode::cases() as $case) {
            $this->assertContains(UnitCode::toRec20($case->value), $codes, $case->name);
        }
    }

    public function test_builder_accepts_codes_and_rejects_free_text(): void {
        $builder = fn (string $unit): Document => $this->invoice(fn (ERechnungDocumentBuilder $b) => $b->addLine('Ware', 1.0, 10.0, 19.0, $unit));

        $this->assertSame('KWT', $builder('KWT')->getLines()[0]->getUnitCodeValue());
        $this->assertSame('HUR', $builder('Std.')->getLines()[0]->getUnitCodeValue());

        $this->expectException(InvalidArgumentException::class);
        $builder('Fass');
    }

    #[DataProvider('syntaxes')]
    public function test_unknown_tax_category_is_kept_and_reported(string $syntax): void {
        $xml = (string) preg_replace('~(<cbc:ID[^>]*>|<ram:CategoryCode>)S(</)~', '$1QQ$2', $this->xml($syntax));
        $parser = new ERechnungParser;
        $document = $parser->parse($xml);

        $this->assertSame('QQ', $document->getLines()[0]->getTaxCategoryCode());
        $this->assertSame(TaxCategory::STANDARD, $document->getLines()[0]->getTaxCategory());
        $this->assertSame('QQ', $document->getTaxTotal()?->getSubtotals()[0]->getCategoryCode());
        $this->assertCount(2, $parser->getNotices());
        $this->assertStringContainsString('Position 1: Steuerkategorie', implode("\n", $parser->getNotices()));
        foreach ([$document->toUblXml(), $document->toCiiXml()] as $written) {
            $this->assertStringContainsString('>QQ<', $written);
            $this->assertDoesNotMatchRegularExpression('~(<cbc:ID[^>]*>|<ram:CategoryCode>)S<~', $written);
        }
    }

    #[DataProvider('syntaxes')]
    public function test_missing_tax_category_is_reported(string $syntax): void {
        $xml = (string) preg_replace('~<cbc:ID[^>]*>S</cbc:ID>|<ram:CategoryCode>S</ram:CategoryCode>~', '', $this->xml($syntax));
        $parser = new ERechnungParser;

        $this->assertSame('S', $parser->parse($xml)->getLines()[0]->getTaxCategoryCode());
        $this->assertStringContainsString('Position 1: Steuerkategorie fehlt', implode("\n", $parser->getNotices()));
    }

    /** Split Payment (Italien) steht in der Codeliste von EN 16931 und ist kein unbekannter Code. */
    public function test_split_payment_is_a_known_category(): void {
        $xml = (string) preg_replace('~(<cbc:ID[^>]*>)S(</)~', '$1B$2', $this->xml('ubl'));
        $parser = new ERechnungParser;

        $this->assertSame(TaxCategory::SPLIT_PAYMENT, $parser->parse($xml)->getLines()[0]->getTaxCategory());
        $this->assertSame([], $parser->getNotices());
    }

    public function test_zugferd1_categories_are_translated(): void {
        $xml = File::read(dirname(__DIR__) . '/resources/zugferd_1p0_comfort_einfach.xml');
        foreach (['IC' => 'K', 'AA' => 'S', 'H' => 'S'] as $old => $code) {
            $parser = new ERechnungParser;
            $document = $parser->parse((string) preg_replace('~(<ram:CategoryCode>)S(</)~', '${1}' . $old . '$2', $xml));

            $this->assertSame($code, $document->getLines()[0]->getTaxCategoryCode());
            $this->assertStringContainsString("als {$code} gelesen", implode("\n", $parser->getNotices()));
        }
    }

    /** Die Aufschlüsselung trennt nach Code; ein unbekannter fällt nicht in den Regelsatz. */
    public function test_totals_group_by_the_code(): void {
        $euro = CurrencyCode::Euro;
        $document = $this->invoice(fn (ERechnungDocumentBuilder $b) => $b->addLine('Ware', 1.0, 100.0));
        $document->addLine(new InvoiceLine('2', 1.0, 'C62', Money::of('50', $euro), 'Ware', Money::of('50', $euro), 'QQ', 19.0));
        $document->addAllowanceCharge(new AllowanceCharge(false, Money::of('10', $euro), taxCategory: 'QQ', taxPercent: 19.0));
        $document->recalculateTotals();

        $this->assertSame(
            ['S' => '100.00', 'QQ' => '40.00'],
            array_combine(
                array_map(static fn (TaxSubtotal $t): string => $t->getCategoryCode(), $document->getTaxTotal()?->getSubtotals() ?? []),
                array_map(static fn (TaxSubtotal $t): string => $t->getTaxableAmount()->getAmount(), $document->getTaxTotal()?->getSubtotals() ?? [])
            )
        );
    }

    #[DataProvider('syntaxes')]
    public function test_unknown_currency_is_refused(string $syntax): void {
        foreach (['XYZ' => 'XYZ', 'Kuna oder so' => 'No valid currency code'] as $code => $message) {
            try {
                (new ERechnungParser)->parse($this->xml($syntax, '~(CurrencyCode[^>]*>)EUR~', '${1}' . $code));
                $this->fail("{$code} wurde gelesen");
            } catch (UnsupportedCodeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertStringNotContainsStringIgnoringCase('kuna', $e->getMessage());
            }
        }
    }

    #[DataProvider('syntaxes')]
    public function test_currency_spelling_and_missing_currency(string $syntax): void {
        $parser = new ERechnungParser;
        $dollar = str_replace('currencyID="EUR"', 'currencyID="USD"', $this->xml($syntax, '~(CurrencyCode[^>]*>)EUR~', '${1}usd'));
        $this->assertSame(CurrencyCode::USDollar, $parser->parse($dollar)->getCurrency());
        $this->assertSame([], $parser->getNotices());

        $missing = (string) preg_replace('~<(cbc:Document|ram:Invoice)CurrencyCode[^>]*>EUR</[^>]*>~', '', $this->xml($syntax));
        foreach (['USD' => str_replace('currencyID="EUR"', 'currencyID="USD"', $missing), 'EUR' => str_replace(' currencyID="EUR"', '', $missing)] as $code => $xml) {
            $parser = new ERechnungParser;
            $this->assertSame($code, $parser->parse($xml)->getCurrency()->value);
            $this->assertStringContainsString("als {$code} gelesen", implode("\n", $parser->getNotices()));
        }
    }

    public function test_orders_and_despatch_advice_keep_units_and_quantities(): void {
        $order = OrderBuilder::create('B-1')->withBuyer('Käufer AG')->withSeller('Verkäufer GmbH')
            ->addLine('Ware', 0.125, 10.0, 'KWT', null, 19.0, TaxCategory::STANDARD)->build();
        $advice = DespatchAdviceBuilder::create('L-1')->withSupplier('Verkäufer GmbH')->withCustomer('Käufer AG')
            ->addLine('Ware', 0.12345, 'KWT')->build();
        $response = new OrderResponse('B-1', new \DateTimeImmutable('2026-12-25'), new Party('Käufer AG'), new Party('Verkäufer GmbH'));
        $response->addLine(new OrderResponseLine('1', 0.12345, 'M&M'));

        foreach ([
            (new OrderParser)->parse($order->toXml())->getLines()[0],
            (new OrderXParser)->parse($order->toOrderXXml())->getLines()[0],
            (new OpenTransOrderParser)->parse((new OpenTransOrderGenerator)->generateOrder($order))->getLines()[0],
            (new UglParser)->parse((new UglGenerator)->generateOrder($order))->getLines()[0],
        ] as $line) {
            $this->assertSame('KWT', $line->getUnitCodeValue());
            $this->assertSame(0.125, $line->getQuantity());
        }
        foreach ([
            (new DespatchAdviceParser)->parse((new DespatchAdviceGenerator)->generateUbl($advice))->getLines()[0],
            (new OpenTransDispatchNotificationParser)->parse((new OpenTransDispatchNotificationGenerator)->generate($advice))->getLines()[0],
        ] as $line) {
            $this->assertSame('KWT', $line->getUnitCodeValue());
            $this->assertSame(0.12345, $line->getDeliveredQuantity());
        }
        // Freitext wird als Text geschrieben, nicht als Markup.
        $line = (new OpenTransOrderResponseParser)->parse((new OpenTransOrderResponseGenerator)->generate($response))->getLines()[0];
        $this->assertSame('M&M', $line->getUnitCodeValue());
        $this->assertSame(0.12345, $line->getQuantity());
    }

    public function test_order_readers_report_and_refuse_alike(): void {
        $order = OrderBuilder::create('B-1')->withBuyer('Käufer AG')->withSeller('Verkäufer GmbH')->addLine('Ware', 7.0, 10.0)->build();
        $sources = [
            [new OrderParser, $order->toXml()],
            [new OrderXParser, $order->toOrderXXml()],
            [new OpenTransOrderParser, (new OpenTransOrderGenerator)->generateOrder($order)],
        ];
        foreach ($sources as [$parser, $xml]) {
            $line = $parser->parse(str_replace(['unitCode="C62"', '>C62<'], ['unitCode="Fass"', '>Fass<'], $xml))->getLines()[0];
            $this->assertSame('Fass', $line->getUnitCodeValue());
            $this->assertCount(1, $parser->getNotices());
            $parser->parse($xml);
            $this->assertSame([], $parser->getNotices());

            try {
                $parser->parse(str_replace('>EUR<', '>XYZ<', $xml));
                $this->fail($parser::class);
            } catch (UnsupportedCodeException $e) {
                $this->assertStringContainsString('XYZ', $e->getMessage());
            }
        }
    }

    public function test_ugl_reads_blank_currency_as_euro_and_refuses_unknown(): void {
        $order = OrderBuilder::create('B-1')->withBuyer('Käufer AG')->withSeller('Verkäufer GmbH')->addLine('Ware', 7.0, 10.0)->build();
        $ugl = (new UglGenerator)->generateOrder($order);

        $parser = new UglParser;
        $this->assertSame(CurrencyCode::Euro, $parser->parse(substr_replace($ugl, '   ', 113, 3))->getCurrency());
        $this->assertSame([], $parser->getNotices());

        $this->expectException(UnsupportedCodeException::class);
        $parser->parse(substr_replace($ugl, 'XYZ', 113, 3));
    }

    /** Kataloge und Warenkorb führen eine Warnliste; dort steht die Ersatzwährung. */
    public function test_catalog_readers_warn_about_unknown_currencies(): void {
        $header = 'V ' . '160826' . str_pad('Testkatalog', 40) . str_pad('', 40) . str_pad('', 35) . '04';
        $this->assertSame([], (new DatanormParser)->parse($header . "EUR\r\n", 'UTF-8')->getWarnings());
        $this->assertCount(1, (new DatanormParser)->parse($header . "DM \r\n", 'UTF-8')->getWarnings());

        $cart = '<Warenkorb><Order><OrderInfo><Cur>%s</Cur></OrderInfo><OrderItem><ArtNo>1</ArtNo><Qty>1</Qty><QU>PCE</QU></OrderItem></Order></Warenkorb>';
        $this->assertSame([], (new IdsCartParser)->parse(sprintf($cart, 'eur'))->getWarnings());
        $this->assertCount(1, (new IdsCartParser)->parse(sprintf($cart, 'XYZ'))->getWarnings());

        $bmecat = '<BMECAT version="1.2"><HEADER><CATALOG><LANGUAGE>deu</LANGUAGE><CATALOG_ID>K</CATALOG_ID><CATALOG_VERSION>1</CATALOG_VERSION></CATALOG></HEADER>'
            . '<T_NEW_CATALOG><ARTICLE><SUPPLIER_AID>1</SUPPLIER_AID><ARTICLE_DETAILS><DESCRIPTION_SHORT>Ware</DESCRIPTION_SHORT></ARTICLE_DETAILS>'
            . '<ARTICLE_PRICE_DETAILS><ARTICLE_PRICE price_type="net_list"><PRICE_AMOUNT>1</PRICE_AMOUNT><PRICE_CURRENCY>%s</PRICE_CURRENCY></ARTICLE_PRICE></ARTICLE_PRICE_DETAILS></ARTICLE></T_NEW_CATALOG></BMECAT>';
        $this->assertSame([], (new BmecatParser)->parse(sprintf($bmecat, 'EUR'))->getWarnings());
        $this->assertCount(1, (new BmecatParser)->parse(sprintf($bmecat, 'XYZ'))->getWarnings());
    }

    public function test_html_view_shows_quantity_rate_and_unit_as_given(): void {
        $html = (new InvoiceHtmlGenerator)->generate($this->invoice(
            fn (ERechnungDocumentBuilder $b) => $b->addLine('Strom', 1234.567, 0.0456, 5.5, UnitCode::KILOWATT_HOUR)->addLine('Leistung', 2.5, 10.0, 5.5, 'KWT')
        ));

        $this->assertStringContainsString('1.234,567 kWh', $html);
        $this->assertStringContainsString('2,5 KWT', $html);
        $this->assertStringContainsString('(5,5%)', $html);
    }

    public function test_skonto_text_names_the_agreed_rate(): void {
        $this->assertStringContainsString('2,25% Skonto', (string) PaymentTerms::withSkonto(10, 2.25)->getNote());
        $this->assertStringContainsString('2,0% Skonto', (string) PaymentTerms::withSkonto(10, 2.0)->getNote());
    }

    /** Rechnung über 7 Stück; $search als Text oder als Muster (~...~) genau einmal ersetzt. */
    private function xml(string $syntax, ?string $search = null, string $replace = ''): string {
        $document = $this->invoice(fn (ERechnungDocumentBuilder $b) => $b->addLine('Ware', 7.0, 10.0));
        $xml = $syntax === 'cii' ? $document->toCiiXml() : $document->toUblXml();
        if ($search === null) {
            return $xml;
        }
        $changed = (string) preg_replace($search[0] === '~' ? $search : '~' . preg_quote($search, '~') . '~', $replace, $xml, 1, $count);
        $this->assertSame(1, $count, "{$search} fehlt im Beleg");

        return $changed;
    }

    /** @param callable(ERechnungDocumentBuilder): ERechnungDocumentBuilder $lines */
    private function invoice(callable $lines): Document {
        return $lines(ERechnungDocumentBuilder::create('R-1')->withSeller('Verkäufer GmbH', 'DE123456789')->withBuyer('Käufer AG'))->build();
    }
}
