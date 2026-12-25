<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb2000GeneratorTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Generators;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebSection};
use ERechnungToolkit\Enums\{GaebItemType, GaebPhase};
use ERechnungToolkit\Generators\Gaeb2000Generator;
use ERechnungToolkit\Parsers\Gaeb2000Parser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the GAEB 2000 writer, held against its own reader. The layout
 * follows the published sample file.
 */
class Gaeb2000GeneratorTest extends BaseTestCase {
    private Gaeb2000Generator $generator;

    private Gaeb2000Parser $parser;

    protected function setUp(): void {
        parent::setUp();
        $this->generator = new Gaeb2000Generator;
        $this->parser = new Gaeb2000Parser;
    }

    private function boq(): GaebBoq {
        return new GaebBoq(
            projectName: 'Musterprojekt',
            sections: [
                new GaebSection(reference: '01', label: 'Beispiele'),
                new GaebSection(reference: '01.01', parentReference: '01', label: 'Erdarbeiten'),
            ],
            items: [
                new GaebItem(
                    reference: '01.01.0001',
                    sectionReference: '01.01',
                    shortText: 'Oberboden abtragen',
                    longText: "Oberboden DIN 18300 abtragen,\nseitlich lagern.",
                    quantity: '150',
                    unit: 'm2',
                    unitPrice: Money::of('4.9530', CurrencyCode::Euro, 4),
                ),
            ],
        );
    }

    /** Verschachtelte Bereiche bleiben verschachtelt. */
    public function test_round_trip_keeps_the_hierarchy(): void {
        $again = $this->parser->parse($this->generator->generate($this->boq(), GaebPhase::RequestForBid));

        $this->assertSame('83', $again->getPhaseCode());
        $this->assertSame('Musterprojekt', $again->getProjectName());
        $this->assertCount(2, $again->getSections());
        $this->assertSame('01', $again->getSections()[0]->getReference());
        $this->assertSame('01', $again->getSections()[1]->getParentReference());

        $item = $again->getItems()[0];
        $this->assertSame('01.01.0001', $item->getReference());
        $this->assertSame('01.01', $item->getSectionReference());
        $this->assertSame('150', $item->getQuantity());
        $this->assertSame('m2', $item->getUnit());
        $this->assertSame('4.9530', $item->getUnitPrice()?->getAmount());
    }

    /** Die Ordnungszahl reist ungeteilt und kommt zerlegt zurück. */
    public function test_ordinal_number_travels_unsplit(): void {
        $written = $this->generator->generate($this->boq(), GaebPhase::RequestForBid);

        $this->assertStringContainsString('[OZ]01010001[end]', $written);
        $this->assertStringContainsString('[Laenge]4[end]', $written);
    }

    /** Der Langtext geht als RTF hinaus und kommt als Klartext zurück. */
    public function test_long_text_is_written_as_rtf(): void {
        $written = $this->generator->generate($this->boq(), GaebPhase::RequestForBid);

        $this->assertStringContainsString('{\rtf1', $written);
        $this->assertStringContainsString('\par', $written);

        $long = (string) $this->parser->parse($written)->getItems()[0]->getLongText();
        $this->assertStringContainsString('Oberboden DIN 18300 abtragen', $long);
        $this->assertStringContainsString('seitlich lagern', $long);
        $this->assertStringNotContainsString('rtf1', $long);
    }

    /**
     * N6-16: Die Stufen im Kopf folgen dem Verzeichnis.
     *
     * @param list<string> $references
     */
    #[DataProvider('ordinalNumbers')]
    public function test_the_levels_follow_the_document(string $mask, array $references): void {
        $items = array_map(static fn (string $reference): GaebItem => new GaebItem(reference: $reference, quantity: '1'), $references);
        $again = $this->parser->parse($this->generator->generate(new GaebBoq(items: $items), GaebPhase::RequestForBid));

        $this->assertSame($references, array_map(static fn (GaebItem $item): string => $item->getReference(), $again->getItems()));
        $this->assertSame($mask, $again->getOrdinalMask());
    }

    /** @return array<string, array{string, list<string>}> */
    public static function ordinalNumbers(): array {
        return [
            'ohne Gruppen' => ['PPPP', ['0010', '0020']],
            'eine Gruppenstufe' => ['11PPPP', ['01.0010', '02.0010']],
            'dreistellige Gruppen' => ['111222333PPPP', ['001.002.003.0010']],
            'mit Index' => ['1122PPPPI', ['01.02.0010', '01.02.0010.A']],
        ];
    }

    /** N6-16: Mehr als vierzehn Stellen und fünf Stufen trägt GAEB 2000 nicht. */
    public function test_ordinal_numbers_that_do_not_fit_are_refused(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Ordnungszahlen passen nicht in GAEB 2000/');
        $this->generator->generate(new GaebBoq(items: [new GaebItem(reference: '1.1.1.1.1.1.1')]), GaebPhase::RequestForBid);
    }

    /** N6-18: Eine Position ohne Gruppensatz fehlte in der Datei - so sieht jedes Angebot aus GAEB 90 aus. */
    public function test_items_without_a_group_record_are_written(): void {
        $boq = new GaebBoq(items: [
            new GaebItem(reference: '01.02.0010', sectionReference: '01.02', unitPrice: Money::of('5.00', CurrencyCode::Euro, 4)),
            new GaebItem(reference: '01.02.0020', sectionReference: '01.02', unitPrice: Money::of('6.00', CurrencyCode::Euro, 4)),
        ]);
        $again = $this->parser->parse($this->generator->generate($boq, GaebPhase::Bid));

        $this->assertSame(2, $again->countItems());
        $this->assertSame('6.0000', $again->getItems()[1]->getUnitPrice()?->getAmount());
        $this->assertSame(['01', '01.02'], array_map(static fn (GaebSection $section): string => $section->getReference(), $again->getSections()));
    }

    /** N6-18: Positionsarten und Hinweise haben in GAEB 2000 eigene Felder. */
    public function test_item_kinds_and_notes_survive(): void {
        $items = [
            new GaebItem(reference: '01.0010', sectionReference: '01', quantity: '1'),
            new GaebItem(reference: '01.0020', sectionReference: '01', type: GaebItemType::Optional, quantity: '1', provisionKind: 'WithoutTotal'),
            new GaebItem(reference: '01.0030', sectionReference: '01', type: GaebItemType::Base, quantity: '1', alternativeGroup: '7', alternativeNo: 0),
            new GaebItem(reference: '01.0040', sectionReference: '01', type: GaebItemType::Alternative, quantity: '1', alternativeGroup: '7', alternativeNo: 1),
            new GaebItem(reference: '01.H01', sectionReference: '01', type: GaebItemType::Note, longText: 'Hinweis zum Titel'),
        ];
        $boq = new GaebBoq(sections: [new GaebSection(reference: '01', label: 'Titel')], items: $items);

        $again = $this->parser->parse($this->generator->generate($boq, GaebPhase::RequestForBid))->getItems();
        $this->assertCount(5, $again);
        foreach ($again as $index => $item) {
            $this->assertSame($items[$index]->getReference(), $item->getReference());
            $this->assertSame($items[$index]->getType(), $item->getType());
            $this->assertSame($items[$index]->getProvisionKind(), $item->getProvisionKind());
            $this->assertSame($items[$index]->getAlternativeGroup(), $item->getAlternativeGroup());
            $this->assertSame($items[$index]->getAlternativeNo(), $item->getAlternativeNo());
        }
        $this->assertSame('Hinweis zum Titel', $again[4]->getLongText());
    }

    /** N6-18: Das Datum des Aufrufers steht in der Datei, in der Schreibweise des Formats. */
    public function test_the_date_is_written(): void {
        $boq = $this->boq();

        $this->assertStringContainsString('[Datum]24.12.2026[end]', $this->generator->generate($boq, GaebPhase::RequestForBid, null, '2026-12-24'));
        $this->assertStringContainsString('[Datum]24.12.2026[end]', $this->generator->generate($boq, GaebPhase::RequestForBid, null, '24.12.2026'));
        $this->assertStringContainsString('[Datum]01.01.2026[end]', $this->generator->generate($boq, GaebPhase::RequestForBid));

        $this->expectException(InvalidArgumentException::class);
        $this->generator->generate($boq, GaebPhase::RequestForBid, null, 'gestern');
    }

    /** Zahlen tragen das Dezimalkomma des Formats, der Zehntelcent bleibt. */
    public function test_numbers_use_the_decimal_comma(): void {
        $boq = new GaebBoq(items: [new GaebItem(
            reference: '0010',
            quantity: '1234.500',
            unitPrice: Money::of('-4.9530', CurrencyCode::Euro, 4),
            totalPrice: Money::of('-6114.48', CurrencyCode::Euro, 4),
        )]);
        $file = $this->generator->generate($boq, GaebPhase::Award);

        $this->assertStringContainsString('[Menge]1234,500[end]', $file);
        $this->assertStringContainsString('[EP]-4,953[end]', $file);
        $this->assertStringContainsString('[GB]-6114,48[end]', $file);
        $item = $this->parser->parse($file)->getItems()[0];
        $this->assertSame('1234.500', $item->getQuantity());
        $this->assertSame('-4.9530', $item->getUnitPrice()?->getAmount());
    }

    /** Ein Feldwert schließt sein Feld nicht selbst und öffnet kein anderes. */
    public function test_a_value_cannot_break_its_field(): void {
        $boq = new GaebBoq(items: [new GaebItem(
            reference: '0010',
            shortText: "Boden[end]\r\n[EP]1,00[end]",
            longText: "Text [end] #end[Position]\n[EP]2,00[end] {offen} C:\\Pfad",
            quantity: '1',
        )]);
        $item = $this->parser->parse($this->generator->generate($boq, GaebPhase::RequestForBid))->getItems()[0];

        $this->assertNull($item->getUnitPrice());
        $this->assertSame('Boden(end) [EP]1,00(end)', $item->getShortText());
        $this->assertSame("Text [end] #end[Position]\n[EP]2,00[end] {offen} C:\\Pfad", $item->getLongText());
    }

    /** N6-19: Zeichen jenseits von ANSI reisen im RTF als Unicode und kommen zurück. */
    public function test_long_text_keeps_every_character(): void {
        $text = "Fl\u{00E4}che \u{2264} 5 m\u{00B2}, T \u{00FC}ber 20 \u{2103}\nZweite Zeile \u{1F6E0}";
        $boq = new GaebBoq(items: [new GaebItem(reference: '0010', longText: $text, quantity: '1')]);

        $this->assertSame($text, $this->parser->parse($this->generator->generate($boq, GaebPhase::RequestForBid))->getItems()[0]->getLongText());
        $this->assertSame([], $this->generator->getLosses());
    }
}
