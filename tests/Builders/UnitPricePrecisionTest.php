<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : UnitPricePrecisionTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Builders;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Builders\{ERechnungDocumentBuilder, OrderBuilder};
use ERechnungToolkit\Entities\{AllowanceCharge, Document, InvoiceLine, Order, OrderLine};
use ERechnungToolkit\Generators\{InvoiceHtmlGenerator, OpenTransOrderGenerator, UglGenerator};
use ERechnungToolkit\Parsers\{ERechnungParser, OpenTransOrderParser, OrderParser, OrderXParser, UglParser};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Der Einzelpreis (BT-146) trägt mehr als zwei Nachkommastellen, gerundet wird
 * erst der Positionsbetrag (BT-131). Erwartungswerte von Hand gerechnet.
 */
class UnitPricePrecisionTest extends BaseTestCase {
    /** @return array<string, array{float, string|float, ?float, string, string}> */
    public static function prices(): array {
        return [
            'Kraftstoff' => [40.0, 1.659, null, '1.659', '66.36'],
            'Arbeitspreis je kWh' => [1234.567, 0.0456, null, '0.0456', '56.30'],
            'Hälfte wird aufgerundet' => [3.0, 0.335, null, '0.335', '1.01'],
            'Preis unter einem Cent' => [1000.0, 0.004, null, '0.004', '4.00'],
            'als Zeichenkette' => [40.0, '1.659', null, '1.659', '66.36'],
            'deutsche Schreibweise' => [40.0, '1,659', null, '1.659', '66.36'],
            'nachlaufende Nullen zählen nicht' => [2.0, '12.5000', null, '12.50', '25.00'],
            'aus Brutto zurückgerechnet' => [100.0, 9.99 / 1.19, null, '8.39495798319328', '839.50'],
            'Float an der Rundungsgrenze' => [1.0, 1234567.005, null, '1234567.005', '1234567.01'],
            'Gutschriftsmenge' => [-3.0, 0.335, null, '0.335', '-1.01'],
            'zwei Stellen wie bisher' => [10.0, 150.0, null, '150.00', '1500.00'],
            'je 100 Stück' => [250.0, 4.56, 100.0, '4.56', '11.40'],
            'je 1000 mit Rundung' => [333.0, 12.345, 1000.0, '12.345', '4.11'],
        ];
    }

    #[DataProvider('prices')]
    public function test_builder_rounds_only_the_line_amount(float $quantity, string|float $price, ?float $base, string $expectedPrice, string $expectedNet): void {
        $document = $this->invoice($quantity, $price, $base);
        $line = $document->getLines()[0];

        $this->assertSame($expectedPrice, $line->getUnitPrice()->getAmount());
        $this->assertSame($expectedNet, $line->getNetAmount()->getAmount());
        $this->assertSame($expectedNet, $document->getNetAmount()->getAmount());

        $ubl = $document->toUblXml();
        $this->assertSame($expectedPrice, $this->element($ubl, 'cbc:PriceAmount'));
        $this->assertSame($expectedNet, $this->element($ubl, 'cbc:LineExtensionAmount'));
        $cii = $document->toCiiXml();
        $this->assertSame($expectedPrice, $this->element($cii, 'ram:ChargeAmount'));
        $this->assertSame($expectedNet, $this->element($cii, 'ram:LineTotalAmount'));
    }

    #[DataProvider('prices')]
    public function test_price_and_base_quantity_survive_reading(float $quantity, string|float $price, ?float $base, string $expectedPrice, string $expectedNet): void {
        $document = $this->invoice($quantity, $price, $base);

        foreach ([$document->toUblXml(), $document->toCiiXml()] as $xml) {
            $parser = new ERechnungParser;
            $line = $parser->parse($xml)->getLines()[0];

            $this->assertSame($expectedPrice, $line->getUnitPrice()->getAmount());
            $this->assertSame($expectedNet, $line->getNetAmount()->getAmount());
            $this->assertSame($base, $line->getBaseQuantity());
            $this->assertSame([], $parser->getNotices());
        }
    }

    #[DataProvider('prices')]
    public function test_order_uses_the_same_arithmetic(float $quantity, string|float $price, ?float $base, string $expectedPrice, string $expectedNet): void {
        $order = $this->order($quantity, $price, $base);

        foreach ([
            $order,
            (new OrderParser)->parse($order->toXml()),
            (new OrderXParser)->parse($order->toOrderXXml()),
            (new OpenTransOrderParser)->parse((new OpenTransOrderGenerator)->generateOrder($order)),
        ] as $read) {
            $line = $read->getLines()[0];
            $this->assertSame($expectedPrice, $line->getUnitPrice()->getAmount());
            $this->assertSame($expectedNet, $line->getNetAmount()->getAmount());
            $this->assertSame($base, $line->getBaseQuantity());
        }
    }

    /** Ohne PRICE_LINE_AMOUNT rechnet der Leser selbst - nach derselben Regel. */
    public function test_open_trans_line_without_amount_is_calculated_from_the_exact_price(): void {
        $xml = (new OpenTransOrderGenerator)->generateOrder($this->order(250.0, 4.565, 100.0));
        $xml = (string) preg_replace('~<PRICE_LINE_AMOUNT>.*?</PRICE_LINE_AMOUNT>~', '', $xml);

        $this->assertSame('11.41', (new OpenTransOrderParser)->parse($xml)->getLines()[0]->getNetAmount()->getAmount());
    }

    public function test_static_constructors_share_the_rule(): void {
        $price = Money::of('0.0349', CurrencyCode::Euro, 4);

        $this->assertSame('34.90', InvoiceLine::create('1', 'Strom', 1000.0, $price)->getNetAmount()->getAmount());
        $this->assertSame('0.10', InvoiceLine::create('1', 'Strom', 3.0, $price)->getNetAmount()->getAmount());
        $this->assertSame('0.0349', InvoiceLine::create('1', 'Strom', 3.0, $price)->getUnitPrice()->getAmount());
        $this->assertSame('0.10', OrderLine::create('1', 'Strom', 3.0, $price)->getNetAmount()->getAmount());
        $this->assertSame('0.35', InvoiceLine::create('1', 'Schraube', 10.0, Money::of('3.49', CurrencyCode::Euro), baseQuantity: 100.0)->getNetAmount()->getAmount());
    }

    /** Beträge führen nie mehr Stellen als die Währung, gleich wie sie ankommen (BR-DEC). */
    public function test_amounts_are_kept_in_currency_decimals(): void {
        $fine = Money::of('10.0049', CurrencyCode::Euro, 4);
        $line = InvoiceLine::create('1', 'Ware', 1.0, Money::of('100', CurrencyCode::Euro));
        $line->addAllowanceCharge(AllowanceCharge::discount($fine));
        $document = $this->baseInvoice()->addInvoiceLine($line)->build();
        $document->addAllowanceCharge(AllowanceCharge::percentageDiscount($fine, 50.0));
        $document->addAllowanceCharge(AllowanceCharge::shipping($fine));

        $this->assertSame('10.00', $line->getTotalAllowances()->getAmount());
        $this->assertSame('105.00', $document->getNetAmount()->getAmount());
        $this->assertStringNotContainsString('10.0049', $document->toUblXml() . $document->toCiiXml());
    }

    public function test_discounts_given_as_float_are_rounded_like_the_decimal_value(): void {
        $document = $this->baseInvoice()->addLine('Ware', 1.0, 2000000.0)->addDiscount(1234567.005)->build();

        $this->assertSame('1234567.01', $document->getAllowanceCharges()[0]->getAmount()->getAmount());
    }

    public function test_base_quantity_must_be_positive(): void {
        $this->expectException(InvalidArgumentException::class);

        $this->invoice(1.0, 10.0, 0.0);
    }

    public function test_unusable_base_quantity_is_read_with_a_notice(): void {
        $xml = str_replace('>100.00</cbc:BaseQuantity>', '>0</cbc:BaseQuantity>', $this->invoice(250.0, 4.56, 100.0)->toUblXml());
        $parser = new ERechnungParser;

        $this->assertNull($parser->parse($xml)->getLines()[0]->getBaseQuantity());
        $this->assertCount(1, $parser->getNotices());
        $this->assertStringContainsString('Position 1', $parser->getNotices()[0]);
    }

    /** Das UGL-Preisfeld hat zwei Nachkommastellen; feinere Preise gehen über die Preiseinheit. */
    public function test_ugl_carries_fine_prices_by_the_price_unit(): void {
        $expected = [
            '120.00' => ['00000012000', '0', null],
            '1.659' => ['00000001659', '1', 10.0],
            '0.0456' => ['00000000456', '2', 100.0],
            '0.00123' => ['00000000123', '3', 1000.0],
            '0.001234' => ['00000000123', '3', 1000.0],
            // Je 1000 passte der Preis nicht mehr in das Feld.
            '1234567.12345' => ['12345671235', '2', 100.0],
        ];
        foreach ($expected as $price => [$field, $unit, $base]) {
            $ugl = (new UglGenerator)->generateOrder($this->order(1000.0, (string) $price, null));
            $poa = explode("\r\n", $ugl)[1];
            $this->assertSame($field, substr($poa, 129, 11), "Preis {$price}");
            $this->assertSame($unit, substr($poa, 140, 1), "Preiseinheit zu {$price}");

            $line = (new UglParser)->parse($ugl)->getLines()[0];
            $this->assertSame($base, $line->getBaseQuantity());
        }

        // Eine Preisbasismenge der Bestellung geht in dieselbe Angabe ein.
        $poa = explode("\r\n", (new UglGenerator)->generateOrder($this->order(250.0, 4.56, 100.0)))[1];
        $this->assertSame('000000004562', substr($poa, 129, 12));
    }

    public function test_html_view_names_price_and_base_quantity(): void {
        $html = (new InvoiceHtmlGenerator)->generate($this->invoice(250.0, 4.565, 100.0));

        $this->assertStringContainsString('4,565 EUR je 100', $html);
    }

    /** Textinhalt des ersten Elements dieses Namens. */
    private function element(string $xml, string $name): ?string {
        return preg_match("~<{$name}(?: [^>]*)?>([^<]*)</{$name}>~", $xml, $match) === 1 ? $match[1] : null;
    }

    private function baseInvoice(): ERechnungDocumentBuilder {
        return ERechnungDocumentBuilder::create('R-1')->withSeller('Verkäufer GmbH', 'DE123456789')->withBuyer('Käufer AG');
    }

    private function invoice(float $quantity, string|float $price, ?float $base): Document {
        return $this->baseInvoice()->addLine('Ware', $quantity, $price, baseQuantity: $base)->build();
    }

    private function order(float $quantity, string|float $price, ?float $base): Order {
        return OrderBuilder::create('B-1')->withBuyer('Käufer AG')->withSeller('Verkäufer GmbH')
            ->addLine('Ware', $quantity, $price, baseQuantity: $base)->build();
    }
}
