<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb2000ParserTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use ERechnungToolkit\Entities\Gaeb\{GaebItem, GaebSection};
use ERechnungToolkit\Enums\GaebItemType;
use ERechnungToolkit\Parsers\Gaeb2000Parser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the GAEB 2000 reader. The fixture follows the keyword syntax of the
 * published sample file; long texts are RTF there as well.
 */
class Gaeb2000ParserTest extends BaseTestCase {
    private Gaeb2000Parser $parser;

    protected function setUp(): void {
        parent::setUp();
        $this->parser = new Gaeb2000Parser;
    }

    private function sample(): string {
        return <<<'GAEB'
#begin[GAEB]
 #begin[GAEBInfo]
  [Version]1.1[end]
  [Zeichensatz]ANSI[end]
 #end[GAEBInfo]
 #begin[PrjInfo]
  [Name]Musterprojekt[end]
  [Wae]EUR[end]
 #end[PrjInfo]
 #begin[Vergabe]
  [DP]83[end]
  #begin[LV]
   #begin[LVInfo]
    #begin[LVGlied]
     [Typ]LVStufe[end]
     [Laenge]2[end]
    #end[LVGlied]
    #begin[LVGlied]
     [Typ]LVStufe[end]
     [Laenge]2[end]
    #end[LVGlied]
    #begin[LVGlied]
     [Typ]Position[end]
     [Laenge]4[end]
    #end[LVGlied]
   #end[LVInfo]
   #begin[LVBereich]
    [OZ]01[end]
    [Bez]Beispiele[end]
    #begin[LVBereich]
     [OZ]0101[end]
     [Bez]Erdarbeiten[end]
     #begin[Position]
      [OZ]01010001[end]
      [Menge]150[end]
      [ME]m2[end]
      #begin[Beschreibung]
       [Kurztext]Oberboden abtragen[end]
       [Langtext]{\rtf1{\fonttbl{\f0\fswiss Arial ;}}
Oberboden DIN 18300 abtragen,\par
seitlich lagern.\par}
       [end]
      #end[Beschreibung]
     #end[Position]
    #end[LVBereich]
   #end[LVBereich]
  #end[LV]
 #end[Vergabe]
#end[GAEB]
GAEB;
    }

    /** Verschachtelte Bereiche werden zur Abschnittshierarchie. */
    public function test_reads_nested_groups(): void {
        $boq = $this->parser->parse($this->sample());

        $this->assertSame('83', $boq->getPhaseCode());
        $this->assertSame('Musterprojekt', $boq->getProjectName());
        $this->assertSame('EUR', $boq->getCurrency()->value);

        $sections = $boq->getSections();
        $this->assertCount(2, $sections);
        $this->assertSame('01', $sections[0]->getReference());
        $this->assertNull($sections[0]->getParentReference());
        $this->assertSame('01.01', $sections[1]->getReference());
        $this->assertSame('01', $sections[1]->getParentReference());
    }

    /** Die Ordnungszahl kommt ungeteilt und wird über LVGlied zerlegt. */
    public function test_splits_the_ordinal_number_by_the_declared_levels(): void {
        $item = $this->parser->parse($this->sample())->getItems()[0];

        $this->assertSame('01.01.0001', $item->getReference());
        $this->assertSame('01.01', $item->getSectionReference());
        $this->assertSame('150', $item->getQuantity());
        $this->assertSame('m2', $item->getUnit());
    }

    /** Der Langtext ist RTF und wird zu lesbarem Text reduziert. */
    public function test_rtf_long_text_becomes_plain_text(): void {
        $item = $this->parser->parse($this->sample())->getItems()[0];

        $long = (string) $item->getLongText();
        $this->assertStringContainsString('Oberboden DIN 18300 abtragen', $long);
        $this->assertStringContainsString('seitlich lagern', $long);
        $this->assertStringNotContainsString('\\rtf', $long);
        $this->assertStringNotContainsString('fonttbl', $long);
        $this->assertSame('Oberboden abtragen', $item->getShortText());
    }

    public function test_rejects_content_without_objects(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse("kein GAEB 2000\n");
    }

    /** Ein Verzeichnis mit einer Gruppe um den angegebenen Inhalt. */
    private function around(string $content): string {
        return "#begin[GAEB]\n #begin[PrjInfo]\n  [Name]Muster[end]\n  [Wae]EUR[end]\n #end[PrjInfo]\n #begin[Vergabe]\n  [DP]83[end]\n  #begin[LV]\n"
            . "   #begin[LVBereich]\n    [OZ]01[end]\n    [Bez]Titel[end]\n{$content}\n   #end[LVBereich]\n  #end[LV]\n #end[Vergabe]\n#end[GAEB]\n";
    }

    private function item(string $fields): string {
        return "#begin[Position]\n[OZ]01.0010[end]\n{$fields}\n#end[Position]";
    }

    /** N6-19: Der RTF-Text wird zu dem Text, den die Textverarbeitung zeigt. */
    #[DataProvider('rtfTexts')]
    public function test_rtf_becomes_the_text_it_shows(string $rtf, string $expected): void {
        $item = $this->parser->parse($this->around($this->item("#begin[Beschreibung]\n[Langtext]{$rtf}\n[end]\n#end[Beschreibung]")))->getItems()[0];

        $this->assertSame($expected, $item->getLongText());
    }

    /** @return array<string, array{string, string}> */
    public static function rtfTexts(): array {
        return [
            'pard ist kein Absatz' => ['{\rtf1\ansi\pard Erste Zeile\par\pard\plain\fs20 Zweite Zeile\par}', "Erste Zeile\nZweite Zeile"],
            'Umlaut als Hexfolge' => ['{\rtf1\ansi Fl\\\'e4che r\\\'e4umen, 5 m\\\'b2}', "Fl\u{00E4}che r\u{00E4}umen, 5 m\u{00B2}"],
            'Unicode mit Ersatzzeichen' => ['{\rtf1\ansi Fl\u228?che \u8804?5}', "Fl\u{00E4}che \u{2264}5"],
            'Unicode ohne Ersatzzeichen' => ['{\rtf1\ansi\uc0 Fl\u228 che}', "Fl\u{00E4}che"],
            'Unicode mit zwei Ersatzzeichen' => ['{\rtf1\ansi\uc2 Fl\u228\\\'e4?che}', "Fl\u{00E4}che"],
            'negativer Codepunkt' => ['{\rtf1\ansi Symbol \u-3913?}', "Symbol \u{F0B7}"],
            'geschützte Zeichen' => ['{\rtf1\ansi C:\\\\Pfad \{offen\} 5\~m}', "C:\\Pfad {offen} 5 m"],
            'Schrift- und Farbtabelle' => ['{\rtf1\ansi{\fonttbl{\f0\fswiss Arial;}{\f1 Symbol;}}{\colortbl;\red0\green0\blue0;}{\*\generator Editor 1.0;}Text}', 'Text'],
            'Zeilenumbruch und Tabulator' => ['{\rtf1\ansi Eins\line Zwei\tab Drei}', "Eins\nZwei Drei"],
            'Umbruch der Datei ist keiner im Text' => ["{\\rtf1\\ansi Ein\nWort}", 'EinWort'],
        ];
    }

    /** N6-20: Ein Feld darf über mehrere Zeilen laufen. */
    public function test_a_field_may_span_lines(): void {
        $item = $this->parser->parse($this->around($this->item("[Menge]\n 12,500\n[end]\n[Kurztext]Boden\nloesen[end]\n[Langtext]Reiner Text\nzweite Zeile[end]")))->getItems()[0];

        $this->assertSame('12.500', $item->getQuantity());
        $this->assertSame('Boden loesen', $item->getShortText());
        $this->assertSame("Reiner Text\nzweite Zeile", $item->getLongText());
    }

    /** N6-20: Eine Gruppe ohne Bezeichnung ist trotzdem eine Gruppe. */
    public function test_a_group_needs_no_label(): void {
        $boq = $this->parser->parse($this->around("#begin[LVBereich]\n[OZ]01.02[end]\n#begin[Position]\n[OZ]01.02.0010[end]\n#end[Position]\n#end[LVBereich]"));

        $this->assertSame(['01', '01.02'], array_map(static fn (GaebSection $section): string => $section->getReference(), $boq->getSections()));
        $this->assertNull($boq->getSections()[1]->getLabel());
        $this->assertSame('01', $boq->getSections()[1]->getParentReference());
        $this->assertSame('01.02', $boq->getItems()[0]->getSectionReference());
    }

    /** N6-20: Zahlen des Formats, dieses Toolkits und mit Tausenderpunkten. */
    #[DataProvider('numbers')]
    public function test_reads_every_notation_of_a_number(string $written, ?string $price, int $warnings): void {
        $boq = $this->parser->parse($this->around($this->item("[EP]{$written}[end]")));

        $this->assertSame($price, $boq->getItems()[0]->getUnitPrice()?->getAmount());
        $this->assertCount($warnings, $boq->getWarnings());
    }

    /** @return array<string, array{string, ?string, int}> */
    public static function numbers(): array {
        return [
            'Komma' => ['4,953', '4.9530', 0],
            'Punkt' => ['4.95', '4.9500', 0],
            'Tausenderpunkt und Komma' => ['1.234,50', '1234.5000', 0],
            'mehrere Tausenderpunkte' => ['1.234.567', '1234567.0000', 0],
            'negativ' => ['-12,50', '-12.5000', 0],
            'keine Zahl' => ['auf Anfrage', null, 1],
            'leer' => ['', null, 0],
        ];
    }

    /** N6-20: Die Meldung nennt die Zeile der Position und das Feld, nicht den Inhalt. */
    public function test_the_warning_names_the_place(): void {
        $warnings = $this->parser->parse($this->around($this->item('[EP]auf Anfrage[end]')))->getWarnings();

        $this->assertSame(['Zeile 12: Das Feld EP ist keine Zahl und bleibt leer.'], $warnings);
    }

    /** N6-20: Ein nicht geschlossenes Feld verschluckt nicht den Rest der Datei. */
    public function test_an_open_field_ends_with_its_object(): void {
        $boq = $this->parser->parse($this->around($this->item('[Menge]5[end]' . "\n[ME]m2") . "\n#begin[Position]\n[OZ]01.0020[end]\n[Menge]7[end]\n#end[Position]"));

        $this->assertSame(['01.0010', '01.0020'], array_map(static fn (GaebItem $item): string => $item->getReference(), $boq->getItems()));
        $this->assertNull($boq->getItems()[0]->getUnit());
        $this->assertSame('7', $boq->getItems()[1]->getQuantity());
        $this->assertStringContainsString('Das Feld ME hat kein Ende', implode("\n", $boq->getWarnings()));
    }

    /** N6-20: Eine abgebrochene Datei sagt es. */
    public function test_a_truncated_file_is_reported(): void {
        $file = $this->around($this->item('[Menge]5[end]') . "\n#begin[Position]\n[OZ]01.0020[end]");
        $boq = $this->parser->parse(substr($file, 0, (int) strrpos($file, '#end[LVBereich]')));

        $this->assertSame(1, $boq->countItems());
        $this->assertStringContainsString('Die Datei bricht ab', implode("\n", $boq->getWarnings()));
        $this->assertSame([], $this->parser->parse($this->sample())->getWarnings());
    }

    /** N6-20: Text und Menge einer Unterbeschreibung gehören nicht der Position. */
    public function test_a_sub_description_keeps_its_fields(): void {
        $item = $this->parser->parse($this->around($this->item(
            "[Menge]5[end]\n[ME]m2[end]\n#begin[Beschreibung]\n[Kurztext]Leitposition[end]\n#end[Beschreibung]\n"
            . "#begin[UnterBeschr]\n[UbNr]01[end]\n[Menge]3[end]\n[ME]St[end]\n#begin[Beschreibung]\n[Kurztext]Teil[end]\n#end[Beschreibung]\n#end[UnterBeschr]"
        )))->getItems()[0];

        $this->assertSame('Leitposition', $item->getShortText());
        $this->assertSame('5', $item->getQuantity());
        $this->assertCount(1, $item->getSubDescriptions());
        $this->assertSame('3', $item->getSubDescriptions()[0]->getQuantity());
        $this->assertSame('St', $item->getSubDescriptions()[0]->getUnit());
    }

    /** N6-20: Hinweise und Positionsarten sind lesbar. */
    public function test_reads_notes_and_item_kinds(): void {
        $items = $this->parser->parse($this->around(
            "#begin[Hinweis]\n#begin[Beschreibung]\n[Langtext]Zum Titel[end]\n#end[Beschreibung]\n#end[Hinweis]\n"
            . $this->item("[ZZGruppeNr]3[end]\n[ZZLfdNr]1[end]")
            . "\n#begin[Position]\n[OZ]01.0020[end]\n[Bedarf]E[end]\n#end[Position]"
        ))->getItems();

        $this->assertSame([GaebItemType::Note, GaebItemType::Alternative, GaebItemType::Optional], array_map(static fn (GaebItem $item): GaebItemType => $item->getType(), $items));
        $this->assertSame('01.H01', $items[0]->getReference());
        $this->assertSame('Zum Titel', $items[0]->getLongText());
        $this->assertSame('3', $items[1]->getAlternativeGroup());
        $this->assertSame('WithoutTotal', $items[2]->getProvisionKind());
    }
}
