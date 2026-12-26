<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebTakeoffCalculatorTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Helper;

use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebTakeoffLine};
use ERechnungToolkit\Helper\Gaeb\{GaebExpression, GaebTakeoffCalculator};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the REB arithmetic. Every expected figure is computed by hand:
 * values carry three decimals, angles are gon.
 */
class GaebTakeoffCalculatorTest extends BaseTestCase {
    private GaebTakeoffCalculator $calculator;

    protected function setUp(): void {
        parent::setUp();
        $this->calculator = new GaebTakeoffCalculator;
    }

    /** @param list<string> $values */
    private function line(string $formula, array $values, string $kind = ' ', ?string $factor = null): GaebTakeoffLine {
        return new GaebTakeoffLine(kind: $kind, factor: $factor, formula: $formula, values: $values, address: '0001B0');
    }

    /** Rechteck: 3,250 m x 1,250 m = 4,0625 m². */
    public function test_rectangle_and_volume(): void {
        $this->assertEqualsWithDelta(4.0625, (float) $this->calculator->line($this->line('04', ['3250', '1250'])), 0.0001);
        $this->assertEqualsWithDelta(8.125, (float) $this->calculator->line($this->line('04', ['3250', '1250', '2000'])), 0.0001);
    }

    /** Dreieck aus Grundseite und Höhe: 12,330 x 4,560 / 2. */
    public function test_triangle_from_base_and_height(): void {
        $this->assertEqualsWithDelta(28.1124, (float) $this->calculator->line($this->line('01', ['12330', '4560'])), 0.0001);
    }

    /** Trapez: (2,330 + 2,850) / 2 x 1,250. */
    public function test_trapezium(): void {
        $this->assertEqualsWithDelta(3.2375, (float) $this->calculator->line($this->line('05', ['2330', '2850', '1250'])), 0.0001);
    }

    /** Prisma mit drei Höhen: 4 x 3 x (2+2+2) / 6. */
    public function test_prism_with_three_heights(): void {
        $line = $this->line('13', ['4000', '3000', '2000', '2000', '2000']);
        $this->assertEqualsWithDelta(12.0, (float) $this->calculator->line($line), 0.0001);
    }

    /**
     * Pyramidenstümpfe teilen den Zähler (2AB + 2ab + Ab + aB) · H und
     * unterscheiden sich nur im Nenner: 12 beim Dreieck, 6 beim Rechteck.
     * (2·12 + 2·2 + 4 + 6) · 6 = 228.
     */
    public function test_truncated_pyramids(): void {
        $values = ['4000', '3000', '6000', '2000', '1000'];
        $this->assertEqualsWithDelta(19.0, (float) $this->calculator->line($this->line('14', $values)), 0.0001);
        $this->assertEqualsWithDelta(38.0, (float) $this->calculator->line($this->line('15', $values)), 0.0001);
    }

    /** Deckfläche 0 macht den Stumpf zur vollen Pyramide: 12 x 6 / 3 = 24. */
    public function test_truncated_pyramid_without_top_is_a_full_pyramid(): void {
        $line = $this->line('15', ['4000', '3000', '6000', '0', '0']);
        $this->assertEqualsWithDelta(24.0, (float) $this->calculator->line($line), 0.0001);
    }

    /**
     * Koordinatenformeln laufen über mehrere Sätze bis zum abschließenden `=`;
     * die offene Kette (0|0) -> (10|0) -> (10|10) -> (0|10) misst 30 m.
     */
    public function test_polygon_length_spans_several_lines(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '21', values: ['0', '0', '10000', '0']),
            new GaebTakeoffLine(formula: '21', values: ['10000', '10000', '0', '10000'], closesResult: true),
        ]);

        $this->assertEqualsWithDelta(30.0, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /** Dieselben vier Punkte als geschlossenes Vieleck: 10 x 10 = 100 m². */
    public function test_gauss_area_over_coordinates(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '22', values: ['0', '0', '10000', '0']),
            new GaebTakeoffLine(formula: '22', values: ['10000', '10000', '0', '10000'], closesResult: true),
        ]);

        $this->assertEqualsWithDelta(100.0, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /** Ein einzelner Wert am Ende ist die Dicke und macht die Fläche zum Körper. */
    public function test_gauss_area_with_thickness_becomes_a_volume(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '22', values: ['0', '0', '10000', '0']),
            new GaebTakeoffLine(formula: '22', values: ['10000', '10000', '0', '10000', '500'], closesResult: true),
        ]);

        $this->assertEqualsWithDelta(50.0, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /**
     * Formel 25 nach REB: je Station ein Trapez `F = (a+b)/2 · h`, zwischen den
     * Stationen die Trapezregel. Werte der BVBS-Prüfdatei:
     * F = 5,0625 / 4,2435 / 5,109 bei 750, 760 und 770 m
     * -> 10·(5,0625+4,2435)/2 + 10·(4,2435+5,109)/2 = 93,2925.
     */
    public function test_stationed_trapezoidal_profiles(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '25', values: ['750000', '4500', '1250', '1000']),
            new GaebTakeoffLine(formula: '25', values: ['760000', '4100', '1120', '0950']),
            new GaebTakeoffLine(formula: '25', values: ['770000', '3900', '1400', '1220'], closesResult: true),
        ]);

        $this->assertEqualsWithDelta(93.2925, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /** Formel 23 nimmt die Flächen fertig entgegen: 25 m x (100 + 60) / 2. */
    public function test_cross_section_profiles(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '23', values: ['12000', '100000']),
            new GaebTakeoffLine(formula: '23', values: ['37000', '60000'], closesResult: true),
        ]);

        $this->assertEqualsWithDelta(2000.0, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /**
     * Der Rechenansatz trägt sein Vorzeichen **vor** dem Wert; weil die Felder
     * rechtsbündig stehen, liegen Leerzeichen dazwischen. Das Vorzeichen des
     * ersten Wertes einer Folgezeile steht hinter dem letzten Feld der Zeile
     * davor und kommt als eigener Eintrag an.
     */
    public function test_plain_sum_carries_its_signs_across_lines(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '00', values: ['22700', '+ 24300', '- 31400', '+']),
            new GaebTakeoffLine(formula: '00', values: ['29900', '- 24700'], closesResult: true),
        ]);

        // 22,7 + 24,3 - 31,4 + 29,9 - 24,7 = 20,8
        $this->assertEqualsWithDelta(20.8, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /** Die freie Formel darf sich über mehrere Zeilen erstrecken (REB 2009: bis 20). */
    public function test_free_formula_spans_several_lines(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '91', values: ['(4,55 + 4,65 + 4,48 +']),
            new GaebTakeoffLine(formula: '91', values: ['4,52) / 2='], closesResult: true),
        ]);

        $this->assertEqualsWithDelta(9.1, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /**
     * Adressen gelten dokumentweit: Eine Position übernimmt die Zwischensumme
     * einer anderen (REB 23.003 Ausgabe 2009 - Verweise auf höhere Ordnungs-
     * zahlen sind ausdrücklich erlaubt).
     */
    public function test_addresses_reach_across_items(): void {
        $first = new GaebItem(reference: '001.0010', takeoffLines: [
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_SUBTOTAL, formula: '04', values: ['35000', '46000'], address: '0004K0'),
        ]);
        $second = new GaebItem(reference: '001.0020', takeoffLines: [
            new GaebTakeoffLine(formula: '91', values: ['0004K0='], address: '0005D0'),
        ]);
        $boq = new GaebBoq(items: [$first, $second]);

        $surveys = $this->calculator->document($boq);

        $this->assertEqualsWithDelta(1610.0, $surveys['001.0010']['quantity'], 0.0001);
        $this->assertEqualsWithDelta(1610.0, $surveys['001.0020']['quantity'], 0.0001);
    }

    /** Der Winkel steht in Gon: 100 Gon sind ein rechter Winkel. */
    public function test_triangle_with_angle_in_gon(): void {
        // 4 x 3 / 2 x sin(100 gon) = 6
        $this->assertEqualsWithDelta(6.0, (float) $this->calculator->line($this->line('02', ['4000', '3000', '100000'])), 0.0001);
    }

    /** Heron: 3-4-5 ergibt 6. */
    public function test_triangle_from_three_sides(): void {
        $this->assertEqualsWithDelta(6.0, (float) $this->calculator->line($this->line('03', ['3000', '4000', '5000'])), 0.0001);
    }

    public function test_pythagoras_root_and_means(): void {
        $this->assertEqualsWithDelta(5.0, (float) $this->calculator->line($this->line('20', ['3000', '4000'])), 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $this->calculator->line($this->line('30', ['9000'])), 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $this->calculator->line($this->line('31', ['2000', '3000', '4000'])), 0.0001);
        // Quadratisches Mittel von 3 und 4: sqrt((9+16)/2)
        $this->assertEqualsWithDelta(3.5355, (float) $this->calculator->line($this->line('32', ['3000', '4000'])), 0.0001);
    }

    /** Formel 00 addiert mit dem Vorzeichen, das hinter dem Wert steht. */
    public function test_plain_calculation_respects_the_trailing_sign(): void {
        $line = $this->line('00', ['22700+', '24300-', '31400+']);

        $this->assertEqualsWithDelta(29.8, (float) $this->calculator->line($line), 0.0001);
    }

    /** Ein negativer Faktor zieht ab - so verschwindet eine Tür aus der Wand. */
    public function test_negative_factor_subtracts(): void {
        $door = $this->line('04', ['2010', '0885'], ' ', '-2000');

        $this->assertEqualsWithDelta(-3.5577, (float) $this->calculator->line($door), 0.0001);
    }

    /** Kommentare und Hilfswerte bleiben aus der Menge heraus. */
    public function test_total_skips_comments_and_helpers(): void {
        $item = new GaebItem(reference: '001.0010', takeoffLines: [
            $this->line('', [], GaebTakeoffLine::KIND_COMMENT),
            $this->line('04', ['2000', '3000'], GaebTakeoffLine::KIND_HELPER),
            $this->line('04', ['2000', '3000']),
            $this->line('04', ['1000', '1000']),
        ]);

        $result = $this->calculator->total($item);

        $this->assertEqualsWithDelta(7.0, $result['quantity'], 0.0001);
        $this->assertSame(2, $result['lines']);
        $this->assertSame([], $result['skipped']);
    }

    /** Unbekannte Formeln werden benannt, nicht geraten. */
    public function test_unsupported_formulas_are_reported(): void {
        $item = new GaebItem(reference: '001.0010', takeoffLines: [
            $this->line('04', ['2000', '3000']),
            $this->line('23', ['12000', '106200']),
        ]);

        $result = $this->calculator->total($item);

        $this->assertEqualsWithDelta(6.0, $result['quantity'], 0.0001);
        $this->assertCount(1, $result['skipped']);
        $this->assertStringContainsString('Formel 23', $result['skipped'][0]);
    }

    /** Eine Koordinatengruppe ohne abschließendes `=` ist unvollständig. */
    public function test_unfinished_coordinate_group_is_reported(): void {
        $item = new GaebItem(reference: '001.0010', takeoffLines: [
            $this->line('04', ['2000', '3000']),
            new GaebTakeoffLine(formula: '22', values: ['0', '0', '10000', '0']),
        ]);

        $result = $this->calculator->total($item);

        $this->assertEqualsWithDelta(6.0, $result['quantity'], 0.0001);
        $this->assertCount(1, $result['skipped']);
        $this->assertStringContainsString('Abschluss', $result['skipped'][0]);
    }

    /** Die freie Formel rechnet einen Ausdruck mit Komma als Trennzeichen. */
    public function test_free_formula(): void {
        $line = $this->line('91', ['(4,55 + 5,12 + 5,12) * 2=']);

        $this->assertEqualsWithDelta(29.58, (float) $this->calculator->line($line), 0.0001);
        // Leerstellen sind zwischen den Teilen erlaubt (REB-VB 23.003, 2.1.4), auch zwischen Adresse und `=`.
        $this->assertSame(6.0, $this->calculator->line($this->line('91', ['0004F0 =']), ['0004F0' => 6.0]));
    }

    /** Der Ausdruck wird geparst, nicht ausgeführt. */
    public function test_expression_parser_handles_precedence_and_rejects_nonsense(): void {
        $parser = new GaebExpression;

        $this->assertEqualsWithDelta(14.0, $parser->evaluate('2 + 3 * 4'), 0.0001);
        $this->assertEqualsWithDelta(20.0, $parser->evaluate('(2 + 3) * 4'), 0.0001);
        $this->assertEqualsWithDelta(2.5, $parser->evaluate('5 / 2'), 0.0001);
        $this->assertEqualsWithDelta(9.0, $parser->evaluate('3 ^ 2'), 0.0001);
        $this->assertEqualsWithDelta(-1.5, $parser->evaluate('-1,5'), 0.0001);

        $this->expectException(InvalidArgumentException::class);
        $parser->evaluate('phpinfo()');
    }

    /**
     * Eine Aufmaßzeile greift auf das Ergebnis einer früheren zu — über deren
     * Adresse. So wird ein Hilfswert einmal gerechnet und mehrfach benutzt.
     */
    public function test_lines_refer_back_to_earlier_results(): void {
        $helper = new GaebTakeoffLine(
            kind: GaebTakeoffLine::KIND_HELPER,
            formula: '04',
            values: ['2000', '3000'],
            address: '0004F0',
        );
        // Höhe aus dem Hilfswert (6,0) mal Länge 2,0 mal Breite 1,0 = 12,0
        $uses = new GaebTakeoffLine(formula: '04', values: ['2000', '1000', '0004F0'], address: '0004G0');
        $item = new GaebItem(reference: '001.0010', takeoffLines: [$helper, $uses]);

        $result = $this->calculator->total($item);

        // Der Hilfswert selbst zählt nicht mit, nur die Zeile, die ihn nutzt.
        $this->assertEqualsWithDelta(12.0, $result['quantity'], 0.0001);
        $this->assertSame(1, $result['lines']);
    }

    /**
     * Zeile mit 1,0 m x Länge, damit das Ergebnis der Länge entspricht.
     */
    private function length(int $metres, string $address, string $kind = ' ', ?string $index = null): GaebTakeoffLine {
        return new GaebTakeoffLine(kind: $kind, formula: '04', values: ['1000', (string) ($metres * 1000)], address: $address, subtotalIndex: $index);
    }

    /**
     * Der Verweis auf eine Z-Zeile übernimmt die Zwischensumme, nicht das Ergebnis der Zeile
     * (REB-VB 23.003, 2.2.4). Die Z-Zeile selbst zählt wie jede andere zur Menge.
     */
    public function test_free_formula_takes_over_a_subtotal(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '001.0010', takeoffLines: [
            $this->length(10, '0004J0'),
            $this->length(20, '0004K0', GaebTakeoffLine::KIND_SUBTOTAL),
            new GaebTakeoffLine(formula: '91', values: ['0004K0='], address: '0005D0'),
        ]));

        // 10 + 20 und dazu die übernommene Zwischensumme 30.
        $this->assertSame(60.0, $survey['quantity']);
        $this->assertSame(3, $survey['lines']);
        $this->assertSame(30.0, $survey['results']['0004K0']);
    }

    /**
     * @return array<string, array{list<GaebTakeoffLine>, ?float}> Zeilen vor der Z-Zeile (0009Z0, 100 m) und die Zwischensumme
     */
    public static function subtotals(): array {
        $line = static fn (int $metres, string $address, string $kind = ' ', ?string $index = null): GaebTakeoffLine => new GaebTakeoffLine(
            kind: $kind,
            formula: '04',
            values: ['1000', (string) ($metres * 1000)],
            address: $address,
            subtotalIndex: $index
        );

        return [
            'ohne Zeile davor' => [[], 100.0],
            'seit Beginn der Position' => [[$line(1, '0001A0'), $line(2, '0001B0')], 103.0],
            'seit der vorigen Zwischensumme' => [[$line(1, '0001A0', 'Z'), $line(2, '0001B0')], 102.0],
            'seit der vorigen Positionssumme' => [[$line(1, '0001A0', 'P'), $line(2, '0001B0')], 102.0],
            'Hilfswerte und Texte bleiben außen vor' => [[$line(1, '0001A0'), $line(2, '0001B0', 'H'), $line(0, '0001C0', '*')], 101.0],
            'Schätzmengen zählen mit' => [[$line(1, '0001A0', 'S')], 101.0],
            'seit dem Wechsel des Index' => [[$line(1, '0001A0', ' ', '1'), $line(2, '0001B0')], 102.0],
            'mehrzeiliger Ansatz mit Kennzeichen in der letzten Zeile' => [[
                $line(1, '0001A0'),
                new GaebTakeoffLine(formula: '00', values: ['2000', '+ 3000', '+'], address: '0001B0'),
                new GaebTakeoffLine(kind: 'Z', formula: '00', values: ['4000'], address: '0001C0', closesResult: true),
            ], 100.0],
            'mit einer Zeile ohne Ergebnis' => [[$line(1, '0001A0'), new GaebTakeoffLine(formula: '04', values: ['1000', 'x'], address: '0001B0')], null],
        ];
    }

    /** @param list<GaebTakeoffLine> $before */
    #[DataProvider('subtotals')]
    public function test_subtotal_covers_the_results_since_the_last_boundary(array $before, ?float $expected): void {
        $boq = new GaebBoq(items: [
            // Eine andere Position grenzt immer ab.
            new GaebItem(reference: '1.1', takeoffLines: [$this->length(500, '0000A0')]),
            new GaebItem(reference: '1.2', takeoffLines: [...$before, $this->length(100, '0009Z0', GaebTakeoffLine::KIND_SUBTOTAL)]),
            new GaebItem(reference: '1.3', takeoffLines: [new GaebTakeoffLine(formula: '91', values: ['0009Z0='], address: '0010A0')]),
        ]);

        $surveys = $this->calculator->document($boq);

        $this->assertSame($expected ?? 0.0, $surveys['1.3']['quantity']);
        $this->assertCount($expected === null ? 1 : 0, $surveys['1.3']['skipped']);
    }

    /** Die Zwischensumme eines mehrzeiligen Ansatzes: 1 + (2 + 3 + 4) = 10. */
    public function test_subtotal_mark_stands_in_the_last_line_of_a_calculation(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            $this->length(1, '0001A0'),
            new GaebTakeoffLine(formula: '00', values: ['2000', '+ 3000', '+'], address: '0001B0'),
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_SUBTOTAL, formula: '00', values: ['4000'], address: '0001C0', closesResult: true),
        ]));

        $this->assertSame(10.0, $survey['quantity']);
        $this->assertSame(10.0, $survey['results']['0001C0']);
    }

    /**
     * Zusätzliche Zeilen mit Kennzeichen, aber ohne Werte, speichern nur die Summe (REB-VB 23.003, 2.2.7):
     * Zeile 0001B0 behält ihr Ergebnis, 0001C0 trägt die Zwischensumme, 0001E0 die Positionssumme.
     */
    public function test_line_without_values_only_stores_the_sum(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            $this->length(1, '0001A0'),
            $this->length(2, '0001B0'),
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_SUBTOTAL, address: '0001C0'),
            $this->length(4, '0001D0'),
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_ITEM_TOTAL, address: '0001E0'),
        ]));

        $this->assertSame(7.0, $survey['quantity']);
        $this->assertSame(3, $survey['lines']);
        $this->assertSame([], $survey['skipped']);
        $this->assertSame(['0001A0' => 1.0, '0001B0' => 2.0, '0001C0' => 3.0, '0001D0' => 4.0, '0001E0' => 7.0], $survey['results']);
    }

    /** Die Positionssumme reicht über Zwischensummen und Indexwechsel hinweg bis zur vorigen Positionssumme. */
    public function test_item_total_ignores_the_subtotal_index(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            $this->length(1, '0001A0', GaebTakeoffLine::KIND_ITEM_TOTAL),
            $this->length(2, '0001B0', GaebTakeoffLine::KIND_SUBTOTAL, '1'),
            $this->length(4, '0001C0', ' ', '2'),
            $this->length(8, '0001D0', GaebTakeoffLine::KIND_ITEM_TOTAL, '3'),
        ]));

        $this->assertSame(15.0, $survey['quantity']);
        $this->assertSame(1.0, $survey['results']['0001A0']);
        $this->assertSame(14.0, $survey['results']['0001D0']);
    }

    /**
     * Tangenteneck: die Fläche zwischen Bogen und Tangenten, der Kreissektor gehört nicht dazu.
     * r = 2,000 m, 100 gon: 4 x (tan 50 gon - π/4) = 0,8584 m².
     */
    public function test_tangent_corner_leaves_out_the_sector(): void {
        $this->assertEqualsWithDelta(0.8584, (float) $this->calculator->line($this->line('10', ['2000', '100000'])), 0.0001);
        $this->assertEqualsWithDelta(2.5752, (float) $this->calculator->line($this->line('10', ['2000', '100000', '3000'])), 0.0001);
    }

    /**
     * Die Mittelwerte laufen über beliebig viele Zeilen bis zum `=`. Arithmetisch: (1+2+3+4+5+9) / 6 = 4,
     * quadratisch: √((1+4+9+16+25+81) / 6). Der Faktor steht in der ersten Zeile.
     */
    public function test_means_run_across_lines(): void {
        foreach (['31' => 4.0, '32' => sqrt(136 / 6)] as $formula => $expected) {
            $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
                new GaebTakeoffLine(factor: '2000', formula: (string) $formula, values: ['1000', '2000', '3000', '4000', '5000'], address: '0001A0'),
                new GaebTakeoffLine(formula: (string) $formula, values: ['9000'], address: '0001B0', closesResult: true),
                $this->length(100, '0001C0'),
            ]));

            $this->assertEqualsWithDelta(100.0 + 2 * $expected, $survey['quantity'], 0.0001);
            $this->assertSame(2, $survey['lines']);
            $this->assertSame([], $survey['skipped']);
            // Aufgerufen wird ein mehrzeiliger Ansatz über die Adresse seiner letzten Zeile.
            $this->assertArrayNotHasKey('0001A0', $survey['results']);
            $this->assertEqualsWithDelta(2 * $expected, $survey['results']['0001B0'], 0.0001);
        }
    }

    /** Eine einzelne Zeile gilt auch ohne `=` als ganzer Mittelwert, gleich was auf sie folgt. */
    public function test_single_line_mean_needs_no_closing_mark(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '31', values: ['2000', '4000'], address: '0001A0'),
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_COMMENT, explanation: 'Achse 2', address: '0001B0'),
            new GaebTakeoffLine(formula: '31', values: ['10000', '30000'], address: '0001C0', closesResult: true),
            new GaebTakeoffLine(formula: '32', values: ['3000', '3000'], address: '0001D0'),
            new GaebTakeoffLine(formula: '31', values: ['100000'], address: '0001F0'),
        ]));

        $this->assertSame(3.0, $survey['results']['0001A0']);
        $this->assertSame(20.0, $survey['results']['0001C0']);
        $this->assertSame(3.0, $survey['results']['0001D0']);
        $this->assertSame(100.0, $survey['results']['0001F0']);
    }

    /**
     * Ein Rechenansatz trägt seine Formelnummer in jeder Zeile (REB-VB 23.003, 2.1.2), er endet also spätestens
     * mit der nächsten anderen. Fehlt ihm das `=`, fehlt auch der Zwischensumme danach ein Ergebnis.
     */
    public function test_open_calculation_ends_where_the_formula_changes(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '00', values: ['2000', '+ 3000', '+'], address: '0001A0'),
            new GaebTakeoffLine(formula: '91', values: ['7='], address: '0001B0', closesResult: true),
            $this->length(100, '0001C0', GaebTakeoffLine::KIND_SUBTOTAL),
            new GaebTakeoffLine(formula: '91', values: ['0001C0='], address: '0001D0', closesResult: true),
        ]));

        $this->assertSame(107.0, $survey['quantity']);
        $this->assertCount(2, $survey['skipped']);
        $this->assertStringContainsString('Zeile 0001A0', $survey['skipped'][0]);
        $this->assertStringContainsString('Abschluss', $survey['skipped'][0]);
        $this->assertStringContainsString('0001C0 hat kein Ergebnis', $survey['skipped'][1]);
    }

    /** Ein Rechenansatz (00) aus einem einzigen Wert braucht kein `=` (REB-VB 23.003, 2.1.3). */
    public function test_plain_calculation_of_one_value_needs_no_closing_mark(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '00', values: ['5000'], address: '0001A0'),
            new GaebTakeoffLine(formula: '91', values: ['7='], address: '0001B0', closesResult: true),
        ]));

        $this->assertSame([], $survey['skipped']);
        $this->assertSame(['0001A0' => 5.0, '0001B0' => 7.0], $survey['results']);
    }

    /** Eine Zeile ohne Werte unter einem anderen Index hat nichts zusammenzufassen; ihre Adresse bleibt ohne Ergebnis. */
    public function test_line_without_values_under_another_index_has_no_sum(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            $this->length(1, '0001A0', ' ', '1'),
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_SUBTOTAL, address: '0001B0'),
        ]));

        $this->assertSame(['0001A0' => 1.0], $survey['results']);
    }

    /** Folgen mehrere Zeilen ohne `=` aufeinander, ist offen, wo ein Mittelwert endet: gemeldet statt geraten. */
    public function test_open_mean_of_several_lines_is_reported(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '31', values: ['1000', '2000', '3000', '4000', '5000'], address: '0001A0'),
            new GaebTakeoffLine(formula: '31', values: ['9000'], address: '0001B0'),
            $this->length(100, '0001C0'),
        ]));

        $this->assertSame(100.0, $survey['quantity']);
        $this->assertCount(1, $survey['skipped']);
        $this->assertStringContainsString('Abschluss', $survey['skipped'][0]);
    }

    /**
     * Die Formelsammlung schreibt jede Flächenformel doppelt: einmal als
     * Fläche, einmal als Körper darüber. Unterschieden wird allein durch den
     * zusätzlichen Wert am Ende.
     */
    public function test_area_formulas_become_volumes_with_a_height(): void {
        // Dreieck 12,330 x 4,560 / 2 = 28,1124 m², mal Höhe 2,000 m
        $this->assertEqualsWithDelta(56.2248, (float) $this->calculator->line($this->line('01', ['12330', '4560', '2000'])), 0.0001);
        // Trapez mal Höhe
        $this->assertEqualsWithDelta(6.475, (float) $this->calculator->line($this->line('05', ['2330', '2850', '1250', '2000'])), 0.0001);
    }

    /** Kreissektor und Zylindersektor: der Vollkreis misst 400 Gon. */
    public function test_circle_sector_and_cylinder(): void {
        // r = 4,220 m, 45 gon -> r²·π·45/400
        $this->assertEqualsWithDelta(6.2940, (float) $this->calculator->line($this->line('07', ['4220', '45000'])), 0.0001);
        $this->assertEqualsWithDelta(12.5880, (float) $this->calculator->line($this->line('07', ['4220', '45000', '2000'])), 0.0001);
        // Voller Kreis: 400 gon ergeben π·r²
        $this->assertEqualsWithDelta(M_PI, (float) $this->calculator->line($this->line('07', ['1000', '400000'])), 0.0001);
    }

    /** Kreisringsektor zieht den inneren Kreis ab. */
    public function test_annulus_sector(): void {
        $this->assertEqualsWithDelta(6.6039, (float) $this->calculator->line($this->line('08', ['6870', '5870', '66000'])), 0.0001);
    }

    /** Parabelsegment: zwei Drittel des umschließenden Rechtecks. */
    public function test_parabolic_segment(): void {
        $this->assertEqualsWithDelta(7.7667, (float) $this->calculator->line($this->line('09', ['1250', '9320'])), 0.0001);
    }

    /** Kegelstumpfsektor nach der Formel der REB-VB 23.003. */
    public function test_truncated_cone_sector(): void {
        $this->assertEqualsWithDelta(2492.7124, (float) $this->calculator->line($this->line('12', ['45000', '28000', '52000', '4500'])), 0.0001);
    }

    /**
     * Zeilen, an denen ein Feld nicht lesbar ist: Sie rechnen nicht mit 0 oder 1 weiter, sondern
     * fallen heraus und werden mit Zeile und Ursache genannt.
     *
     * @return array<string, array{string, list<string>, ?string, string}>
     */
    public static function unreadableLines(): array {
        return [
            'Komma statt Tausendstel' => ['04', ['3500', '4,600'], null, '4,600'],
            'Punkt statt Tausendstel' => ['04', ['3500', '4.600'], null, '4.600'],
            'Exponent' => ['04', ['3500', '1e3'], null, '1e3'],
            'Text' => ['31', ['3500', 'abc'], null, 'abc'],
            'leeres Feld' => ['04', ['3500', ''], null, 'leer'],
            'Vorzeichen auf beiden Seiten' => ['04', ['3500', '-4600+'], null, '-4600+'],
            'abgesetztes Minus zwischen Teillängen' => ['21', ['0', '0', '10000', '-     0'], null, '-     0'],
            'Rechenzeichen vor dem ersten Wert' => ['00', ['*  2000', '+ 3500'], null, '*2000'],
            'zwei Rechenzeichen' => ['00', ['3500', '-', '-2000'], null, '--2000'],
            'zwei Rechenzeichen vor einer Adresse' => ['00', ['3500', '--0009X0'], null, '0009X0'],
            'unbekanntes Rechenzeichen' => ['00', ['3500', '^  2000'], null, '^2000'],
            'Mal am Zeilenende ohne Wert' => ['00', ['3500', '*'], null, '*'],
            'Division durch null' => ['30', ['3500', '/  0'], null, 'Division durch null'],
            'Wurzel aus einem negativen Ergebnis' => ['30', ['3500', '- 4600'], null, 'Formel 30'],
            'Operand der Wurzel ohne Ergebnis' => ['30', ['3500', '* 0009X0'], null, 'Adresse 0009X0'],
            'Hypotenuse kleiner als die Kathete' => ['20', ['3500', '- 4600'], null, 'Formel 20'],
            'Adresse ohne Ergebnis' => ['04', ['3500', '0009X0'], null, '0009X0'],
            'Text im Rechenansatz' => ['00', ['3500', '+ 4,600'], null, '4,600'],
            'Vorzeichen ohne Wert' => ['00', ['3500', '+'], null, '+'],
            'Faktor mit Komma' => ['04', ['2000', '3000'], '2,5', '2,5'],
            'Vieleck' => ['22', ['0', '0', '2000', '0', '2000', '2,000', '0', '2000'], null, '2,000'],
            'Querprofil' => ['23', ['12000', '100,0'], null, '100,0'],
            'Zahl mit zwei Trennern' => ['91', ['1.000,5*2='], null, 'Dezimaltrenner'],
            'Potenz ohne endliches Ergebnis' => ['91', ['10^400='], null, 'endlich'],
            'Wurzel aus einer negativen Zahl' => ['91', ['(0-8)^0,5='], null, 'endlich'],
            'Adresse in der freien Formel' => ['91', ['0009X0='], null, '0009X0'],
            'gestreckter Winkel im Tangenteneck' => ['10', ['1000', '200000'], null, 'Formel 10'],
            'Trapezprofil mit fünf Werten' => ['25', ['1000', '1000', '1000', '1000', '1000'], null, '5 Werte'],
        ];
    }

    /** @param list<string> $values */
    #[DataProvider('unreadableLines')]
    public function test_unreadable_fields_are_reported_instead_of_counted(string $formula, array $values, ?string $factor, string $cause): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(factor: $factor, formula: $formula, values: $values, address: '0001A0', closesResult: true),
            new GaebTakeoffLine(formula: '04', values: ['1000', '1000'], address: '0001B0'),
        ]);

        $survey = $this->calculator->total($item);

        $this->assertSame(1.0, $survey['quantity']);
        $this->assertSame(1, $survey['lines']);
        $this->assertCount(1, $survey['skipped']);
        $this->assertStringContainsString("Formel {$formula}", $survey['skipped'][0]);
        $this->assertStringContainsString('0001A0', $survey['skipped'][0]);
        $this->assertStringContainsString($cause, $survey['skipped'][0]);
        $this->assertArrayNotHasKey('0001A0', $survey['results']);
    }

    /**
     * Quadratwurzel aus dem Resultat eines Rechenansatzes (REB-VB 23.003, Tabelle 1): alle vier Rechenzeichen,
     * Punkt vor Strich, über beliebig viele Zeilen bis zum `=`.
     *
     * @return array<string, array{list<list<string>>, float}>
     */
    public static function roots(): array {
        return [
            'Summe' => [[['9000', '+ 16000']], 5.0],
            'Differenz' => [[['25000', '- 9000']], 4.0],
            'Produkt' => [[['2000', '*  8000']], 4.0],
            'Quotient' => [[['32000', '/  2000']], 4.0],
            'Punkt vor Strich' => [[['1000', '+  3000', '*  5000']], 4.0],
            // Fünf Werte und das Rechenzeichen dahinter: 1 + 2 + 3 + 4 + 5 + 10 = 25
            'über zwei Zeilen' => [[['1000', '+  2000', '+  3000', '+  4000', '+  5000', '+'], ['10000']], 5.0],
            // 1 + 2 + 3 + 4 + 3 * 5 = 25
            'Mal am Zeilenende' => [[['1000', '+  2000', '+  3000', '+  4000', '+  3000', '*'], ['5000']], 5.0],
            'mit einer Adresse' => [[['0001A0', '- 84000']], 4.0],
        ];
    }

    /** @param list<list<string>> $lines */
    #[DataProvider('roots')]
    public function test_root_is_taken_from_the_whole_calculation(array $lines, float $expected): void {
        $takeoff = [$this->length(100, '0001A0', GaebTakeoffLine::KIND_HELPER)];
        foreach ($lines as $index => $values) {
            $takeoff[] = new GaebTakeoffLine(
                factor: $index === 0 ? '2000' : null,
                formula: '30',
                values: $values,
                address: "0002{$index}",
                closesResult: $index === count($lines) - 1
            );
        }

        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: $takeoff));

        $this->assertSame([], $survey['skipped']);
        $this->assertSame(1, $survey['lines']);
        $this->assertEqualsWithDelta(2 * $expected, $survey['quantity'], 0.0001);
    }

    /** Dieselben Rechenzeichen im Rechenansatz (00): 2 * 3 - 8 / 4 + 1 = 5 und 1 + 2 + 3 + 4 + 5 * 6 = 40. */
    public function test_plain_calculation_puts_products_before_sums(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '00', values: ['2000', '*  3000', '-  8000', '/  4000', '+  1000'], address: '0001A0', closesResult: true),
            new GaebTakeoffLine(formula: '00', values: ['1000', '+  2000', '+  3000', '+  4000', '+  5000', '*'], address: '0001B0'),
            new GaebTakeoffLine(formula: '00', values: ['6000'], address: '0001C0', closesResult: true),
        ]));

        $this->assertSame([], $survey['skipped']);
        $this->assertSame(['0001A0' => 5.0, '0001C0' => 40.0], $survey['results']);
    }

    /**
     * Ein einzelner Wert ist ohne `=` ein ganzer Ansatz (REB-VB 23.003, 2.1.3); er gehört nur dann zur nächsten
     * Zeile, wenn ein Rechenzeichen beide verbindet. Mehrere Werte ohne `=` sind unvollständig.
     */
    public function test_single_value_stands_on_its_own_until_an_operator_follows(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '30', values: ['9000'], address: '0001A0'),
            new GaebTakeoffLine(formula: '30', values: ['16000'], address: '0001B0', closesResult: true),
            new GaebTakeoffLine(formula: '30', values: ['20000'], address: '0001C0'),
            new GaebTakeoffLine(formula: '30', values: ['+ 5000'], address: '0001D0', closesResult: true),
            new GaebTakeoffLine(factor: '2000', formula: '00', values: ['5000'], address: '0001E0'),
            new GaebTakeoffLine(factor: '3000', formula: '00', values: ['7000'], address: '0001F0'),
            new GaebTakeoffLine(formula: '30', values: ['9000', '+ 16000'], address: '0001G0'),
        ]));

        $this->assertSame(['0001A0' => 3.0, '0001B0' => 4.0, '0001D0' => 5.0, '0001E0' => 10.0, '0001F0' => 21.0], $survey['results']);
        $this->assertCount(1, $survey['skipped']);
        $this->assertStringContainsString('Formel 30 wird nicht berechnet (Zeile 0001G0). (Gruppe ohne Abschluss)', $survey['skipped'][0]);
        $this->assertSame(3.0, $this->calculator->line($this->line('30', ['9000'])));
    }

    /**
     * Werte ohne Formelnummer werden genannt, und was auf ihnen aufbaut, hat kein Ergebnis:
     * der Verweis auf die Zeile, die Zwischensumme und die Positionssumme.
     */
    public function test_values_without_a_formula_are_reported(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            $this->length(1, '0001A0'),
            new GaebTakeoffLine(explanation: 'Achse 2', values: ['2000', '3000'], address: '0001B0', closesResult: true),
            $this->length(4, '0001C0', GaebTakeoffLine::KIND_SUBTOTAL),
            new GaebTakeoffLine(formula: '91', values: ['0001B0='], address: '0001D0'),
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_ITEM_TOTAL, address: '0001E0'),
        ]));

        $this->assertSame(5.0, $survey['quantity']);
        $this->assertSame(['0001A0' => 1.0], $survey['results']);
        $this->assertCount(2, $survey['skipped']);
        $this->assertSame('Werte ohne Formelnummer werden nicht berechnet (Zeile 0001B0).', $survey['skipped'][0]);
        $this->assertStringContainsString('0001B0 hat kein Ergebnis', $survey['skipped'][1]);
    }

    /** Text ist kein Wert: weder die Kommentarzeile noch eine Erläuterung ohne Formel, auch nicht mitten im Ansatz. */
    public function test_text_lines_are_not_reported(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_COMMENT, explanation: 'Achse 1', values: ['2000'], address: '0001A0'),
            new GaebTakeoffLine(explanation: 'Bauteil B', address: '0001B0'),
            new GaebTakeoffLine(explanation: 'Nordseite', values: ['siehe', 'Plan'], address: '0001C0'),
            new GaebTakeoffLine(formula: '00', values: ['2000', '+  3000', '+'], address: '0001D0'),
            new GaebTakeoffLine(explanation: 'Übertrag', address: '0001E0'),
            new GaebTakeoffLine(formula: '00', values: ['4000'], address: '0001F0', closesResult: true),
        ]));

        $this->assertSame([], $survey['skipped']);
        $this->assertSame(9.0, $survey['quantity']);
    }

    /** @return array<string, array{string, int}> Formel und Höchstzahl ihrer Werte, die Höhe eingeschlossen */
    public static function fixedFormulas(): array {
        $most = [
            '01' => 3, '02' => 4, '03' => 4, '04' => 3, '05' => 4, '07' => 3, '08' => 4, '09' => 3, '10' => 3,
            '11' => 4, '12' => 4, '13' => 5, '14' => 5, '15' => 5, '20' => 2,
        ];
        $cases = [];
        foreach ($most as $formula => $count) {
            $cases["Formel {$formula}"] = [str_pad((string) $formula, 2, '0', STR_PAD_LEFT), $count];
        }

        return $cases;
    }

    /** Ein Wert zu viel heißt: falsche Formel oder verrutschte Spalte. Gerechnet wird dann nicht. */
    #[DataProvider('fixedFormulas')]
    public function test_surplus_values_are_reported(string $formula, int $most): void {
        $values = ['3000', '2000', '2000', '2000', '2000', '2000'];
        $item = static fn (int $count): GaebItem => new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: $formula, values: array_slice($values, 0, $count), address: '0001A0'),
        ]);

        $this->assertSame([], $this->calculator->total($item($most))['skipped']);

        $survey = $this->calculator->total($item($most + 1));
        $this->assertSame(0, $survey['lines']);
        $this->assertCount(1, $survey['skipped']);
        $this->assertStringContainsString("Formel {$formula}", $survey['skipped'][0]);
        $this->assertStringContainsString(($most + 1) . " Werte, die Formel nimmt höchstens {$most}", $survey['skipped'][0]);
    }

    /** Pythagoras kennt beide Richtungen: a + b gibt die Hypotenuse, c - a die andere Kathete. */
    public function test_pythagoras_follows_its_operator(): void {
        $this->assertSame(5.0, $this->calculator->line($this->line('20', ['3000', '+  4000'])));
        $this->assertSame(4.0, $this->calculator->line($this->line('20', ['5000', '-  3000'])));
    }

    /** Der Faktor steht in der ersten Zeile, das Kennzeichen in der letzten (REB-VB 23.003, 2.2.8 und 2.2.4). */
    public function test_misplaced_factor_and_mark_are_reported(): void {
        $calculation = fn (?string $first, ?string $second, string $kind, string $lastKind): array => $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(kind: $kind, factor: $first, formula: '00', values: ['2000', '+  3000', '+'], address: '0001A0'),
            new GaebTakeoffLine(kind: $lastKind, factor: $second, formula: '00', values: ['4000'], address: '0001B0', closesResult: true),
        ]));

        $this->assertSame(-18.0, $calculation('-2000', null, ' ', ' ')['quantity']);
        // In jeder Zeile wiederholt ist beides eindeutig.
        $this->assertSame(-18.0, $calculation('-2000', '-2000', ' ', ' ')['quantity']);
        $this->assertSame([], $calculation(null, null, 'H', 'H')['skipped']);

        $this->assertStringContainsString('der Faktor „-2000“ steht nicht in der ersten Zeile', $calculation(null, '-2000', ' ', ' ')['skipped'][0]);
        $this->assertStringContainsString('das Kennzeichen „H“ steht nicht in der letzten Zeile', $calculation(null, null, 'H', ' ')['skipped'][0]);
    }

    /** Eine Station ohne Fläche wird nicht übersprungen: sonst läge ihre Fläche zwischen denen der Nachbarn. */
    public function test_station_without_an_area_is_reported(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '23', values: ['10000', '100000'], address: '0001A0'),
            new GaebTakeoffLine(formula: '23', values: ['20000'], address: '0001B0'),
            new GaebTakeoffLine(formula: '23', values: ['30000', '100000'], address: '0001C0', closesResult: true),
        ]));

        $this->assertSame(0.0, $survey['quantity']);
        $this->assertCount(1, $survey['skipped']);
        $this->assertStringContainsString('die Station „20000“ hat keine Fläche', $survey['skipped'][0]);
    }

    /** Eine ungerade Zahl von Koordinaten vor der letzten Zeile verschöbe alle Punkte dahinter. */
    public function test_incomplete_point_before_the_last_line_is_reported(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '22', values: ['0', '0', '10000'], address: '0001A0'),
            new GaebTakeoffLine(formula: '22', values: ['10000', '10000', '0', '10000'], address: '0001B0', closesResult: true),
        ]));

        $this->assertSame(0.0, $survey['quantity']);
        $this->assertStringContainsString('zu einer Koordinate die zweite', $survey['skipped'][0]);
    }

    /**
     * Verweise gehen vorwärts wie rückwärts (REB-VB 23.003, 2.2.6), auch über mehrere Glieder und auf
     * Zwischensummen: 1.1 übernimmt die Zwischensumme aus 1.2 (3 + 4 = 7), deren Zeile auf 1.3 wartet.
     */
    public function test_references_reach_forward(): void {
        $surveys = $this->calculator->document(new GaebBoq(items: [
            new GaebItem(reference: '1.1', takeoffLines: [
                $this->length(1, '0001A0'),
                new GaebTakeoffLine(factor: '2000', formula: '91', values: ['0002B0='], address: '0001B0'),
            ]),
            new GaebItem(reference: '1.2', takeoffLines: [
                new GaebTakeoffLine(formula: '04', values: ['1000', '0003A0'], address: '0002A0'),
                $this->length(4, '0002B0', GaebTakeoffLine::KIND_SUBTOTAL),
            ]),
            new GaebItem(reference: '1.3', takeoffLines: [$this->length(3, '0003A0', GaebTakeoffLine::KIND_HELPER)]),
        ]));

        $this->assertSame([15.0, 7.0, 0.0], array_column($surveys, 'quantity'));
        $this->assertSame([2, 2, 0], array_column($surveys, 'lines'));
        $this->assertSame([[], [], []], array_column($surveys, 'skipped'));
        $this->assertSame(7.0, $surveys['1.1']['results']['0002B0']);
    }

    /** Auch eine Position für sich findet ihre späteren Zeilen; was der Aufrufer mitgibt, liegt davor und geht vor. */
    public function test_single_item_resolves_its_forward_references(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '91', values: ['0001C0='], address: '0001A0'),
            new GaebTakeoffLine(formula: '91', values: ['0001D0='], address: '0001B0'),
            $this->length(5, '0001C0'),
            $this->length(7, '0001D0'),
        ]);

        $this->assertSame(24.0, $this->calculator->total($item)['quantity']);
        $this->assertSame(100.0 + 7 + 5 + 7, $this->calculator->total($item, ['0001C0' => 100.0])['quantity']);
    }

    /** Ein Kreis hat kein Ergebnis - auch nicht der über eine Zwischensumme, in der die verweisende Zeile selbst steckt. */
    public function test_circular_references_are_reported(): void {
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(formula: '91', values: ['0001B0='], address: '0001A0'),
            new GaebTakeoffLine(formula: '91', values: ['0001A0='], address: '0001B0'),
            new GaebTakeoffLine(formula: '91', values: ['0001D0='], address: '0001C0'),
            $this->length(8, '0001D0', GaebTakeoffLine::KIND_SUBTOTAL),
        ]));

        $this->assertSame(8.0, $survey['quantity']);
        $this->assertSame([], $survey['results']);
        $this->assertCount(3, $survey['skipped']);
    }

    /**
     * Eine Adresse darf nur einmal vergeben sein (REB-VB 23.003, 2.2.5). Rückwärts gilt weiter die letzte Zeile davor,
     * hat sie kein Ergebnis, auch der Verweis keins; vorwärts bliebe geraten, welche Zeile gemeint ist.
     */
    public function test_repeated_address_is_only_followed_backwards(): void {
        $refer = static fn (string $target, string $address): GaebTakeoffLine => new GaebTakeoffLine(formula: '91', values: ["{$target}="], address: $address);
        $survey = $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [
            $refer('0009A0', '0001A0'),
            $this->length(10, '0009A0'),
            $refer('0009A0', '0001B0'),
            new GaebTakeoffLine(formula: '04', values: ['1000', 'x'], address: '0009A0'),
            $refer('0009A0', '0001C0'),
            $this->length(20, '0009A0'),
        ]));

        $this->assertSame(40.0, $survey['quantity']);
        $this->assertCount(3, $survey['skipped']);
        $this->assertStringContainsString('Zeile 0001A0', $survey['skipped'][0]);
        $this->assertStringContainsString('Zeile 0009A0', $survey['skipped'][1]);
        $this->assertStringContainsString('Zeile 0001C0', $survey['skipped'][2]);
    }

    /** Eine lange Kette von Vorwärtsverweisen kostet nicht beliebig viele Durchgänge; ihr Rest wird gemeldet. */
    public function test_chain_of_forward_references_is_limited(): void {
        $chain = function (int $links): array {
            $lines = [];
            for ($i = 0; $i < $links; $i++) {
                $lines[] = new GaebTakeoffLine(formula: '91', values: [sprintf('%04dA0=', $i + 1)], address: sprintf('%04dA0', $i));
            }

            return $this->calculator->total(new GaebItem(reference: '1', takeoffLines: [...$lines, $this->length(1, sprintf('%04dA0', $links))]));
        };

        $this->assertSame(16.0, $chain(15)['quantity']);
        $this->assertSame([], $chain(15)['skipped']);
        $this->assertSame(20.0, $chain(3000)['quantity']);
        $this->assertCount(2981, $chain(3000)['skipped']);
    }

    /** Scheitert der Hilfswert, scheitert auch die Zeile, die auf ihn verweist - gemeldet werden beide. */
    public function test_failed_helper_is_reported_with_the_line_that_uses_it(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_HELPER, formula: '99', values: ['2000'], address: '0004F0'),
            new GaebTakeoffLine(formula: '04', values: ['2000', '0004F0'], address: '0004G0'),
        ]);

        $survey = $this->calculator->total($item);

        $this->assertSame(0.0, $survey['quantity']);
        $this->assertSame(0, $survey['lines']);
        $this->assertCount(2, $survey['skipped']);
        $this->assertStringContainsString('Formel 99', $survey['skipped'][0]);
        $this->assertStringContainsString('0004F0', $survey['skipped'][1]);
    }

    /**
     * Das Vorzeichen gilt überall gleich: vor dem Wert, auch durch Leerzeichen getrennt, oder dahinter.
     * Quadrat mit den Ecken (2|2), (-2|2), (-2|-2), (2|-2): 4 x 4 = 16.
     */
    public function test_sign_is_read_alike_in_every_formula(): void {
        foreach (['-2000', '-  2000', '2000-'] as $negative) {
            $item = new GaebItem(reference: '1', takeoffLines: [
                new GaebTakeoffLine(formula: '22', values: ['2000', '2000', $negative, '2000']),
                new GaebTakeoffLine(formula: '22', values: [$negative, $negative, '2000', $negative], closesResult: true),
            ]);
            $this->assertEqualsWithDelta(16.0, $this->calculator->total($item)['quantity'], 0.0001, $negative);
            $this->assertEqualsWithDelta(1.0, (float) $this->calculator->line($this->line('00', ['3000', $negative])), 0.0001, $negative);
            $this->assertEqualsWithDelta(-2.0, (float) $this->calculator->line($this->line('04', ['1000', '1000'], ' ', $negative)), 0.0001, $negative);
        }
    }

    /** Auch der Rechenansatz übernimmt frühere Ergebnisse über ihre Adresse, samt Vorzeichen: 10 - 2 x 3 = 4. */
    public function test_plain_sum_takes_over_addresses(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_HELPER, formula: '04', values: ['2000', '3000'], address: '0004F0'),
            new GaebTakeoffLine(formula: '00', values: ['10000', '-0004F0'], address: '0004G0', closesResult: true),
        ]);

        $this->assertEqualsWithDelta(4.0, $this->calculator->total($item)['quantity'], 0.0001);
    }

    /** Die Blattnummer einer Adresse steht mit Leerzeichen oder Nullen davor: 27L0 und 0027L0 sind dieselbe Zeile. */
    public function test_address_matches_with_and_without_leading_zeros(): void {
        $item = new GaebItem(reference: '1', takeoffLines: [
            new GaebTakeoffLine(kind: GaebTakeoffLine::KIND_HELPER, formula: '04', values: ['2000', '3000'], address: '27L0'),
            new GaebTakeoffLine(formula: '04', values: ['0027L0', '1000'], address: '0027M0'),
            new GaebTakeoffLine(formula: '91', values: ['27M0='], address: '27N0'),
        ]);

        $survey = $this->calculator->total($item);

        $this->assertSame([], $survey['skipped']);
        $this->assertEqualsWithDelta(12.0, $survey['quantity'], 0.0001);
    }

    /** Die Station darf als einziger Wert einen Dezimaltrenner tragen: 25 m x (100 + 60) / 2. */
    public function test_station_may_carry_a_decimal_separator(): void {
        foreach (['37,000', '37.000', '37000'] as $station) {
            $item = new GaebItem(reference: '1', takeoffLines: [
                new GaebTakeoffLine(formula: '23', values: ['12,0', '100000']),
                new GaebTakeoffLine(formula: '23', values: [$station, '60000'], closesResult: true),
            ]);

            $this->assertEqualsWithDelta(2000.0, $this->calculator->total($item)['quantity'], 0.0001, $station);
        }
    }

    /** Eine Zahl hat höchstens einen Dezimaltrenner; das Vorzeichen bindet schwächer als die Potenz. */
    public function test_expression_numbers_and_signs(): void {
        $parser = new GaebExpression;

        $this->assertSame(-4.0, $parser->evaluate('-2^2'));
        $this->assertSame(4.0, $parser->evaluate('(-2)^2'));
        $this->assertSame(0.5, $parser->evaluate('2^-1'));
        $this->assertSame(-6.0, $parser->evaluate('2*-3'));
        $this->assertSame(1000.5, $parser->evaluate('1000,5'));
        $this->assertSame(0.5, $parser->evaluate(',5'));

        foreach (['1.000,5*2', '1.2.3', '2,5,5+1', '10^400', '(0-8)^0,5', '0^-1', ',', '1/0'] as $expression) {
            try {
                $parser->evaluate($expression);
                $this->fail("{$expression} dürfte kein Ergebnis haben.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
