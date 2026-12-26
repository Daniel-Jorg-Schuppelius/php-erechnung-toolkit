<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebTakeoffTest.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace Tests\Parsers;

use ERechnungToolkit\Entities\Gaeb\GaebItem;
use ERechnungToolkit\Helper\Gaeb\{GaebTakeoffCalculator, GaebTakeoffRecord};
use ERechnungToolkit\Parsers\GaebDaXmlParser;
use Tests\Contracts\BaseTestCase;

/**
 * Tests for the quantity survey (X31, REB-VB 23.003). The column layout was
 * verified against the official BVBS test file; the fixture here follows it.
 */
class GaebTakeoffTest extends BaseTestCase {
    /**
     * Baut eine Aufmaßzeile nach dem festen Raster (Spalte 13 = Kennzeichen).
     *
     * @param list<string> $values
     */
    private function row(string $kind, string $explanation, string $factor, string $formula, array $values, string $address): string {
        $row = str_repeat(' ', 12) . $kind
            . mb_substr(str_pad($explanation, 11), 0, 11)
            . str_pad(mb_substr($factor, 0, 5), 5, ' ', STR_PAD_LEFT)
            . str_pad(mb_substr($formula, 0, 2), 2, ' ', STR_PAD_LEFT)
            . '  ';
        foreach (array_pad($values, 5, '') as $value) {
            $row .= str_pad(mb_substr((string) $value, 0, 7), 7, ' ', STR_PAD_LEFT);
        }
        $row .= ' ' . str_pad($address, 6);

        return $row . str_repeat(' ', max(0, 80 - mb_strlen($row)));
    }

    /** @param list<string> $rows */
    private function file(array $rows): string {
        $items = '';
        foreach ($rows as $row) {
            $items .= '<QDetermItem><QTakeoff Row="' . htmlspecialchars($row, ENT_XML1) . '"/></QDetermItem>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<GAEB xmlns="http://www.gaeb.de/GAEB_DA_XML/DA31/3.3">'
            . '<GAEBInfo><Version>3.3</Version><VersDate>2021-05</VersDate><Date>2026-01-01</Date></GAEBInfo>'
            . '<QtyDeterm><DP>31</DP><BoQ ID="B1"><BoQBody><Itemlist>'
            . '<Item ID="I1" RNoPart="0010"><QtyDeterm>' . $items . '</QtyDeterm></Item>'
            . '</Itemlist></BoQBody></BoQ></QtyDeterm></GAEB>';
    }

    public function test_reads_kind_formula_values_and_address(): void {
        $xml = $this->file([
            $this->row(' ', 'Achse 1', '', '05', ['12330', '18550', '4650', '5120'], '0003B0'),
            $this->row(' ', 'Achse 2', '20000', '05', ['6450', '7340'], '0003C0'),
        ]);

        $lines = (new GaebDaXmlParser)->parse($xml)->getItems()[0]->getTakeoffLines();

        $this->assertCount(2, $lines);
        $this->assertSame('Achse 1', $lines[0]->getExplanation());
        $this->assertSame('05', $lines[0]->getFormula());
        $this->assertSame(['12330', '18550', '4650', '5120'], $lines[0]->getValues());
        $this->assertSame('0003B0', $lines[0]->getAddress());
        $this->assertSame('20000', $lines[1]->getFactor());
    }

    /**
     * Umlaute dürfen das Raster nicht verschieben: die Spalten zählen Zeichen,
     * `substr` zählt Bytes - „Aufmaß" verschiebt sonst alles dahinter.
     */
    public function test_umlauts_do_not_shift_the_columns(): void {
        $xml = $this->file([
            $this->row('*', 'Aufmaß am 11 12 2020', '', '', [], '0001B0'),
            $this->row(' ', 'Grabentiefe', '', '04', ['19000', '6500'], '0001C0'),
        ]);

        $lines = (new GaebDaXmlParser)->parse($xml)->getItems()[0]->getTakeoffLines();

        $this->assertTrue($lines[0]->isComment());
        $this->assertStringContainsString('Aufmaß', (string) $lines[0]->getExplanation());
        $this->assertSame('0001B0', $lines[0]->getAddress());
        $this->assertSame('04', $lines[1]->getFormula());
        $this->assertSame(['19000', '6500'], $lines[1]->getValues());
        $this->assertSame('0001C0', $lines[1]->getAddress());
    }

    /** Hilfswerte zählen nicht zur Menge, Kommentare erst recht nicht. */
    public function test_helpers_and_comments_stay_out_of_the_quantity(): void {
        $xml = $this->file([
            $this->row('*', 'Hinweis', '', '', [], '0004B0'),
            $this->row('H', 'Hilfswert', '', '04', ['2120', '2560'], '0004C0'),
            $this->row(' ', 'Graben A', '', '04', ['2050', '2700'], '0004D0'),
            $this->row('Z', 'Teil 1', '', '04', ['3500', '4600'], '0004E0'),
        ]);

        $lines = (new GaebDaXmlParser)->parse($xml)->getItems()[0]->getTakeoffLines();

        $this->assertFalse($lines[0]->countsTowardsQuantity());
        $this->assertTrue($lines[1]->isHelper());
        $this->assertFalse($lines[1]->countsTowardsQuantity());
        $this->assertTrue($lines[2]->countsTowardsQuantity());
        $this->assertTrue($lines[3]->isSubtotal());
    }

    /** Die freie Formel 91 trägt einen Ausdruck, keine Wertfelder. */
    public function test_free_formula_carries_an_expression(): void {
        $row = str_repeat(' ', 12) . ' ' . str_repeat(' ', 16) . '91(4,55 + 5,12) * 2=';
        $row = str_pad($row, 69) . '0008B0';
        $xml = $this->file([$row . str_repeat(' ', max(0, 80 - mb_strlen($row)))]);

        $line = (new GaebDaXmlParser)->parse($xml)->getItems()[0]->getTakeoffLines()[0];

        $this->assertSame('91', $line->getFormula());
        $this->assertSame('(4,55 + 5,12) * 2=', $line->getValues()[0]);
        $this->assertTrue($line->closesResult());
    }

    /**
     * Baut einen Satz aus seinen fünf Wertfeldern und Stelle 69 (Rechenzeichen des Folgewertes oder `=`).
     *
     * @param array{string, string, string, string, string} $fields
     */
    private function record(string $formula, array $fields, string $closing, string $address, string $explanation = ''): string {
        return str_repeat(' ', 13) . str_pad($explanation, 16) . $formula
            . str_pad($fields[0], 9, ' ', STR_PAD_LEFT)
            // Werte stehen rechtsbündig, der Abschluss an der Stelle des Rechenzeichens.
            . implode('', array_map(static fn (string $field): string => str_pad($field, 7, ' ', $field === '=' ? STR_PAD_RIGHT : STR_PAD_LEFT), array_slice($fields, 1)))
            . $closing . $address . str_repeat(' ', 5);
    }

    /**
     * Rechnet die Sätze als eine Position und prüft nebenbei, dass jeder Satz unverändert wieder herauskommt.
     *
     * @return array{quantity: float, lines: int, skipped: list<string>, results: array<string, float>}
     */
    private function survey(string ...$rows): array {
        $record = new GaebTakeoffRecord;
        $lines = array_map($record->parse(...), array_values($rows));
        $this->assertSame(array_values($rows), array_map($record->render(...), $lines));

        return (new GaebTakeoffCalculator)->total(new GaebItem(reference: '1', takeoffLines: $lines));
    }

    /** Auch Mal und Geteilt stehen hinter dem fünften Wert: 1 + 2 + 3 + 4 + 5 * 6 = 40, 1 + 2 + 3 + 4 + 8 / 2 = 14. */
    public function test_operator_behind_the_last_field_is_kept(): void {
        $survey = $this->survey(
            $this->record('00', ['1000', '+  2000', '+  3000', '+  4000', '+  5000'], '*', '0001A0'),
            $this->record('00', ['6000', '=', '', '', ''], ' ', '0001B0'),
            $this->record('00', ['1000', '+  2000', '+  3000', '+  4000', '+  8000'], '/', '0001C0'),
            $this->record('00', ['2000', '=', '', '', ''], ' ', '0001D0'),
        );

        $this->assertSame(['0001B0' => 40.0, '0001D0' => 14.0], $survey['results']);
    }

    /**
     * Die Dicke D steht bei den Koordinaten im ersten Wertbereich der letzten Zeile (REB-VB 23.003, 2.1.2), vor den
     * Koordinaten oder allein. Vieleck 10 x 10 m, 0,500 m dick = 50 m³; Linienzug 30 m, 2,000 m breit = 60 m².
     */
    public function test_thickness_stands_in_front_of_the_coordinates(): void {
        $start = ['', '0', '0', '10000', '0'];
        $square = $this->survey(
            $this->record('22', $start, ' ', '0001A0'),
            $this->record('22', ['500', '10000', '10000', '0', '10000'], '=', '0001B0'),
        );
        $this->assertSame([], $square['skipped']);
        $this->assertEqualsWithDelta(50.0, $square['quantity'], 0.0001);

        $alone = $this->survey(
            $this->record('21', $start, ' ', '0001A0'),
            $this->record('21', ['', '10000', '10000', '0', '10000'], ' ', '0001B0'),
            $this->record('21', ['2000', '=', '', '', ''], ' ', '0001C0'),
        );
        $this->assertSame([], $alone['skipped']);
        $this->assertEqualsWithDelta(60.0, $alone['quantity'], 0.0001);
    }

    /** Koordinaten ab dem ersten Wertbereich sind keine Dicke: vier Werte sind zwei Punkte, Abstand 5 m. */
    public function test_coordinates_may_start_in_the_first_field(): void {
        $line = (new GaebTakeoffRecord)->parse($this->record('21', ['0', '0', '3000', '4000', '='], ' ', '0001A0'));

        $this->assertSame(['0', '0', '3000', '4000'], $line->getValues());
        $this->assertSame(5.0, (new GaebTakeoffCalculator)->total(new GaebItem(reference: '1', takeoffLines: [$line]))['quantity']);
    }

    /**
     * Ein leeres Feld zwischen den Werten bleibt als Lücke stehen. Rückte der Rest auf, wäre im Kreissektor die Höhe
     * der Winkel und im Trapez die Höhe die zweite Seite.
     */
    public function test_gap_between_the_values_is_reported(): void {
        $survey = $this->survey(
            $this->record('07', ['4000', '', '2000', '', ''], ' ', '0001A0'),
            $this->record('05', ['4000', '', '2000', '3000', ''], ' ', '0001B0'),
            $this->record('04', ['4000', '2000', '', '', ''], ' ', '0001C0'),
        );

        $this->assertSame(['0001C0' => 8.0], $survey['results']);
        $this->assertCount(2, $survey['skipped']);
        $this->assertStringContainsString('ein Wertfeld ist leer', $survey['skipped'][0]);
    }

    /** Ein Abzug braucht keine Anzahl: Das Minus allein heißt -1 (REB-VB 23.003, 2.2.8). 8 - 2 = 6. */
    public function test_minus_without_a_factor_subtracts(): void {
        $door = $this->record('04', ['2000', '1000', '', '', ''], ' ', '0001B0');
        $survey = $this->survey(
            $this->record('04', ['4000', '2000', '', '', ''], ' ', '0001A0'),
            mb_substr($door, 0, 22) . '-' . mb_substr($door, 23),
        );

        $this->assertSame([], $survey['skipped']);
        $this->assertSame(6.0, $survey['quantity']);
    }

    /** Ein Gleichheitszeichen in der Erläuterung schließt keine Rechnung: Mittel aus 1 bis 5 und 9 = 4. */
    public function test_equals_sign_in_the_explanation_does_not_close(): void {
        $survey = $this->survey(
            $this->record('31', ['1000', '2000', '3000', '4000', '5000'], ' ', '0001A0', 'b=2,5'),
            $this->record('31', ['9000', '=', '', '', ''], ' ', '0001B0'),
        );

        $this->assertSame(['0001B0' => 4.0], $survey['results']);
    }

    /** Text in den Wertfeldern einer Zeile ohne Formelnummer ist keiner; Zahlen dort werden genannt. */
    public function test_record_without_a_formula_is_reported_only_with_values(): void {
        $survey = $this->survey(
            $this->record('  ', ['', '', '', '', ''], ' ', '0001A0', 'Achse 1'),
            $this->record('  ', ['4000', '2000', '', '', ''], ' ', '0001B0', 'Achse 2'),
        );

        $this->assertSame(['Werte ohne Formelnummer werden nicht berechnet (Zeile 0001B0).'], $survey['skipped']);
    }
}
