<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebWriterTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Generators;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebCatalogAssignment, GaebItem, GaebParty, GaebQuantitySplit, GaebSection, GaebSubDescription, GaebTextComplement};
use ERechnungToolkit\Enums\{GaebFormat, GaebItemType, GaebPhase};
use ERechnungToolkit\Generators\GaebWriter;
use ERechnungToolkit\Parsers\GaebReader;
use ERechnungToolkit\Validators\GaebSchemaValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for writing across the families. What GAEB 90 cannot carry has to be
 * named, not dropped in silence.
 */
class GaebWriterTest extends BaseTestCase {
    private GaebWriter $writer;

    protected function setUp(): void {
        parent::setUp();
        $this->writer = new GaebWriter;
    }

    private function richBoq(): GaebBoq {
        return new GaebBoq(
            projectName: 'Muster',
            items: [
                new GaebItem(
                    reference: '001.002.003.0010.A',
                    shortText: 'Lange Ordnungszahl',
                    quantity: '1.000',
                    unit: 'St',
                    unitPrice: Money::of('10.00', CurrencyCode::Euro, 4),
                    textComplements: [new GaebTextComplement(mark: '60', body: 'Fabrikat')],
                    unitPriceComponents: [Money::of('6.00', CurrencyCode::Euro, 4), Money::of('4.00', CurrencyCode::Euro, 4)],
                    changeOrderNo: '1',
                    catalogAssignments: [new GaebCatalogAssignment('KG', '310')],
                    quantitySplits: [new GaebQuantitySplit(quantity: '0.500')],
                ),
                new GaebItem(reference: '001.002.H01', type: GaebItemType::Note, longText: 'Hinweis'),
            ],
        );
    }

    /** Der Verlust wird benannt, mit Ursache und Anzahl. */
    public function test_names_what_the_grid_cannot_carry(): void {
        $result = $this->writer->write($this->richBoq(), GaebFormat::Gaeb90, GaebPhase::Award);

        $joined = implode("\n", $result['losses']);
        $this->assertStringContainsString('Ordnungszahlen sind länger', $joined);
        $this->assertStringContainsString('Textergänzungen', $joined);
        $this->assertStringContainsString('Einheitspreise', $joined);
        $this->assertStringContainsString('Katalogzuordnungen', $joined);
        $this->assertStringContainsString('Teilmengen', $joined);
        $this->assertStringContainsString('Nachtragspositionen', $joined);
        $this->assertStringContainsString('Hinweistexte', $joined);
        $this->assertNotSame('', $result['content']);
    }

    /** In die eigene Familie zurück gibt es nichts zu melden. */
    public function test_da_xml_reports_no_loss(): void {
        $result = $this->writer->write($this->richBoq(), GaebFormat::DaXml, GaebPhase::Award);

        $this->assertSame([], $result['losses']);
        $this->assertSame(GaebFormat::DaXml, (new GaebReader)->detect($result['content']));
    }

    /** GAEB 2000 trägt mehr als das Raster, aber nicht die Zusätze von DA XML. */
    public function test_keyword_format_names_its_own_gaps(): void {
        $result = $this->writer->write($this->richBoq(), GaebFormat::Gaeb2000, GaebPhase::Award);

        $joined = implode("\n", $result['losses']);
        $this->assertStringContainsString('Textergänzungen', $joined);
        $this->assertStringContainsString('Katalogzuordnungen', $joined);
        // Die lange Ordnungszahl ist hier kein Problem - anders als im Raster.
        $this->assertStringNotContainsString('Ordnungszahlen sind länger', $joined);
        $this->assertSame(GaebFormat::Gaeb2000, (new GaebReader)->detect($result['content']));
    }

    /** Eine unbekannte Familie lässt sich nicht schreiben. */
    public function test_unknown_target_is_refused(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->writer->write($this->richBoq(), GaebFormat::Unknown, GaebPhase::Award);
    }

    private function umlautBoq(): GaebBoq {
        return new GaebBoq(
            projectName: "Gel\u{00E4}nde S\u{00FC}d",
            sections: [new GaebSection(reference: '01.02', label: "B\u{00F6}schung")],
            items: [new GaebItem(
                reference: '01.02.0010',
                sectionReference: '01.02',
                shortText: "Fl\u{00E4}che r\u{00E4}umen",
                longText: "   Oberfl\u{00E4}che s\u{00E4}ubern, Gr\u{00F6}\u{00DF}e 5 m\u{00B2}",
                quantity: '12.000',
                unit: "m\u{00B2}",
            )],
        );
    }

    /** N6-17: Die Datei liegt in der Codepage der Familie, mit einem Byte je Spalte. */
    #[DataProvider('codepages')]
    public function test_content_uses_the_code_page_of_the_family(GaebFormat $format, string $label): void {
        $result = $this->writer->write($this->umlautBoq(), $format, GaebPhase::RequestForBid);

        $this->assertStringContainsString($label, $result['content']);
        $this->assertFalse(mb_check_encoding($result['content'], 'UTF-8'));
        if ($format === GaebFormat::Gaeb90) {
            foreach (array_filter(explode("\r\n", $result['content'])) as $record) {
                $this->assertSame(80, strlen($record));
            }
        }

        $again = (new GaebReader)->read($result['content']);
        $item = $again->getItems()[0];
        $this->assertSame("B\u{00F6}schung", $again->getSections()[count($again->getSections()) - 1]->getLabel());
        $this->assertSame("Fl\u{00E4}che r\u{00E4}umen", $item->getShortText());
        $this->assertSame("Oberfl\u{00E4}che s\u{00E4}ubern, Gr\u{00F6}\u{00DF}e 5 m\u{00B2}", trim((string) $item->getLongText()));
        $this->assertSame('12.000', $item->getQuantity());
        $this->assertSame("m\u{00B2}", $item->getUnit());
        $this->assertSame([], $result['losses']);
    }

    /** @return array<string, array{GaebFormat, string}> */
    public static function codepages(): array {
        return [
            'GAEB 90 in CP850' => [GaebFormat::Gaeb90, "12B\x94schung"],
            'GAEB 2000 in CP1252' => [GaebFormat::Gaeb2000, "[Bez]B\xF6schung[end]"],
        ];
    }

    /** N6-17: Was die Codepage nicht kennt, wird ersetzt und genannt - ohne die Spalten zu verschieben. */
    public function test_characters_outside_the_code_page_are_named(): void {
        $boq = new GaebBoq(items: [new GaebItem(reference: '0010', shortText: "Rohr \u{2205} 50 \u{2013} Stahl", quantity: '3.000', unit: 'm')]);
        $result = $this->writer->write($boq, GaebFormat::Gaeb90, GaebPhase::RequestForBid);
        $item = (new GaebReader)->read($result['content'])->getItems()[0];

        $this->assertSame('Rohr ? 50 - Stahl', $item->getShortText());
        $this->assertSame('3.000', $item->getQuantity());
        $this->assertSame(['1 Zeichen kennt die Codepage 850 nicht; dort steht ein Fragezeichen.'], $result['losses']);
    }

    /** N6-18: Ein Angebot aus GAEB 90 kennt keine Gruppen; in DA XML fehlten seine Positionen. */
    public function test_a_bid_without_groups_reaches_da_xml(): void {
        $bid = new GaebBoq(
            phaseCode: '84',
            projectName: 'Muster',
            items: [
                new GaebItem(reference: '01.02.0010', sectionReference: '01.02', unitPrice: Money::of('5.00', CurrencyCode::Euro, 4), totalPrice: Money::of('50.00', CurrencyCode::Euro, 4)),
                new GaebItem(reference: '01.02.0020.A', sectionReference: '01.02', unitPrice: Money::of('6.00', CurrencyCode::Euro, 4), totalPrice: Money::of('60.00', CurrencyCode::Euro, 4)),
            ],
        );
        $result = $this->writer->write($bid, GaebFormat::DaXml, GaebPhase::Bid, '2026-01-01', new GaebParty('Muster Bau', 'Musterweg 1', '12345', 'Musterstadt'));
        $again = (new GaebReader)->read($result['content']);

        $this->assertSame(['01.02.0010', '01.02.0020.A'], array_map(static fn (GaebItem $item): string => $item->getReference(), $again->getItems()));
        $this->assertSame('6.0000', $again->getItems()[1]->getUnitPrice()?->getAmount());
        $this->assertSame(['01', '01.02'], array_map(static fn (GaebSection $section): string => $section->getReference(), $again->getSections()));
        $this->assertStringContainsString('<Type>Index</Type><Length>1</Length>', str_replace(["\n", ' '], '', $result['content']));
        $this->assertSame([], array_map(strval(...), (new GaebSchemaValidator)->validate($result['content'])));
    }

    /** N6-18: Zusätze, für die die älteren Familien keinen Platz haben, stehen in der Verlustliste. */
    #[DataProvider('olderFamilies')]
    public function test_dropped_additions_are_named(GaebFormat $format): void {
        $boq = new GaebBoq(
            items: [
                new GaebItem(reference: '01.0010', sectionReference: '01', quantity: '1', subDescriptions: [new GaebSubDescription('01', '2.000', 'm')]),
                new GaebItem(reference: '01.0020', sectionReference: '01', quantity: '1', quantityToBeDetermined: true, discountPercent: '3.00'),
                new GaebItem(reference: '01.0030', sectionReference: '01', quantity: '1', notApplicable: true, bidderComment: 'Kommentar'),
            ],
            preamble: ['Es gelten die Vertragsbedingungen.'],
        );

        $losses = implode("\n", $this->writer->write($boq, $format, GaebPhase::Award)['losses']);
        foreach (['Unterbeschreibungen', 'Menge beim Bieter', 'entfallene Positionen', 'Nachlass', 'Bieterkommentare', 'Vorbemerkungen'] as $what) {
            $this->assertStringContainsString($what, $losses);
        }

        // Die Angebotsabgabe trägt ohnehin nur Preise: dort geht nichts davon verloren.
        $this->assertStringNotContainsString('Vorbemerkungen', implode("\n", $this->writer->write($boq, $format, GaebPhase::Bid)['losses']));
    }

    /** @return array<string, array{GaebFormat}> */
    public static function olderFamilies(): array {
        return ['GAEB 90' => [GaebFormat::Gaeb90], 'GAEB 2000' => [GaebFormat::Gaeb2000]];
    }

    /** N6-18: Das Datum erreicht auch GAEB 2000. */
    public function test_the_date_reaches_the_keyword_format(): void {
        $this->assertStringContainsString('[Datum]24.12.2026[end]', $this->writer->write($this->umlautBoq(), GaebFormat::Gaeb2000, GaebPhase::RequestForBid, '2026-12-24')['content']);
    }

    /** Eine Unterbeschreibung ohne eigenen Text hat in DA XML trotzdem ihre Pflichtangabe. */
    public function test_sub_descriptions_stay_valid_in_da_xml(): void {
        $boq = new GaebBoq(projectName: 'Muster', items: [
            new GaebItem(reference: '0010', shortText: 'Wand', longText: 'Wand stellen', quantity: '1.000', unit: 'm2', subDescriptions: [new GaebSubDescription('01', '2.000', 'm')]),
        ]);
        $content = $this->writer->write($boq, GaebFormat::DaXml, GaebPhase::RequestForBid, '2026-01-01')['content'];

        $this->assertSame([], array_map(strval(...), (new GaebSchemaValidator)->validate($content)));
        $this->assertSame('2', (new GaebReader)->read($content)->getItems()[0]->getSubDescriptions()[0]->getQuantity());
    }
}
