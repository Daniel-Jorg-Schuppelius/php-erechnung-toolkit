<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb90GeneratorTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Generators;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebSection};
use ERechnungToolkit\Enums\{GaebItemType, GaebMarkupType, GaebPhase};
use ERechnungToolkit\Generators\{Gaeb90Generator, GaebWriter};
use ERechnungToolkit\Helper\Gaeb\GaebCalculator;
use ERechnungToolkit\Parsers\Gaeb90Parser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the GAEB 90 writer. The layout was verified against the public GAEB
 * test files; here the writer is held against its own reader.
 */
class Gaeb90GeneratorTest extends BaseTestCase {
    private Gaeb90Generator $generator;

    private Gaeb90Parser $parser;

    protected function setUp(): void {
        parent::setUp();
        $this->generator = new Gaeb90Generator;
        $this->parser = new Gaeb90Parser;
    }

    private function boq(): GaebBoq {
        return new GaebBoq(
            projectName: 'Musterprojekt',
            sections: [new GaebSection(reference: '11.11', label: 'Erdarbeiten')],
            items: [
                new GaebItem(
                    reference: '11.11.10',
                    sectionReference: '11.11',
                    shortText: 'Boden loesen',
                    longText: "Oberboden abtragen\nund seitlich lagern",
                    quantity: '51.300',
                    unit: 'm2',
                    unitPrice: Money::of('4.9530', CurrencyCode::Euro, 4),
                    totalPrice: Money::of('254.09', CurrencyCode::Euro, 4),
                ),
                new GaebItem(
                    reference: '11.11.20',
                    sectionReference: '11.11',
                    shortText: 'Schacht setzen',
                    quantity: '2.000',
                    unit: 'St',
                ),
            ],
        );
    }

    /** Jeder Satz misst exakt 80 Zeichen, die Satznummer läuft lückenlos. */
    public function test_records_keep_the_fixed_grid(): void {
        $file = $this->generator->generate($this->boq(), GaebPhase::RequestForBid);
        $records = array_filter(explode("\r\n", $file));

        $this->assertNotEmpty($records);
        foreach ($records as $index => $record) {
            $this->assertSame(80, strlen($record), "Satz {$index} misst nicht 80 Zeichen.");
            $this->assertSame(
                str_pad((string) ($index + 1), 6, '0', STR_PAD_LEFT),
                substr($record, 74, 6),
                'Satznummer weicht ab.'
            );
        }
    }

    /** Was geschrieben wurde, muss sich unverändert wieder lesen lassen. */
    public function test_round_trip_keeps_structure_and_prices(): void {
        $written = $this->generator->generate($this->boq(), GaebPhase::Award);
        $again = $this->parser->parse($written);

        $this->assertSame('86', $again->getPhaseCode());
        $this->assertCount(1, $again->getSections());
        $this->assertSame('Erdarbeiten', $again->getSections()[0]->getLabel());
        $this->assertSame(2, $again->countItems());

        $first = $again->getItems()[0];
        $this->assertSame('11.11.10', $first->getReference());
        $this->assertSame('51.300', $first->getQuantity());
        $this->assertSame('m2', $first->getUnit());
        $this->assertSame('Boden loesen', $first->getShortText());
        // Der 1/10-Cent überlebt die eigene Spalte im Satz.
        $this->assertSame('4.9530', $first->getUnitPrice()?->getAmount());
        $this->assertSame('254.09', (new GaebCalculator)->documentTotal($again)->getAmount());
    }

    /** Die Angebotsabgabe trägt nur Ordnungszahl und Preis — keine Texte. */
    public function test_bid_carries_prices_without_texts(): void {
        $written = $this->generator->generate($this->boq(), GaebPhase::Bid);

        $this->assertStringNotContainsString("\r\n25", $written);
        $this->assertStringNotContainsString("\r\n21", $written);
        $this->assertStringContainsString("\r\n23", $written);

        $again = $this->parser->parse($written);
        $this->assertSame(2, $again->countItems());
        $this->assertSame('4.9530', $again->getItems()[0]->getUnitPrice()?->getAmount());
    }

    /** Der Abschlusssatz nennt die Positionszahl — daran prüft der Leser die Datei. */
    public function test_closing_record_states_the_item_count(): void {
        $written = $this->generator->generate($this->boq(), GaebPhase::RequestForBid);

        $this->assertSame(2, $this->parser->statedItemCount($written));
        $this->assertSame(2, $this->parser->parse($written)->countItems());
    }

    /**
     * @param  list<GaebItem>     $items
     * @param  list<GaebSection>  $sections
     */
    private function document(array $items, array $sections = [], ?string $mask = null): GaebBoq {
        return new GaebBoq(projectName: 'Muster', sections: $sections, items: $items, ordinalMask: $mask);
    }

    /** @return array{string, GaebBoq} OZ-Maske des Eröffnungssatzes und das wieder gelesene Verzeichnis */
    private function written(GaebBoq $boq, GaebPhase $phase = GaebPhase::Award): array {
        $file = $this->generator->generate($boq, $phase);

        return [substr($file, 62, 9), $this->parser->parse($file)];
    }

    /** @return list<string> */
    private static function references(GaebBoq $boq): array {
        return array_map(static fn (GaebItem $item): string => $item->getReference(), $boq->getItems());
    }

    /**
     * N6-16: Die Maske folgt dem Verzeichnis; Gruppen und Index stehen in ihren Spalten.
     *
     * @param list<string> $references
     */
    #[DataProvider('ordinalNumbers')]
    public function test_the_mask_follows_the_document(string $mask, ?string $group, array $references): void {
        $items = array_map(static fn (string $reference): GaebItem => new GaebItem(
            reference: $reference,
            sectionReference: $group,
            quantity: '1.000',
            unitPrice: Money::of('2.00', CurrencyCode::Euro, 4),
        ), $references);
        [$written, $again] = $this->written($this->document($items, $group === null ? [] : [new GaebSection(reference: $group, label: 'Gruppe')]));

        $this->assertSame($mask, $written);
        $this->assertSame($references, self::references($again));
        foreach ($again->getItems() as $item) {
            $this->assertSame($group, $item->getSectionReference());
            $this->assertSame('2.0000', $item->getUnitPrice()?->getAmount());
        }
        $this->assertSame([], $this->generator->getLosses());
    }

    /** @return array<string, array{string, ?string, list<string>}> */
    public static function ordinalNumbers(): array {
        return [
            'übliche Maske' => ['1122PPPPI', '11.11', ['11.11.0010', '11.11.0020']],
            'ohne Gruppen' => ['PPPP00000', null, ['0010', '0020', '0100']],
            'eine Gruppenstufe' => ['11PPPP000', '01', ['01.0010', '01.0020']],
            'drei Gruppenstufen' => ['112233PPP', '01.02.03', ['01.02.03.010', '01.02.03.020']],
            'dreistellige Gruppen' => ['111222PPP', '001.002', ['001.002.010', '001.002.020']],
            'mit Index' => ['1122PPPPI', '01.02', ['01.02.0010', '01.02.0010.A', '01.02.0010.B']],
        ];
    }

    /** N6-16: Die Maske der Quelle gilt, solange alles hineinpasst. */
    public function test_the_mask_of_the_source_is_kept(): void {
        $items = [new GaebItem(reference: '1.02.30', sectionReference: '1.02', quantity: '1.000')];
        $sections = [new GaebSection(reference: '1'), new GaebSection(reference: '1.02', parentReference: '1')];

        $this->assertSame('1122PPPPI', $this->written($this->document($items, $sections, '1122PPPPI'))[0]);
        $this->assertSame('122PPPI00', $this->written($this->document($items, $sections, '122PPPI'))[0]);
        $this->assertSame(['1.02.30'], self::references($this->written($this->document($items, $sections, '122PPPI'))[1]));
    }

    /** N6-16: Zu lange Ordnungszahlen verlieren führende Nullen, nie eine Stufe - und das wird gesagt. */
    public function test_long_ordinal_numbers_lose_only_leading_zeros(): void {
        $items = [
            new GaebItem(reference: '001.002.003.0010', sectionReference: '001.002.003', quantity: '1.000'),
            new GaebItem(reference: '001.002.003.0020', sectionReference: '001.002.003', quantity: '2.000'),
        ];
        [$mask, $again] = $this->written($this->document($items));

        $this->assertSame('123PP0000', $mask);
        $this->assertSame(['1.2.3.10', '1.2.3.20'], self::references($again));
        $this->assertStringContainsString('ohne führende Nullen', implode("\n", (new GaebWriter)->lossesForGrid($this->document($items))));
    }

    /**
     * N6-16: Was auch so nicht passt, bricht ab - gekürzt zeigte es auf eine andere Position.
     *
     * @param list<string> $references
     */
    #[DataProvider('unfittingNumbers')]
    public function test_ordinal_numbers_that_do_not_fit_are_refused(array $references): void {
        $items = array_map(static fn (string $reference): GaebItem => new GaebItem(reference: $reference, quantity: '1.000'), $references);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Ordnungszahlen passen nicht in GAEB 90/');
        $this->generator->generate($this->document($items), GaebPhase::RequestForBid);
    }

    /** @return array<string, array{list<string>}> */
    public static function unfittingNumbers(): array {
        return [
            'zu viele Stellen' => [['100.200.300.4000']],
            'zu viele Stufen' => [['1.1.1.1.1.1']],
            'gekürzt nicht mehr eindeutig' => [['001.002.003.0010', '001.002.003.010']],
        ];
    }

    /** Eine vorgegebene Maske wird nicht stillschweigend ersetzt. */
    public function test_a_given_mask_has_to_fit(): void {
        $boq = $this->document([new GaebItem(reference: '01.0010', sectionReference: '01', quantity: '1.000')]);
        $this->assertSame('111PPPPP0', substr($this->generator->generate($boq, GaebPhase::Award, '111PPPPP'), 62, 9));

        $this->expectException(InvalidArgumentException::class);
        $this->generator->generate($boq, GaebPhase::Award, '11PPP');
    }

    /** N6-18: Das Minus steht vor dem Betrag, nicht zwischen den Ziffern. */
    public function test_negative_prices_survive(): void {
        $boq = $this->document([new GaebItem(
            reference: '11.11.0010',
            sectionReference: '11.11',
            quantity: '-3.500',
            unitPrice: Money::of('-12.3450', CurrencyCode::Euro, 4),
            totalPrice: Money::of('43.21', CurrencyCode::Euro, 4),
        )]);
        $file = $this->generator->generate($boq, GaebPhase::Award);

        $this->assertStringContainsString("\r\n2311110010 -00000012345 000000004321", $file);
        $item = $this->parser->parse($file)->getItems()[0];
        $this->assertSame('-3.500', $item->getQuantity());
        $this->assertSame('-12.3450', $item->getUnitPrice()?->getAmount());
        $this->assertSame('43.2100', $item->getTotalPrice()?->getAmount());
        $this->assertStringContainsString('2 negative Werte', implode("\n", $this->generator->getLosses()));
    }

    /** N6-18: Bedarfs-, Grund-, Wahl- und Stundenlohnpositionen haben ihre Spalten. */
    public function test_item_kinds_survive(): void {
        $item = static fn (string $number, GaebItemType $type, ?string $kind = null, ?string $group = null, ?int $no = null, bool $hourly = false): GaebItem => new GaebItem(
            reference: '11.11.' . $number,
            sectionReference: '11.11',
            type: $type,
            quantity: '1.000',
            unit: 'h',
            provisionKind: $kind,
            alternativeGroup: $group,
            alternativeNo: $no,
            hourlyItem: $hourly,
        );
        $items = [
            $item('0010', GaebItemType::Standard),
            $item('0020', GaebItemType::Optional, 'WithoutTotal'),
            $item('0030', GaebItemType::Optional, 'WithTotal'),
            $item('0040', GaebItemType::Base, null, '7', 0),
            $item('0050', GaebItemType::Alternative, null, '7', 1),
            $item('0060', GaebItemType::Standard, hourly: true),
        ];
        $file = $this->generator->generate($this->document($items), GaebPhase::RequestForBid);

        $columns = array_map(
            static fn (string $record): string => substr($record, 11, 7),
            array_values(array_filter(explode("\r\n", $file), static fn (string $record): bool => str_starts_with($record, '21')))
        );
        $this->assertSame(['NNN    ', 'NEN    ', 'NMN    ', 'GNN007 ', 'ANN0071', 'SNN    '], $columns);

        foreach ($this->parser->parse($file)->getItems() as $index => $again) {
            $this->assertSame($items[$index]->getType(), $again->getType());
            $this->assertSame($items[$index]->getProvisionKind(), $again->getProvisionKind());
            $this->assertSame($items[$index]->getAlternativeGroup(), $again->getAlternativeGroup());
            $this->assertSame($items[$index]->getAlternativeNo(), $again->getAlternativeNo());
            $this->assertSame($items[$index]->isHourlyItem(), $again->isHourlyItem());
        }
    }

    /** Ein Zuschlag nennt Satz und Grundlage hinter seinem Betrag, nicht als Einheitspreis. */
    public function test_a_markup_item_states_rate_and_base(): void {
        $boq = $this->document([
            new GaebItem(reference: '11.11.0010', sectionReference: '11.11', quantity: '10.000', unitPrice: Money::of('20.00', CurrencyCode::Euro, 4)),
            new GaebItem(
                reference: '11.11.0020',
                sectionReference: '11.11',
                type: GaebItemType::Markup,
                unitPrice: Money::of('12.50', CurrencyCode::Euro, 4),
                markupType: GaebMarkupType::AllInCategory,
            ),
        ]);
        $record = explode("\r\n", $this->generator->generate($boq, GaebPhase::Bid))[2];

        $this->assertSame('2311110020 ' . str_repeat(' ', 12) . ' 000000002500', substr($record, 0, 36));
        $this->assertSame('01250 000000020000', substr($record, 56, 18));
    }

    /** N6-18: Umbrüche und Steuerzeichen im Feldwert erzeugen keinen eigenen Satz. */
    public function test_line_breaks_in_labels_stay_inside_their_record(): void {
        $boq = $this->document(
            [new GaebItem(reference: '11.11.0010', sectionReference: '11.11', shortText: "Boden\r\n99 loesen\t", quantity: '1.000')],
            [new GaebSection(reference: '11.11', label: "Erd-\narbeiten")]
        );
        $file = $this->generator->generate($boq, GaebPhase::RequestForBid);

        foreach (array_filter(explode("\r\n", $file)) as $record) {
            $this->assertSame(80, strlen($record));
        }
        $again = $this->parser->parse($file);
        $this->assertSame('Erd- arbeiten', $again->getSections()[0]->getLabel());
        $this->assertSame('Boden 99 loesen', $again->getItems()[0]->getShortText());
    }

    /** N6-18: Was gerundet, gekürzt oder nicht darstellbar ist, wird genannt. */
    public function test_reductions_are_named(): void {
        $boq = $this->document([
            new GaebItem(reference: '11.11.0010', sectionReference: '11.11', quantity: '1.0005', unit: 'Pauschal'),
            new GaebItem(reference: '11.11.0020', sectionReference: '11.11', quantity: '123456789012.000', unit: 'St'),
        ]);
        $items = $this->parser->parse($this->generator->generate($boq, GaebPhase::RequestForBid))->getItems();

        $this->assertSame('1.001', $items[0]->getQuantity());
        $this->assertNull($items[1]->getQuantity());
        $losses = implode("\n", $this->generator->getLosses());
        $this->assertStringContainsString('1 Werte haben mehr Nachkommastellen', $losses);
        $this->assertStringContainsString('1 Werte sind keine Zahl oder zu groß', $losses);
        $this->assertStringContainsString('1 Einheiten sind länger', $losses);
    }

    /** Langtext beginnt hinter den Spalten der Textergänzung; ein langer Kurztext braucht mehrere Sätze. */
    public function test_texts_keep_their_words(): void {
        $short = trim(str_repeat('Kurztext mit vielen Worten ', 5));
        $long = trim(str_repeat('01A Langtext mit vielen Worten ', 5));
        $boq = $this->document([new GaebItem(reference: '11.11.0010', sectionReference: '11.11', shortText: $short, longText: $long, quantity: '1.000')]);
        $item = $this->parser->parse($this->generator->generate($boq, GaebPhase::RequestForBid))->getItems()[0];

        $this->assertSame($short, $item->getShortText());
        $this->assertSame($long, trim((string) preg_replace('/\s+/', ' ', (string) $item->getLongText())));
        $this->assertStringStartsWith('   01A Langtext', (string) $item->getLongText());
    }
}
