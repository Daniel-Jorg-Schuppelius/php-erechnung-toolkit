<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebTakeoffWriterTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Generators;

use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebTakeoffLine};
use ERechnungToolkit\Enums\{GaebFormat, GaebPhase};
use ERechnungToolkit\Exceptions\TakeoffRecordException;
use ERechnungToolkit\Generators\GaebWriter;
use ERechnungToolkit\Helper\Gaeb\{GaebTakeoffCalculator, GaebTakeoffRecord};
use ERechnungToolkit\Parsers\GaebReader;
use ERechnungToolkit\Validators\GaebSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Contracts\BaseTestCase;

/**
 * Das Aufmaß in X31 und DA11 schreiben: Was nicht in einen Satz der REB-VB 23.003 passt, läuft über mehrere oder
 * wird abgelehnt. Gekürzt ergäbe es beim Empfänger still eine andere Menge.
 */
class GaebTakeoffWriterTest extends BaseTestCase {
    private const FILES = ['X31' => [GaebFormat::DaXml, 'aufmass.x31'], 'DA11' => [GaebFormat::Da11, 'aufmass.d11']];

    /** @return array<string, array{GaebTakeoffLine, float, int}> Zeile, Menge und Anzahl der Sätze */
    private static function calculations(): array {
        // Quadrat 10 x 10 m um den Nullpunkt; neun Punkte, fünf davon auf den Seiten.
        $square = [[-5, -5], [0, -5], [5, -5], [5, 0], [5, 5], [0, 5], [-5, 5], [-5, 0], [-5, -3]];
        $points = array_map(static fn (int $metre): string => (string) ($metre * 1000), array_merge(...$square));

        return [
            // 1 + 2 + 3 - 0,5 + 12345,678 + 4 + 5 + 6 - 1,25 + 7 + 8 + 9; der fünfte Wert passt nur ins breite erste Feld.
            'Summe aus zwölf Werten' => [new GaebTakeoffLine(
                formula: '00',
                values: ['1000', '2000', '3000', '-500', '12345678', '4000', '5000', '6000', '-1250', '7000', '8000', '9000'],
                closesResult: true
            ), 12388.928, 3],
            // 2 * 3 * 4 * 5 * 6 / 8 = 90: Mal und Geteilt halten über den Satzwechsel.
            'Produkt mit Rechenzeichen' => [new GaebTakeoffLine(
                formula: '00',
                values: ['2000', '*3000', '* 4000', '*', '5000', '*6000', '/8000'],
                closesResult: true
            ), 90.0, 2],
            'Wurzel' => [new GaebTakeoffLine(formula: '30', values: ['1000', '2000', '3000', '4000', '5000', '10000'], closesResult: true), 5.0, 2],
            'Mittel aus acht Werten' => [new GaebTakeoffLine(
                formula: '31',
                values: ['1000', '2000', '3000', '4000', '5000', '6000', '7000', '8000'],
                closesResult: true
            ), 4.5, 2],
            // Ein einzelnes Mittel gilt auch ohne Abschluss; über mehrere Sätze braucht es ihn.
            'Mittel ohne Abschluss' => [new GaebTakeoffLine(
                formula: '31',
                values: ['1000', '2000', '3000', '4000', '5000', '6000', '7000', '8000']
            ), 4.5, 2],
            'Quadratisches Mittel' => [new GaebTakeoffLine(
                formula: '32',
                values: ['1000', '7000', '1000', '7000', '1000', '7000'],
                closesResult: true
            ), 5.0, 2],
            'Vieleck mit neun Punkten und Dicke' => [new GaebTakeoffLine(formula: '22', values: [...$points, '500'], closesResult: true), 50.0, 5],
            // Sieben Strecken zu 5 m und eine zu 3 m sind 38 m, 2 m breit.
            'Linienzug mit Breite' => [new GaebTakeoffLine(formula: '21', values: [...$points, '2000'], closesResult: true), 76.0, 5],
            'Freie Formel' => [new GaebTakeoffLine(formula: '91', values: [implode(' + ', array_fill(0, 24, '1,25')) . '='], closesResult: true), 30.0, 5],
            // Ohne Leerzeichen, Abschluss nur als Merkmal; die Zahl 12,5 läge genau auf der Satzgrenze.
            'Freie Formel ohne Leerzeichen' => [new GaebTakeoffLine(formula: '91', values: [str_repeat('1+', 18) . '12,5' . str_repeat('+(1,5+2,5)*2', 5)], closesResult: true), 70.5, 3],
            // -2 * (1 + 2 + 3 + 4 + 5 + 6)
            'Negativer Faktor' => [new GaebTakeoffLine(
                factor: '-2000',
                formula: '00',
                values: ['1000', '2000', '3000', '4000', '5000', '6000'],
                closesResult: true
            ), -42.0, 2],
        ];
    }

    /** @return iterable<string, array{string, GaebTakeoffLine, float, int}> */
    public static function roundTrips(): iterable {
        foreach (array_keys(self::FILES) as $file) {
            foreach (self::calculations() as $name => $calculation) {
                yield "{$file}: {$name}" => [$file, ...$calculation];
            }
        }
    }

    /** @param list<GaebItem> $items */
    private function written(string $file, array $items): string {
        return (new GaebWriter)->write(new GaebBoq(projectName: 'Probe', items: $items), self::FILES[$file][0], GaebPhase::QuantitySurvey)['content'];
    }

    /** @param list<GaebItem> $items */
    private function reread(string $file, array $items): GaebBoq {
        return (new GaebReader)->read($this->written($file, $items), self::FILES[$file][1]);
    }

    #[DataProvider('roundTrips')]
    public function test_written_and_read_again_the_quantity_is_the_same(string $file, GaebTakeoffLine $line, float $quantity, int $records): void {
        $calculator = new GaebTakeoffCalculator;
        $item = new GaebItem(reference: '01.02.0010', takeoffLines: [$line]);
        $this->assertEqualsWithDelta($quantity, $calculator->total($item)['quantity'], 0.0001, 'Vor dem Schreiben');

        if ($file === 'X31') {
            $this->assertSame([], (new GaebSchemaValidator)->validate($this->written($file, [$item])));
        }
        $again = $this->reread($file, [$item])->getItems()[0];
        $survey = $calculator->total($again);

        $this->assertSame([], $survey['skipped']);
        $this->assertEqualsWithDelta($quantity, $survey['quantity'], 0.0001);
        $this->assertCount($records, $again->getTakeoffLines());
    }

    /** Rechenzeichen, Faktor und Abschluss an ihren Stellen (REB-VB 23.003, 2.1.3 und 2.2.2.2). */
    public function test_split_records_follow_the_column_layout(): void {
        $record = new GaebTakeoffRecord;
        $rows = static fn (GaebTakeoffLine $line): array => array_map($record->render(...), $record->split($line));

        $this->assertSame([
            '             Wand     -  200000     1000+  2000-  3000+  4000+  5000+           ',
            '                             00  1234567+                                       ',
            '                             00 23456789*  2000=                       12A0     ',
        ], $rows(new GaebTakeoffLine(
            explanation: 'Wand',
            factor: '-2000',
            formula: '00',
            values: ['1000', '2000', '-3000', '4000', '5000', '1234567', '23456789', '*2000'],
            address: '12A0',
            closesResult: true
        )));

        // Die Dicke steht im ersten Feld der letzten Zeile, die Koordinaten beginnen im zweiten.
        $this->assertSame([
            '                             22               0      0  10000      0            ',
            '                             22      500  10000  10000=                         ',
        ], $rows(new GaebTakeoffLine(formula: '22', values: ['0', '0', '10000', '0', '10000', '10000', '500'], closesResult: true)));
    }

    /** Die freie Formel wechselt den Satz nur zwischen Zahlen, Adressen, Funktionsnamen und Rechenzeichen. */
    public function test_free_formula_breaks_between_its_parts(): void {
        $lines = (new GaebTakeoffRecord)->split(new GaebTakeoffLine(
            formula: '91',
            values: [str_repeat('1+', 18) . '2**0012A0+' . str_repeat('1+', 12) . '12345,678*SQRT(4)'],
            closesResult: true
        ));

        $this->assertSame([[str_repeat('1+', 18) . '2'], ['**0012A0+' . str_repeat('1+', 12)], ['12345,678*SQRT(4)=']], array_map(
            static fn (GaebTakeoffLine $line): array => $line->getValues(),
            $lines
        ));
        $this->assertSame([false, false, true], array_map(static fn (GaebTakeoffLine $line): bool => $line->closesResult(), $lines));
    }

    /**
     * Kennzeichen und Adresse trägt die letzte Zeile (2.2.4, 2.2.6). Adressen bestimmen die Reihenfolge innerhalb der
     * Ordnungszahl (2.2.5): Die Zeilen davor bekommen freie Adressen direkt darunter, nie eine vergebene.
     */
    #[DataProvider('files')]
    public function test_records_in_between_get_free_addresses(string $file): void {
        $line = static fn (string $address): GaebTakeoffLine => new GaebTakeoffLine(formula: '04', values: ['1000', '1000'], address: $address);
        $sum = new GaebTakeoffLine(
            kind: GaebTakeoffLine::KIND_SUBTOTAL,
            formula: '00',
            values: array_fill(0, 12, '1000'),
            address: '0002A0',
            closesResult: true,
            subtotalIndex: 'B'
        );
        $boq = $this->reread($file, [
            new GaebItem(reference: '01.02.0010', takeoffLines: [$line('1Z5'), $sum]),
            new GaebItem(reference: '01.02.0020', takeoffLines: [$line('0001Z8'), new GaebTakeoffLine(formula: '91', values: ['2A0*2='], address: '0002B0')]),
        ]);

        $lines = $boq->getItems()[0]->getTakeoffLines();
        $this->assertSame(['1Z5', '0001Z7', '0001Z9', '0002A0'], array_map(static fn (GaebTakeoffLine $line): ?string => $line->getAddress(), $lines));
        $this->assertSame([' ', ' ', ' ', 'Z'], array_map(static fn (GaebTakeoffLine $line): string => $line->getKind(), $lines));
        $this->assertSame([null, 'B', 'B', 'B'], array_map(static fn (GaebTakeoffLine $line): ?string => $line->getSubtotalIndex(), $lines));
        $this->assertSame(12.0, (new GaebTakeoffCalculator)->document($boq)['01.02.0010']['results']['0002A0']);
    }

    /** Ein Aufmaß ohne Adressen bekommt keine: Dort gilt die Reihenfolge der Datei. */
    #[DataProvider('files')]
    public function test_lines_without_an_address_stay_without(string $file): void {
        $item = $this->reread($file, [new GaebItem(reference: '01.02.0010', takeoffLines: [
            new GaebTakeoffLine(formula: '31', values: array_fill(0, 7, '1000'), closesResult: true),
            new GaebTakeoffLine(formula: '04', values: ['1000', '1000'], address: '0001A0'),
        ])])->getItems()[0];

        $this->assertSame([null, null, '0001A0'], array_map(static fn (GaebTakeoffLine $line): ?string => $line->getAddress(), $item->getTakeoffLines()));
    }

    /** Zwei Mittel hintereinander bleiben zwei, und ein offenes über zwei Zeilen wird nicht vorzeitig geschlossen. */
    public function test_open_mean_of_several_lines_is_closed_once(): void {
        $values = ['1000', '2000', '3000', '4000', '5000', '6000'];
        $item = new GaebItem(reference: '01.02.0010', takeoffLines: [
            new GaebTakeoffLine(formula: '31', values: $values),
            new GaebTakeoffLine(formula: '31', values: ['7000', '8000', '9000', '10000', '11000', '12000'], closesResult: true),
            new GaebTakeoffLine(formula: '31', values: $values),
        ]);

        $survey = (new GaebTakeoffCalculator)->total($this->reread('X31', [$item])->getItems()[0]);
        $this->assertSame([], $survey['skipped']);
        $this->assertSame(10.0, $survey['quantity']);
    }

    /** @return iterable<string, array{string}> */
    public static function files(): iterable {
        foreach (array_keys(self::FILES) as $file) {
            yield $file => [$file];
        }
    }

    /** @param list<string> $values */
    private static function closed(string $formula, array $values): GaebTakeoffLine {
        return new GaebTakeoffLine(formula: $formula, values: $values, closesResult: true);
    }

    /** @return array<string, array{GaebTakeoffLine, string, string}> Zeile, Feld und Grund */
    public static function refusals(): array {
        return [
            'Wert' => [self::closed('04', ['2000', '1234567']), 'Wert', '„1234567“ hat 7 Stellen, Platz ist für 6'],
            'erster Wert' => [self::closed('04', ['1234567890', '2000']), 'Wert', '„1234567890“ hat 10 Stellen, Platz ist für 9'],
            'Summand' => [self::closed('00', ['1000', '1234567890']), 'Wert', '„1234567890“ hat 10 Stellen, Platz ist für 9'],
            'Koordinate' => [self::closed('22', ['0', '0', '-123456', '0', '0', '1000']), 'Wert', '„-123456“ hat 7 Stellen, Platz ist für 6'],
            'fehlender Wert' => [self::closed('31', ['1000', '', '1000', '1000', '1000', '1000']), 'Wert', '2 ist leer'],
            'fehlende Höhe' => [self::closed('04', ['1000', '1000', '']), 'Wert', '3 ist leer'],
            'fehlende Koordinate vor der Dicke' => [self::closed('22', ['0', '0', '1000', '', '500']), 'Wert', '4 ist leer'],
            'Werte des Quaders' => [self::closed('04', ['1000', '1000', '1000', '1000']), 'Werte', '4 angegeben, die Formel 04 nimmt höchstens 3'],
            'Werte des Pyramidenstumpfs' => [self::closed('15', array_fill(0, 6, '1000')), 'Werte', '6 angegeben, die Formel 15 nimmt höchstens 5'],
            'Werte ohne Formel' => [new GaebTakeoffLine(values: array_fill(0, 6, '1000')), 'Werte', '6 angegeben, der Satz nimmt höchstens 5'],
            'Rechenansatz über 20 Sätze' => [self::closed('00', array_fill(0, 101, '1000')), 'Werte', 'brauchen 21 Sätze, zulässig sind 20'],
            'Mittel über 100 Werte' => [self::closed('31', array_fill(0, 101, '1000')), 'Werte', '101 angegeben, die Formel 31 nimmt höchstens 100'],
            'zwei freie Formeln' => [self::closed('91', ['1+2', '3+4']), 'Werte', '2 angegeben, die Formel 91 nimmt höchstens 1'],
            'Zahl der freien Formel' => [self::closed('91', ['1+' . str_repeat('1', 39)]), 'Wert', 'hat 39 Stellen, Platz ist für 38'],
            'offenes Rechenzeichen' => [self::closed('00', ['1000', '+']), 'Wert', 'fehlt hinter dem Rechenzeichen „+“'],
            'zwei Rechenzeichen' => [new GaebTakeoffLine(formula: '00', values: ['1000', '*', '-', '2000'], closesResult: true), 'Wert', 'fehlt hinter dem Rechenzeichen „*“'],
            'Faktor' => [new GaebTakeoffLine(factor: '-1000000', formula: '04', values: ['1000', '1000']), 'Faktor', '„1000000“ hat 7 Stellen, Platz ist für 6'],
            'Formel' => [self::closed('104', ['1000']), 'Formel', '„104“ hat 3 Stellen, Platz ist für 2'],
            'Adresse' => [new GaebTakeoffLine(formula: '04', values: ['1000', '1000'], address: '00001A0'), 'Adresse', '„00001A0“ hat 7 Stellen, Platz ist für 6'],
            'Adresse des Kommentars' => [new GaebTakeoffLine(kind: '*', explanation: 'Text', address: '00001A0'), 'Adresse', '„00001A0“ hat 7 Stellen, Platz ist für 6'],
            'Kennzeichen' => [new GaebTakeoffLine(kind: 'HZ', formula: '04', values: ['1000', '1000']), 'Kennzeichen', '„HZ“ hat 2 Stellen, Platz ist für 1'],
            'Index' => [new GaebTakeoffLine(formula: '04', values: ['1000', '1000'], subtotalIndex: 'AB'), 'Zwischensummen-Index', '„AB“ hat 2 Stellen, Platz ist für 1'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_what_does_not_fit_is_refused_by_name(GaebTakeoffLine $line, string $field, string $reason): void {
        $row = $line->getAddress() ?? '2';
        foreach (array_keys(self::FILES) as $file) {
            try {
                $this->written($file, [new GaebItem(reference: '01.02.0010', takeoffLines: [new GaebTakeoffLine(formula: '04', values: ['1000', '1000']), $line])]);
                $this->fail("{$file}: geschrieben statt abgelehnt.");
            } catch (TakeoffRecordException $e) {
                $this->assertSame(['01.02.0010', $row, $field], [$e->getItem(), $e->getRow(), $e->getField()]);
                $this->assertStringContainsString("(Position 01.02.0010, Zeile {$row}): {$field} ", $e->getMessage());
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    /** Ist vor der Zeile keine Adresse frei, wäre die Reihenfolge der Sätze nicht mehr bestimmt. */
    public function test_missing_room_for_addresses_is_refused(): void {
        $this->expectException(TakeoffRecordException::class);
        $this->expectExceptionMessage('(Position 01.02.0010, Zeile 0001A2): Adresse „0001A2“ lässt davor nur 1 von 2 nötigen Adressen frei');

        $this->written('DA11', [new GaebItem(reference: '01.02.0010', takeoffLines: [
            new GaebTakeoffLine(kind: '*', explanation: 'Text', address: '0001A0'),
            new GaebTakeoffLine(formula: '00', values: array_fill(0, 12, '1000'), address: '0001A2', closesResult: true),
        ])]);
    }

    /** Ein Satz ist ein Satz: Was mehrere braucht, schreibt render() nicht gekürzt. */
    public function test_a_single_record_is_never_cut(): void {
        $this->expectException(TakeoffRecordException::class);
        $this->expectExceptionMessage('Werte brauchen 2 Sätze');

        (new GaebTakeoffRecord)->render(new GaebTakeoffLine(formula: '31', values: array_fill(0, 6, '1000'), closesResult: true));
    }

    /** Erläuterungen dürfen kürzer werden, aber nicht unbemerkt; ein Umbruch darin zerlegte den Satz der DA11. */
    #[DataProvider('files')]
    public function test_shortened_explanations_are_reported(string $file): void {
        $boq = new GaebBoq(items: [new GaebItem(reference: '01.02.0010', takeoffLines: [
            new GaebTakeoffLine(kind: '*', explanation: "Achse 1\nbis 3", address: '0001A0'),
            new GaebTakeoffLine(kind: '*', explanation: str_repeat('Text ', 12), address: '0001B0'),
            new GaebTakeoffLine(explanation: 'Fensterbrüstung', formula: '04', values: ['1000', '1000']),
            new GaebTakeoffLine(explanation: 'Wand West', formula: '04', values: ['1000', '1000']),
        ])]);
        $result = (new GaebWriter)->write($boq, self::FILES[$file][0], GaebPhase::QuantitySurvey);

        $this->assertContains(
            '2 Erläuterung(en) des Aufmaßes sind länger als ihr Feld und wurden gekürzt (01.02.0010, Zeile 0001B0; 01.02.0010, Zeile 3).',
            $result['losses']
        );
        $lines = (new GaebReader)->read($result['content'], self::FILES[$file][1])->getItems()[0]->getTakeoffLines();
        $this->assertCount(4, $lines);
        $this->assertSame(['Achse 1 bis 3', 'Fensterbr', 'Wand West'], [$lines[0]->getExplanation(), $lines[2]->getExplanation(), $lines[3]->getExplanation()]);
    }

    /** Schreiber und Rechner nehmen je Formel dieselbe Anzahl von Werten an. */
    public function test_writer_and_calculator_agree_on_the_number_of_values(): void {
        $record = new GaebTakeoffRecord;
        $calculator = new GaebTakeoffCalculator;

        foreach (['01', '02', '03', '04', '05', '07', '08', '09', '10', '11', '12', '13', '14', '15', '20', '23', '25'] as $formula) {
            for ($count = 2; $count <= 6; $count++) {
                $line = new GaebTakeoffLine(formula: $formula, values: array_fill(0, $count, '1000'), closesResult: true);
                $tooMany = str_contains(implode($calculator->total(new GaebItem(reference: '1', takeoffLines: [$line]))['skipped']), 'die Formel nimmt höchstens');
                $refused = false;
                try {
                    $record->render($line);
                } catch (TakeoffRecordException) {
                    $refused = true;
                }
                $this->assertSame($tooMany, $refused, "Formel {$formula} mit {$count} Werten");
            }
        }
    }
}
