<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : ForeignOrderReadingTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use ERechnungToolkit\Builders\{DespatchAdviceBuilder, OrderBuilder};
use ERechnungToolkit\Entities\{DespatchAdvice, Order, OrderResponse, OrderResponseLine, Party, UglInvoice};
use ERechnungToolkit\Enums\{TaxCategory, UnitCode};
use ERechnungToolkit\Generators\{OpenTransDispatchNotificationGenerator, OpenTransOrderResponseGenerator};
use ERechnungToolkit\Parsers\{DespatchAdviceParser, OpenTransDispatchNotificationParser, OpenTransOrderParser, OpenTransOrderResponseParser, OrderParser, OrderXParser, UglInvoiceParser, UglParser};
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Contracts\BaseTestCase;

/**
 * Fremde Bestellungen, Bestätigungen und Lieferscheine: Was nicht lesbar ist,
 * steht in den Hinweisen; ein fehlendes Belegdatum wird nie zu heute.
 */
class ForeignOrderReadingTest extends BaseTestCase {
    /** @return array<string, array{string, string}> Format und Belegdatum in dessen Schreibweise */
    public static function formats(): array {
        return [
            'UBL-Bestellung' => ['ubl', '2026-06-25'],
            'Order-X' => ['orderx', '20260625'],
            'UBL-Lieferavis' => ['despatch', '2026-06-25'],
            'openTRANS-Bestellung' => ['ot-order', '2026-06-25T00:00:00'],
            'openTRANS-Bestätigung' => ['ot-response', '2026-06-25T00:00:00'],
            'openTRANS-Lieferavis' => ['ot-despatch', '2026-06-25T00:00:00'],
            'UGL-Bestellung' => ['ugl', '20260625'],
            'UGL-Rechnung' => ['ugl-invoice', '20260625'],
        ];
    }

    #[DataProvider('formats')]
    public function test_sound_document_leaves_no_notice(string $format, string $date): void {
        [$document, $notices] = $this->read($format);

        $this->assertSame([], $notices);
        $this->assertSame('2026-06-25 00:00:00', $this->issueDate($document)->format('Y-m-d H:i:s'));
        $this->assertSame($format === 'ot-order' ? null : '2026-07-10', $this->optionalDate($document)?->format('Y-m-d'));
    }

    #[DataProvider('formats')]
    public function test_document_date_is_never_replaced_by_today(string $format, string $date): void {
        foreach ([str_repeat(' ', strlen($date)), str_replace('0625', '0230', str_replace('-06-25', '-02-30', $date)), str_pad('tomorrow', strlen($date))] as $text) {
            try {
                $this->read($format, $date, $text);
                $this->fail("„{$text}“ wurde als Belegdatum gelesen.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Missing or invalid', $e->getMessage());
            }
        }
    }

    /** @return array<string, array{string, string}> Die openTRANS-Bestellung führt außer dem Belegdatum kein Datum. */
    public static function formatsWithOptionalDate(): array {
        return array_diff_key(self::formats(), ['openTRANS-Bestellung' => true]);
    }

    #[DataProvider('formatsWithOptionalDate')]
    public function test_unreadable_optional_date_is_left_out_and_reported(string $format, string $date): void {
        $compact = in_array($format, ['orderx', 'ugl', 'ugl-invoice'], true);
        [$document, $notices] = $this->read($format, $compact ? '20260710' : '2026-07-10', $compact ? '20260231' : '2026-02-31');

        $this->assertNull($this->optionalDate($document));
        $this->assertNotSame([], $notices);
        $this->assertStringContainsString('Datum ist nicht lesbar', $notices[0]);
    }

    /** openTRANS führt an seinen Belegdaten die Uhrzeit (dtDATETIME). */
    public function test_opentrans_keeps_the_time_of_day(): void {
        foreach (['2026-06-25T10:15:30' => '10:15:30', '2026-06-25T10:15:30.250' => '10:15:30', '2026-06-25T10:15:30+02:00' => '10:15:30', '2026-06-25T10:15:30Z' => '10:15:30', '2026-06-25' => '00:00:00'] as $text => $time) {
            [$order] = $this->read('ot-order', '2026-06-25T00:00:00', $text);

            $this->assertSame("2026-06-25 {$time}", $this->issueDate($order)->format('Y-m-d H:i:s'), $text);
        }
        [$order] = $this->read('ot-order', '2026-06-25T00:00:00', '2026-06-25T10:15:30+02:00');
        $this->assertSame('2026-06-25T10:15:30+02:00', $this->issueDate($order)->format('c'));
    }

    /** @return array<string, array{string}> */
    public static function pricedOrders(): array {
        return ['UBL' => ['ubl'], 'Order-X' => ['orderx'], 'openTRANS' => ['ot-order']];
    }

    #[DataProvider('pricedOrders')]
    public function test_unreadable_price_is_reported_with_its_line(string $format): void {
        [$order, $notices] = $this->read($format, '>12.50<', '>auf Anfrage<');

        $this->assertInstanceOf(Order::class, $order);
        $this->assertSame('0.00', $order->getLines()[0]->getUnitPrice()->getAmount());
        $this->assertCount(1, $notices);
        $this->assertStringStartsWith('Position 1', $notices[0]);

        [$order, $notices] = $this->read($format, '>12.50<', '>1.234,56<');
        $this->assertInstanceOf(Order::class, $order);
        $this->assertSame('1234.56', $order->getLines()[0]->getUnitPrice()->getAmount());
        $this->assertCount(1, $notices);
    }

    #[DataProvider('pricedOrders')]
    public function test_unreadable_line_amount_is_reported_with_its_line(string $format): void {
        [, $notices] = $this->read($format, '>25.00<', '>k. A.<');

        $this->assertCount(1, $notices);
        $this->assertStringStartsWith('Position 1', $notices[0]);
    }

    public function test_unreadable_price_of_a_confirmation_is_not_taken_for_a_price(): void {
        [$response, $notices] = $this->read('ot-response', '>12.50<', '>auf Anfrage<');

        $this->assertInstanceOf(OrderResponse::class, $response);
        $this->assertNull($response->getLines()[0]->getUnitPrice());
        $this->assertCount(1, $notices);
    }

    #[DataProvider('ratedOrders')]
    public function test_tax_rate_is_read_whole(string $format): void {
        [$order, $notices] = $this->read($format, '~>19(\.0+)?<~', '>19,5<');

        $this->assertInstanceOf(Order::class, $order);
        $this->assertSame(19.5, $order->getLines()[0]->getTaxPercent());
        $this->assertSame([], $notices);

        [$order, $notices] = $this->read($format, '~>19(\.0+)?<~', '>voll<');
        $this->assertInstanceOf(Order::class, $order);
        $this->assertNull($order->getLines()[0]->getTaxPercent());
        $this->assertCount(1, $notices);
    }

    /** @return array<string, array{string}> */
    public static function ratedOrders(): array {
        return ['UBL' => ['ubl'], 'Order-X' => ['orderx']];
    }

    /** @return array{Order|OrderResponse|DespatchAdvice|UglInvoice, list<string>} */
    private function read(string $format, string $search = '', string $replace = ''): array {
        $content = $this->content($format);
        if ($search !== '') {
            $changed = str_starts_with($search, '~') ? preg_replace($search, $replace, $content) : str_replace($search, $replace, $content);
            $this->assertIsString($changed);
            $this->assertNotSame($content, $changed, "{$search} steht nicht im Beleg.");
            $content = $changed;
        }
        $parser = match ($format) {
            'ubl' => new OrderParser,
            'orderx' => new OrderXParser,
            'despatch' => new DespatchAdviceParser,
            'ot-order' => new OpenTransOrderParser,
            'ot-response' => new OpenTransOrderResponseParser,
            'ot-despatch' => new OpenTransDispatchNotificationParser,
            'ugl' => new UglParser,
            default => new UglInvoiceParser,
        };
        $document = $parser->parse($content);

        return [$document, $parser->getNotices()];
    }

    private function content(string $format): string {
        return match ($format) {
            'ubl' => $this->order()->toUblXml(),
            'orderx' => $this->order()->toOrderXXml(),
            'ot-order' => $this->order()->toOpenTransXml(),
            'ugl' => $this->order()->toUgl(),
            'despatch' => $this->despatchAdvice()->toUblXml(),
            'ot-despatch' => (new OpenTransDispatchNotificationGenerator)->generate($this->despatchAdvice()),
            'ot-response' => (new OpenTransOrderResponseGenerator)->generate($this->response()),
            default => $this->uglInvoice(),
        };
    }

    private function order(): Order {
        return OrderBuilder::create('B-1')
            ->withIssueDate(new DateTimeImmutable('2026-06-25'))
            ->withRequestedDeliveryPeriod(new DateTimeImmutable('2026-07-10'))
            ->withBuyer('Besteller AG', 'DE111111111')
            ->withSeller('Lieferant GmbH', 'DE222222222')
            ->addLine('Ware', 2, 12.50, UnitCode::PIECE, 'ART-1', 19.0, TaxCategory::STANDARD)
            ->build();
    }

    private function despatchAdvice(): DespatchAdvice {
        return DespatchAdviceBuilder::create('L-1')
            ->withIssueDate(new DateTimeImmutable('2026-06-25'))
            ->withActualDeliveryDate(new DateTimeImmutable('2026-07-10'))
            ->withSupplier('Lieferant GmbH')
            ->withCustomer('Besteller AG')
            ->addLine('Ware', 2, UnitCode::PIECE, '1', 'ART-1')
            ->build();
    }

    private function response(): OrderResponse {
        $response = new OrderResponse('B-1', new DateTimeImmutable('2026-06-25'), new Party('Besteller AG'), new Party('Lieferant GmbH'), deliveryDate: new DateTimeImmutable('2026-07-10'));
        $response->addLine(new OrderResponseLine('1', 2.0, UnitCode::PIECE, 'Ware', Money::of('12.50', CurrencyCode::Euro)));

        return $response;
    }

    private function uglInvoice(): string {
        $header = str_pad('RGD' . str_pad('RE-1', 10) . 'RG' . '20260625' . 'EUR' . '00000011900', 112) . '20260710';

        return str_pad($header, 350) . "\r\n" . str_pad('END', 350) . "\r\n";
    }

    private function issueDate(Order|OrderResponse|DespatchAdvice|UglInvoice $document): DateTimeImmutable {
        return match (true) {
            $document instanceof OrderResponse => $document->getResponseDate(),
            $document instanceof UglInvoice => $document->getDate(),
            default => $document->getIssueDate(),
        };
    }

    private function optionalDate(Order|OrderResponse|DespatchAdvice|UglInvoice $document): ?DateTimeImmutable {
        return match (true) {
            $document instanceof Order => $document->getRequestedDeliveryStartDate(),
            $document instanceof OrderResponse => $document->getDeliveryDate(),
            $document instanceof DespatchAdvice => $document->getActualDeliveryDate(),
            default => $document->getDueDate(),
        };
    }
}
