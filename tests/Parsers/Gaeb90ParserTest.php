<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb90ParserTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use ERechnungToolkit\Entities\Gaeb\GaebItem;
use ERechnungToolkit\Enums\GaebItemType;
use ERechnungToolkit\Helper\Gaeb\GaebCalculator;
use ERechnungToolkit\Parsers\Gaeb90Parser;
use InvalidArgumentException;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the GAEB 90 reader. The fixtures follow the published record layout
 * (80 characters, running number in columns 75 to 80) and are self-authored -
 * the column positions were verified against the public GAEB test files.
 */
class Gaeb90ParserTest extends BaseTestCase {
    private Gaeb90Parser $parser;

    protected function setUp(): void {
        parent::setUp();
        $this->parser = new Gaeb90Parser;
    }

    /** @param list<string> $bodies */
    private function file(array $bodies): string {
        $out = '';
        foreach ($bodies as $i => $body) {
            $out .= str_pad(substr($body, 0, 74), 74) . str_pad((string) ($i + 1), 6, '0', STR_PAD_LEFT) . "\r\n";
        }

        return $out;
    }

    /** Eröffnungssatz: Phase in Spalte 11-12, OZ-Maske ab Spalte 63. */
    private function opening(string $phase): string {
        return str_pad('00', 10) . $phase . str_pad('Musterprojekt', 50) . '1122PPPPI90';
    }

    private function award(): string {
        return $this->file([
            $this->opening('83'),
            '1111       N',
            '12Erdarbeiten',
            '211111  10 NNN         00000051300m2  ',
            '25Boden loesen',
            '26   Oberboden abtragen und seitlich lagern',
            '211111  20 NNN         00000002000St  ',
            '25Schacht setzen',
            '99                                                                   00002',
        ]);
    }

    /** Gruppen, Positionen, Mengen und Texte kommen aus dem festen Raster. */
    public function test_reads_groups_items_and_texts(): void {
        $boq = $this->parser->parse($this->award());

        $this->assertSame('83', $boq->getPhaseCode());
        $this->assertCount(1, $boq->getSections());
        $this->assertSame('Erdarbeiten', $boq->getSections()[0]->getLabel());

        $items = $boq->getItems();
        $this->assertCount(2, $items);
        $this->assertSame('11.11.10', $items[0]->getReference());
        $this->assertSame('51.300', $items[0]->getQuantity());
        $this->assertSame('m2', $items[0]->getUnit());
        $this->assertSame('Boden loesen', $items[0]->getShortText());
        $this->assertStringContainsString('Oberboden abtragen', (string) $items[0]->getLongText());
    }

    /** Der Abschlusssatz nennt die Positionszahl — daran prüft sich der Leser. */
    public function test_closing_record_states_the_item_count(): void {
        $this->assertSame(2, $this->parser->statedItemCount($this->award()));
        $this->assertSame(2, $this->parser->parse($this->award())->countItems());
    }

    /**
     * Die Angebotsabgabe trägt keine Positionssätze, nur Ordnungszahl und Preis
     * — und der Einheitspreis führt eine elfte Stelle für den 1/10-Cent.
     */
    public function test_bid_file_carries_prices_only(): void {
        $bid = $this->file([
            $this->opening('84'),
            '231111  10  00000004953 000000254089',
            '99                                                                   00001',
        ]);

        $boq = $this->parser->parse($bid);
        $items = $boq->getItems();

        $this->assertCount(1, $items);
        $this->assertSame('11.11.10', $items[0]->getReference());
        $this->assertSame('4.9530', $items[0]->getUnitPrice()?->getAmount());
        $this->assertSame('2540.8900', $items[0]->getTotalPrice()?->getAmount());
        $this->assertSame('2540.89', (new GaebCalculator)->documentTotal($boq)->getAmount());
    }

    /**
     * Der Bereich 70–89 ist in GAEB 90 herstellerfrei; manche Systeme legen
     * dort Kostengruppen ab. Geraten wird nichts — aber wer eine Datei
     * einliest, soll erfahren, dass sie etwas trägt, das hier niemand deutet.
     */
    public function test_vendor_record_types_are_reported_instead_of_swallowed(): void {
        $content = $this->file([
            $this->opening('83'),
            '211111  10 NNN         00000051300m2  ',
            '25Boden loesen',
            // Herstellerfreier Satz - Inhalt unbekannt, Existenz meldenswert.
            '751111  10 KG310',
            '99                                                                   00001',
        ]);

        $unknown = $this->parser->unknownRecordTypes($content);
        $this->assertSame(['75' => 1], $unknown);
        $this->assertSame(['75' => 1], $this->parser->vendorRecordTypes($content));

        // Und der Rest der Datei wird davon nicht gestört.
        $boq = $this->parser->parse($content);
        $this->assertSame(1, $boq->countItems());
    }

    /** Bekannte Satzarten tauchen in der Meldung nicht auf. */
    public function test_known_record_types_are_not_reported(): void {
        $this->assertSame([], $this->parser->unknownRecordTypes($this->award()));
    }

    public function test_rejects_content_without_records(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->parse("   \n\n");
    }

    /**
     * Zeilenart 24 eröffnet eine Unterbeschreibung mit eigener Nummer, Menge
     * und Einheit. Ihr Kurztext gehört ihr - er überschrieb bislang den der
     * Position, sodass „Einfachfenster Kiefer" als „Schlußbeschichtung"
     * ankam.
     */
    public function test_sub_descriptions_keep_their_own_text(): void {
        $grid = implode("\r\n", [
            $this->pad('00   83') . '1122PPPPI',
            $this->pad('11001'),
            $this->pad('12Fenster'),
            $this->pad('21001 0010 NNL    X    00000017000St'),
            $this->pad('25Einfachfenster Kiefer'),
            $this->pad('26   Langtext der Position'),
            $this->pad('2401 00000025000St    18505326001011211'),
            $this->pad('25Erneuerungsbeschichtung'),
            $this->pad('26   Langtext der Unterbeschreibung'),
            $this->pad('99'),
        ]) . "\r\n";

        $item = (new Gaeb90Parser)->parse($grid)->getItems()[0];

        // Der Text der Position bleibt ihrer.
        $this->assertSame('Einfachfenster Kiefer', $item->getShortText());
        // Die Einrückung der Langtextzeilen bleibt erhalten - sie ist Teil des
        // Textbilds, das die Vergabestelle so gesetzt hat.
        $this->assertStringContainsString('Langtext der Position', (string) $item->getLongText());
        $this->assertStringNotContainsString('Unterbeschreibung', (string) $item->getLongText());

        $this->assertCount(1, $item->getSubDescriptions());
        $sub = $item->getSubDescriptions()[0];
        $this->assertSame('01', $sub->getNo());
        $this->assertSame('25.000', $sub->getQuantity());
        $this->assertSame('St', $sub->getUnit());
    }

    /** Füllt einen Satz auf die feste Breite auf. */
    private function pad(string $record): string {
        return $record . str_repeat(' ', max(0, 80 - mb_strlen($record)));
    }

    /**
     * Hinweistexte (20) sind eigene Einträge wie `Remark` in DA XML; das
     * Gruppenende (31) schließt die Gruppe, ein folgender Hinweis gehört der
     * Gruppe darüber. Bis 0.18 hingen ihre Texte am Langtext der Position
     * davor - in den amtlichen Prüfdateien 24 bis 25 von gut 30 Hinweisen.
     */
    public function test_notes_keep_their_text_and_group_ends_close_the_group(): void {
        $boq = $this->parser->parse($this->file([
            'T0',
            'T1     V E R T R A G L I C H E   R E G E L U N G E N',
            'T1 Zahlung binnen 30 Tagen.',
            'T0',
            'T1 Gewaehrleistung nach VOB/B.',
            'T9',
            $this->opening('81'),
            '20',
            '26   Hinweis vor allen Gruppen',
            '1111       N',
            '12Erdarbeiten',
            '211111  10 NNN         00000051300m2  ',
            '25Boden loesen',
            '26   Oberboden abtragen',
            '311111',
            '20',
            '25Hinweis zur naechsten Gruppe',
            '26   Der folgende Abschnitt ist optional.',
            '1112       N',
            '12Kanal',
            '411112Ausfuehrungsbeschreibung Kanal',
            '42  18803465202',
            '25Fremder Kurztext',
            '26   Fremder Langtext',
            '211112  10 NNN         00000002000St  ',
            '25Schacht setzen',
            '99                                                                   00002',
        ]));

        $items = $boq->getItems();
        $this->assertSame(['H01', '11.11.10', '11.H01', '11.12.10'], array_map(static fn ($i): string => $i->getReference(), $items));
        $this->assertSame(\ERechnungToolkit\Enums\GaebItemType::Note, $items[0]->getType());
        $this->assertNull($items[0]->getSectionReference());
        $this->assertStringContainsString('Hinweis vor allen Gruppen', (string) $items[0]->getLongText());

        $this->assertSame('Boden loesen', $items[1]->getShortText());
        $this->assertSame('   Oberboden abtragen', $items[1]->getLongText(), 'Der Hinweis nach dem Gruppenende gehört nicht der Position.');

        $this->assertSame('11', $items[2]->getSectionReference());
        $this->assertSame('Hinweis zur naechsten Gruppe', $items[2]->getShortText());
        $this->assertStringContainsString('optional', (string) $items[2]->getLongText());

        $this->assertSame('Schacht setzen', $items[3]->getShortText());
        $this->assertNull($items[3]->getLongText(), 'Texte eines nicht gedeuteten Blocks (41/42) gehören keiner Position.');

        $this->assertCount(2, $boq->getPreamble());
        $this->assertStringContainsString('Zahlung binnen 30 Tagen.', $boq->getPreamble()[0]);
        $this->assertStringContainsString('Gewaehrleistung nach VOB/B.', $boq->getPreamble()[1]);

        $this->assertSame(['41' => 1, '42' => 1], $this->parser->unknownRecordTypes($this->file([
            $this->opening('81'), 'T0', 'T1 x', 'T9', '20', '311111', '411112x', '42  1', '99',
        ])));
    }

    /** Eröffnungssatz mit freier OZ-Maske. */
    private function masked(string $phase, string $mask): string {
        return str_pad('00', 10) . $phase . str_pad('Musterprojekt', 50) . str_pad($mask, 9, '0') . '90';
    }

    /** nach-08: Die zweite Position unter derselben Ordnungszahl überschrieb die erste. */
    public function test_a_second_item_with_the_same_number_is_refused(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Satz 4 führt eine zweite Position unter derselben Ordnungszahl/');
        $this->parser->parse($this->file([
            $this->opening('83'),
            '21111100101NNN         00000051300m2  ',
            '25Boden loesen',
            '21111100101NNN         00000001000St  ',
        ]));
    }

    public function test_a_second_price_with_the_same_number_is_refused(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Satz 3 führt eine zweite Preiszeile/');
        $this->parser->parse($this->file([
            $this->opening('84'),
            '2311110010 00000004953 000000025409',
            '2311110010 00000009999 000000099999',
        ]));
    }

    /** nach-08: Positionsart, Bedarfsart, Gruppe und laufende Nummer stehen in den Spalten 12 bis 18. */
    public function test_reads_the_kind_of_an_item(): void {
        $items = $this->parser->parse($this->file([
            $this->opening('83'),
            '2111110010 NNN         00000001000St  ',
            '2111110020 NEN         00000001000St  ',
            '2111110030 NMN         00000001000St  ',
            '2111110040 GNN007      00000001000St  ',
            '2111110050 ANN0072     00000001000St  ',
            '2111110060 SNN         00000001000h   ',
        ]))->getItems();

        $this->assertSame(
            [GaebItemType::Standard, GaebItemType::Optional, GaebItemType::Optional, GaebItemType::Base, GaebItemType::Alternative, GaebItemType::Standard],
            array_map(static fn (GaebItem $item): GaebItemType => $item->getType(), $items)
        );
        $this->assertSame([null, 'WithoutTotal', 'WithTotal', null, null, null], array_map(static fn (GaebItem $item): ?string => $item->getProvisionKind(), $items));
        $this->assertSame([null, null, null, '7', '7', null], array_map(static fn (GaebItem $item): ?string => $item->getAlternativeGroup(), $items));
        $this->assertSame([null, null, null, 0, 2, null], array_map(static fn (GaebItem $item): ?int => $item->getAlternativeNo(), $items));
        $this->assertSame([false, false, false, false, false, true], array_map(static fn (GaebItem $item): bool => $item->isHourlyItem(), $items));
    }

    /** N6-18: Das Minus steht vor dem Betrag; die alte Schreibweise dieses Toolkits bleibt lesbar. */
    public function test_reads_negative_prices(): void {
        $items = $this->parser->parse($this->file([
            $this->opening('84'),
            '2311110010 -00000012345-000000004321',
            '2311110020 00000-1235  00000000-4321',
            '2311110030 00000012345 000000004321',
        ]))->getItems();

        $this->assertSame('-12.3450', $items[0]->getUnitPrice()?->getAmount());
        $this->assertSame('-43.2100', $items[0]->getTotalPrice()?->getAmount());
        $this->assertSame('-12.3500', $items[1]->getUnitPrice()?->getAmount());
        $this->assertSame('-43.2100', $items[1]->getTotalPrice()?->getAmount());
        $this->assertSame('123.4500', $items[2]->getUnitPrice()?->getAmount());
    }

    /** N6-18: Was keine Zahl ist, bleibt leer und wird mit Satz und Feld genannt - ohne den Inhalt. */
    public function test_unreadable_numbers_are_reported(): void {
        $boq = $this->parser->parse($this->file([
            $this->opening('86'),
            '2111110010 NNN         0000X051300m2  ',
            '2311110010 0000X04953  000000025409',
            '2311110099 00000004953 000000025409',
        ]));

        $this->assertNull($boq->getItems()[0]->getQuantity());
        $this->assertNull($boq->getItems()[0]->getUnitPrice());
        $this->assertSame('254.0900', $boq->getItems()[0]->getTotalPrice()?->getAmount());
        $this->assertEqualsCanonicalizing([
            'Satz 3: Das Feld Einheitspreis ist keine Zahl und bleibt leer.',
            'Satz 2: Das Feld Menge ist keine Zahl und bleibt leer.',
            '1 Preissätze nennen eine Ordnungszahl, zu der die Datei keine Position führt.',
        ], $boq->getWarnings());
    }

    /** Gegenprobe: Eine gewöhnliche Datei liest sich ohne Meldung. */
    public function test_a_plain_file_has_no_warnings(): void {
        $this->assertSame([], $this->parser->parse($this->award())->getWarnings());
        $this->assertSame('1122PPPPI', $this->parser->parse($this->award())->getOrdinalMask());
    }

    /** N6-16: Eine Position mit Index gehört zur Gruppe, nicht zur Position ohne Index. */
    public function test_the_mask_decides_the_group(): void {
        $items = $this->parser->parse($this->file([
            $this->masked('83', '112233PPI'),
            '21010203 1 NNN         00000001000St  ',
            '21010203 1ANNN         00000001000St  ',
        ]))->getItems();

        $this->assertSame(['01.02.03.1', '01.02.03.1.A'], array_map(static fn (GaebItem $item): string => $item->getReference(), $items));
        $this->assertSame(['01.02.03', '01.02.03'], array_map(static fn (GaebItem $item): ?string => $item->getSectionReference(), $items));
    }

    /** Ältere Dateien schreiben einen Hinweis als Satz 21 der Art H ohne Ordnungszahl. */
    public function test_an_item_record_without_number_is_a_note(): void {
        $items = $this->parser->parse($this->file([
            $this->opening('85'),
            '1111       N',
            '21         NNH',
            '26   Hinweis zum Titel',
            '2111110010 NNN         00000001000St  ',
        ]))->getItems();

        $this->assertSame(['11.H01', '11.11.0010'], array_map(static fn (GaebItem $item): string => $item->getReference(), $items));
        $this->assertSame(GaebItemType::Note, $items[0]->getType());
        $this->assertSame('Hinweis zum Titel', trim((string) $items[0]->getLongText()));
    }

    /** Ein Kurztext über mehrere Sätze ist ein Text; die Nummer der Textergänzung gehört nicht dazu. */
    public function test_a_short_text_may_take_several_records(): void {
        $item = $this->parser->parse($this->file([
            $this->opening('83'),
            '2111110010 NNN         00000001000St  ',
            '25' . str_pad('Boden loesen und', 70) . '01',
            '25seitlich lagern 24',
        ]))->getItems()[0];

        $this->assertSame('Boden loesen und seitlich lagern 24', $item->getShortText());
    }

    /** Ein Zuschlag bleibt eine Position mit Betrag und wird genannt. */
    public function test_a_markup_item_is_named(): void {
        $boq = $this->parser->parse($this->file([
            $this->opening('86'),
            '2111110010 NNN     Z   00000001000St  ',
            '2311110010             000000025409',
        ]));

        $this->assertSame(['Satz 2: Die Zuschlagsposition wird als Position mit festem Betrag gelesen.'], $boq->getWarnings());
        $this->assertSame('254.09', (new GaebCalculator)->documentTotal($boq)->getAmount());
    }
}
