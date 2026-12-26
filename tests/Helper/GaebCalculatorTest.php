<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebCalculatorTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebSection, GaebTotals};
use ERechnungToolkit\Enums\{GaebItemType, GaebMarkupType, GaebPhase};
use ERechnungToolkit\Generators\GaebDaXmlGenerator;
use ERechnungToolkit\Helper\Gaeb\GaebCalculator;
use ERechnungToolkit\Parsers\GaebDaXmlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the GAEB arithmetic. Amounts are checked against hand computed
 * figures, not against the implementation.
 */
class GaebCalculatorTest extends BaseTestCase {
    private GaebCalculator $calculator;

    protected function setUp(): void {
        parent::setUp();
        $this->calculator = new GaebCalculator;
    }

    private function money(string $amount, int $scale = 4): Money {
        return Money::of($amount, CurrencyCode::Euro, $scale);
    }

    private function item(
        string $reference,
        ?string $sectionReference = null,
        ?string $quantity = null,
        ?string $unitPrice = null,
        ?string $totalPrice = null,
        GaebItemType $type = GaebItemType::Standard,
        bool $notOffered = false,
        bool $notApplicable = false
    ): GaebItem {
        return new GaebItem(
            reference: $reference,
            sectionReference: $sectionReference,
            type: $type,
            quantity: $quantity,
            unitPrice: $unitPrice !== null ? $this->money($unitPrice) : null,
            totalPrice: $totalPrice !== null ? $this->money($totalPrice) : null,
            notOffered: $notOffered,
            notApplicable: $notApplicable,
        );
    }

    /** Menge x EP wird kaufmännisch auf zwei Stellen gerundet, nicht abgeschnitten. */
    public function test_item_total_is_the_rounded_product(): void {
        $item = $this->item('001.0010', quantity: '3.000', unitPrice: '10.005');

        $this->assertSame('30.02', $this->calculator->itemTotal($item)?->getAmount());
    }

    /** Der 1/10-Cent des Einheitspreises überlebt bis zur Rundung der Summe. */
    public function test_tenth_of_a_cent_survives_the_multiplication(): void {
        $item = $this->item('001.0020', quantity: '1000.000', unitPrice: '0.0015');

        $this->assertSame('1.50', $this->calculator->itemTotal($item)?->getAmount());
    }

    /** 1,124 x 0,0400 sind 0,04496, also 0,04 - nicht erst 0,0450 und dann 0,05. */
    public function test_item_total_is_rounded_once(): void {
        $item = $this->item('001.0025', quantity: '1.124', unitPrice: '0.0400');

        $this->assertSame('0.04', $this->calculator->itemTotal($item)?->getAmount());
    }

    /** 0,42 % auf 3,57 sind 0,014994, also 0,01 - nicht erst 0,0150 und dann 0,02. */
    public function test_markup_amount_is_rounded_once(): void {
        $markup = new GaebItem(
            reference: '001.0060',
            type: GaebItemType::Markup,
            markupType: GaebMarkupType::AllInCategory,
            unitPrice: $this->money('0.4200')
        );
        $boq = new GaebBoq(items: [$this->item('001.0010', quantity: '1.000', unitPrice: '3.5700'), $markup]);

        $this->assertSame('0.01', $this->calculator->markupAmount($boq, $markup)->getAmount());
    }

    /** Ein gelieferter Gesamtbetrag gilt, wird aber auf die Währungsstellen gebracht. */
    public function test_given_total_wins_over_the_product(): void {
        $item = $this->item('001.0030', quantity: '2.000', unitPrice: '10.000', totalPrice: '19.99');

        $this->assertSame('19.99', $this->calculator->itemTotal($item)?->getAmount());
    }

    /** Nicht angebotene und entfallene Positionen tragen kein Geld. */
    public function test_declined_and_dropped_items_carry_no_money(): void {
        $declined = $this->item('001.0040', quantity: '1.000', unitPrice: '10.000', notOffered: true);
        $dropped = $this->item('001.0050', quantity: '1.000', unitPrice: '10.000', notApplicable: true);
        $markup = $this->item('001.0060', quantity: '1.000', unitPrice: '10.000', type: GaebItemType::Markup);

        $this->assertNull($this->calculator->itemTotal($declined));
        $this->assertNull($this->calculator->itemTotal($dropped));
        $this->assertNull($this->calculator->itemTotal($markup));
    }

    private function boq(): GaebBoq {
        return new GaebBoq(
            sections: [
                new GaebSection(reference: '001'),
                new GaebSection(reference: '001.001', parentReference: '001'),
            ],
            items: [
                // 3 x 10,005 = 30,02 (gerundet) im Unterabschnitt
                $this->item('001.001.0010', sectionReference: '001.001', quantity: '3.000', unitPrice: '10.005'),
                // 2 x 5,00 = 10,00 direkt im Abschnitt
                $this->item('001.0010', sectionReference: '001', quantity: '2.000', unitPrice: '5.000'),
                // nicht angeboten: bleibt draußen
                $this->item('001.0020', sectionReference: '001', quantity: '9.000', unitPrice: '99.000', notOffered: true),
            ],
        );
    }

    /** Die Gruppensumme enthält die Untergruppen. */
    public function test_section_total_includes_nested_groups(): void {
        $boq = $this->boq();

        $this->assertSame('30.02', $this->calculator->sectionTotal($boq, '001.001')->getAmount());
        $this->assertSame('40.02', $this->calculator->sectionTotal($boq, '001')->getAmount());
        $this->assertSame('40.02', $this->calculator->documentTotal($boq)->getAmount());
    }

    /** Der prozentuale Nachlass wirkt auf die gerundete Summe und wird erneut gerundet. */
    public function test_percentage_discount_is_rounded_again(): void {
        $totals = new GaebTotals(discountPercent: '3.000000');

        $this->assertSame(
            '38.82',
            $this->calculator->afterDiscount($this->money('40.02', 2), $totals)->getAmount()
        );
    }

    /** Ein absoluter Nachlass wird abgezogen, wenn kein Prozentsatz vorliegt. */
    public function test_absolute_discount_applies_without_a_percentage(): void {
        $totals = new GaebTotals(discountAmount: $this->money('0.02', 2));

        $this->assertSame(
            '40.00',
            $this->calculator->afterDiscount($this->money('40.02', 2), $totals)->getAmount()
        );
    }

    /** Die gelieferte Summe wird nachgerechnet — Abweichung ist ein Befund. */
    public function test_stated_total_is_checked_against_the_items(): void {
        $matching = new GaebBoq(
            sections: $this->boq()->getSections(),
            items: $this->boq()->getItems(),
            totals: new GaebTotals(total: $this->money('40.02', 2)),
        );
        $wrong = new GaebBoq(
            sections: $this->boq()->getSections(),
            items: $this->boq()->getItems(),
            totals: new GaebTotals(total: $this->money('41.00', 2)),
        );

        $this->assertTrue($this->calculator->statedTotalMatches($matching));
        $this->assertFalse($this->calculator->statedTotalMatches($wrong));
        $this->assertNull($this->calculator->statedTotalMatches($this->boq()));
    }

    /**
     * Positionen neben einer Grundposition von 2 x 25,00 = 50,00 und die Summe, die das Verzeichnis
     * dafür ausweist: Eine Wahlposition ersetzt die Grundposition, statt dazuzukommen, eine
     * Bedarfsposition ohne Gesamtbetrag steht nur als Preis da, ein Zuschlag kommt hinzu.
     *
     * @return array<string, array{string, string}>
     */
    public static function itemsBesideTheBaseItem(): array {
        $priced = '<Qty>1.000</Qty><QU>Stck</QU><UP>70.000</UP><IT>70.00</IT>';
        $markup = '<MarkupItem RNoPart="0020"><MarkupType>AllInCat</MarkupType>';

        return [
            'Wahlposition' => ["<Item RNoPart=\"0020\"><ALNGroupNo>1</ALNGroupNo><ALNSerNo>1</ALNSerNo>{$priced}</Item>", '50.00'],
            'Grundausführung' => ["<Item RNoPart=\"0020\"><ALNGroupNo>1</ALNGroupNo><ALNSerNo>0</ALNSerNo>{$priced}</Item>", '120.00'],
            'pauschale Wahlposition' => ["<Item RNoPart=\"0020\"><ALNGroupNo>1</ALNGroupNo><ALNSerNo>2</ALNSerNo><LumpSumItem>Yes</LumpSumItem>{$priced}</Item>", '50.00'],
            'beauftragte Wahlposition' => ["<Item RNoPart=\"0020\"><ALNGroupNo>1</ALNGroupNo><ALNSerNo>1</ALNSerNo><Accepted>AltAccept</Accepted>{$priced}</Item>", '120.00'],
            'abgewählte Grundausführung' => ["<Item RNoPart=\"0020\"><ALNGroupNo>1</ALNGroupNo><ALNSerNo>0</ALNSerNo><Accepted>BasReject</Accepted>{$priced}</Item>", '50.00'],
            'Bedarfsposition ohne Gesamtbetrag' => ["<Item RNoPart=\"0020\"><Provis>WithoutTotal</Provis>{$priced}</Item>", '50.00'],
            'Bedarfsposition mit Gesamtbetrag' => ["<Item RNoPart=\"0020\"><Provis>WithTotal</Provis>{$priced}</Item>", '120.00'],
            'beauftragte Bedarfsposition' => ["<Item RNoPart=\"0020\"><Provis>WithoutTotal</Provis><ProvisAccpt>Yes</ProvisAccpt>{$priced}</Item>", '120.00'],
            'Zuschlag mit Betrag' => ["{$markup}<ITMarkup>50.00</ITMarkup><Markup>10.000000</Markup><IT>5.00</IT></MarkupItem>", '55.00'],
            'Zuschlag ohne Betrag' => ["{$markup}<Markup>12.500000</Markup></MarkupItem>", '56.25'],
            'Zuschlag auf genannte Grundlage' => ['<MarkupItem RNoPart="0020"><MarkupType>IdentAsMark</MarkupType><ITMarkup>40.00</ITMarkup><Markup>10.000000</Markup></MarkupItem>', '54.00'],
            'nicht angebotener Zuschlag' => ["{$markup}<NotOffered>Yes</NotOffered><IT>5.00</IT></MarkupItem>", '50.00'],
        ];
    }

    #[DataProvider('itemsBesideTheBaseItem')]
    public function test_total_follows_the_kind_of_the_item(string $item, string $expected): void {
        $boq = $this->parsed('86', $item, $expected);

        $this->assertSame($expected, $this->calculator->documentTotal($boq)->getAmount());
        $this->assertSame($expected, $this->calculator->sectionTotal($boq, '01')->getAmount());
        $this->assertTrue($this->calculator->statedTotalMatches($boq));
    }

    /** Auf Positionen, die nicht in der Summe stehen, fällt auch kein Zuschlag an. */
    public function test_markup_base_leaves_out_what_the_total_leaves_out(): void {
        $boq = $this->parsed(
            '86',
            '<Item RNoPart="0020"><Provis>WithoutTotal</Provis><Qty>1.000</Qty><QU>Stck</QU><UP>70.000</UP></Item>'
            . '<MarkupItem RNoPart="0030"><MarkupType>AllInCat</MarkupType><Markup>10.000000</Markup></MarkupItem>',
            '55.00'
        );

        $this->assertSame('50.00', $this->calculator->markupBase($boq, $boq->getItems()[2])->getAmount());
        $this->assertSame('55.00', $this->calculator->documentTotal($boq)->getAmount());
    }

    /** Eine Rechnung führt nur Ausgeführtes: Dort zählt auch die abgerechnete Bedarfsposition. */
    public function test_every_billed_item_counts_in_an_invoice(): void {
        $item = '<Item RNoPart="0020"><Provis>WithoutTotal</Provis><BillQty>1.000</BillQty><QU>Stck</QU><UP>70.000</UP><IT>70.00</IT></Item>';
        $boq = $this->parsed('89', $item, '120.00');

        $this->assertTrue($this->calculator->statedTotalMatches($boq));
        $xml = (new GaebDaXmlGenerator)->generate($this->parsed('86', $item, null), GaebPhase::Invoice);
        $this->assertMatchesRegularExpression('~<Total>120(\\.00)?</Total>~', $xml);
    }

    private function parsed(string $phase, string $item, ?string $total): GaebBoq {
        $stated = $total === null ? '' : "<Totals><Total>{$total}</Total></Totals>";

        return (new GaebDaXmlParser)->parse(<<<XML
            <GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA{$phase}/3.3"><Award><DP>{$phase}</DP><AwardInfo><Cur>EUR</Cur></AwardInfo>
              <BoQ ID="B1"><BoQInfo><Name>LV</Name>{$stated}</BoQInfo><BoQBody><BoQCtgy RNoPart="01"><BoQBody><Itemlist>
                <Item RNoPart="0010"><Qty>2.000</Qty><QU>Stck</QU><UP>25.000</UP><IT>50.00</IT></Item>{$item}
              </Itemlist></BoQBody></BoQCtgy></BoQBody></BoQ></Award></GAEB>
            XML);
    }
}
