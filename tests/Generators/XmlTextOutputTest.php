<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : XmlTextOutputTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Generators;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use DateTimeImmutable;
use DOMDocument;
use ERechnungToolkit\Builders\{DespatchAdviceBuilder, ERechnungDocumentBuilder, OrderBuilder};
use ERechnungToolkit\Entities\{DespatchAdvice, Document, Order, OrderResponse, OrderResponseLine, Party, SupportingDocument};
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebChangeOrder, GaebItem, GaebSection};
use ERechnungToolkit\Entities\IdsConnect\{IdsCart, IdsCartItem};
use ERechnungToolkit\Enums\{GaebChangeOrderInitiator, GaebChangeOrderPhase, GaebChangeOrderStatus, GaebPhase, UnitCode};
use ERechnungToolkit\Generators\{GaebDaXmlGenerator, IdsCartGenerator, OpenTransDispatchNotificationGenerator, OpenTransOrderResponseGenerator};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Freitext aus fremder Hand in jedem XML-Format: Markup-Zeichen, Latin-1-Bytes
 * und Steuerzeichen dürfen weder ein Feld leeren noch die Datei unlesbar machen.
 */
class XmlTextOutputTest extends BaseTestCase {
    private const RAW = "Gro\xDF & S\xF6hne\x0B<Kabel>\x00 \"5\x02 mm\"";

    private const WRITTEN = 'Groß & Söhne <Kabel> "5 mm"';

    /** @return array<string, array{string, int}> Format und Zahl der Felder, in denen der Text steht */
    public static function formats(): array {
        return [
            'UBL-Rechnung' => ['ubl', 7],
            'CII-Rechnung' => ['cii', 5],
            'UBL-Bestellung' => ['order', 6],
            'Order-X' => ['orderx', 4],
            'UBL-Lieferavis' => ['despatch', 6],
            'openTRANS-Bestellung' => ['ot-order', 7],
            'openTRANS-Bestätigung' => ['ot-response', 8],
            'openTRANS-Lieferavis' => ['ot-despatch', 9],
            'GAEB DA XML' => ['gaeb', 7],
            'IDS-Warenkorb' => ['ids', 2],
        ];
    }

    #[DataProvider('formats')]
    public function test_free_text_reaches_the_document(string $format, int $fields): void {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $xml = $this->generate($format);
            $dom = new DOMDocument;
            $loaded = $dom->loadXML($xml);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertTrue($loaded);
        $texts = [];
        foreach ($dom->getElementsByTagName('*') as $element) {
            if ($element->childElementCount === 0) {
                $texts[] = $element->textContent;
            }
        }
        $this->assertSame($fields, count(array_keys($texts, self::WRITTEN, true)), implode("\n", $texts));
    }

    /** Schon vorhandenes UTF-8 samt Umbruch und Tabulator bleibt, wie es ist. */
    public function test_sound_text_is_unchanged(): void {
        $text = "Zeile 1 – „Größe“ € 😀\nZeile 2\tEnde";
        $invoice = $this->invoice($text);

        foreach ([$invoice->toUblXml(), $invoice->toCiiXml()] as $xml) {
            $this->assertStringContainsString($text, $xml);
        }
    }

    public function test_attachment_name_and_reference_are_cleaned(): void {
        $invoice = $this->invoice('Ware');
        $invoice->addSupportingDocument(new SupportingDocument(self::RAW, self::RAW, null, 'a;b', 'text/csv', self::RAW));

        foreach ([$invoice->toUblXml(), $invoice->toCiiXml()] as $xml) {
            $dom = new DOMDocument;
            $this->assertTrue($dom->loadXML($xml));
            $this->assertStringContainsString(self::WRITTEN, $dom->textContent);
            $this->assertStringContainsString('filename="Groß &amp; Söhne &lt;Kabel&gt; &quot;5 mm&quot;"', $xml);
        }
    }

    private function generate(string $format): string {
        return match ($format) {
            'ubl' => $this->invoice(self::RAW)->toUblXml(),
            'cii' => $this->invoice(self::RAW)->toCiiXml(),
            'order' => $this->order()->toUblXml(),
            'orderx' => $this->order()->toOrderXXml(),
            'ot-order' => $this->order()->toOpenTransXml(),
            'despatch' => $this->despatchAdvice()->toUblXml(),
            'ot-despatch' => (new OpenTransDispatchNotificationGenerator)->generate($this->despatchAdvice()),
            'ot-response' => (new OpenTransOrderResponseGenerator)->generate($this->response()),
            'gaeb' => (new GaebDaXmlGenerator)->generate($this->boq(), GaebPhase::RequestForBid),
            default => $this->cart(),
        };
    }

    private function invoice(string $text): Document {
        return ERechnungDocumentBuilder::create('RE-1')
            ->withIssueDate(new DateTimeImmutable('2026-06-25'))
            ->withSeller($text, 'DE123456789')
            ->withBuyer($text)
            ->withBuyerReference($text)
            ->addNote($text)
            ->addLine($text, 1.0, 10.0)
            ->build();
    }

    private function order(): Order {
        return OrderBuilder::create('B-1')
            ->withIssueDate(new DateTimeImmutable('2026-06-25'))
            ->withBuyer(self::RAW)
            ->withSeller(self::RAW)
            ->addLine(self::RAW, 1, 10.0, UnitCode::PIECE, 'ART-1')
            ->addNote(self::RAW)
            ->build();
    }

    private function despatchAdvice(): DespatchAdvice {
        return DespatchAdviceBuilder::create('L-1')
            ->withIssueDate(new DateTimeImmutable('2026-06-25'))
            ->withSupplier(self::RAW)
            ->withCustomer(self::RAW)
            ->addLine(self::RAW, 1, UnitCode::PIECE, '1', 'ART-1')
            ->addNote(self::RAW)
            ->build();
    }

    private function response(): OrderResponse {
        $response = new OrderResponse('B-1', new DateTimeImmutable('2026-06-25'), new Party(self::RAW), new Party(self::RAW), note: self::RAW);
        $response->addLine(new OrderResponseLine('1', 1.0, UnitCode::PIECE, self::RAW, Money::of('10.00', CurrencyCode::Euro)));

        return $response;
    }

    private function boq(): GaebBoq {
        return new GaebBoq(
            projectName: self::RAW,
            sections: [new GaebSection(reference: '001', label: self::RAW)],
            items: [new GaebItem(
                reference: '001.0010',
                sectionReference: '001',
                shortText: self::RAW,
                quantity: '1.000',
                unit: 'St',
                alternativeGroup: self::RAW,
                alternativeNo: 1,
                changeOrderNo: self::RAW,
                changeOrderStatus: GaebChangeOrderStatus::Offered,
            )],
            changeOrders: [new GaebChangeOrder(self::RAW, GaebChangeOrderPhase::SupplementaryBid, GaebChangeOrderStatus::Offered, GaebChangeOrderInitiator::Contractor)],
        );
    }

    private function cart(): string {
        return (new IdsCartGenerator)->generate(new IdsCart(
            items: [new IdsCartItem('ART-1', 1.0, 'PCE', shortText: self::RAW)],
            additionalText: self::RAW,
        ));
    }
}
