<?php
/*
 * Created on   : Sun Aug 17 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebTakeoffRecord.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use CommonToolkit\Helper\Data\StringHelper;
use ERechnungToolkit\Entities\Gaeb\GaebTakeoffLine;
use ERechnungToolkit\Exceptions\TakeoffRecordException;

/**
 * Reads and writes the fixed 80 character record of REB-VB 23.003.
 *
 * Both directions live here so the column layout exists exactly once: the X31
 * carries the record inside its `QTakeoff` attribute, the DA11 file writes it
 * as a line of its own, and both must agree down to the single blank.
 *
 * The column layout is the one verified against the BVBS test file:
 *
 * ```
 *  0-10  frei (in DA XML leer, in der DA11-Datei Datenart und Ordnungszahl)
 *    11  Zwischensummen-Index (V)
 *    12  Kennzeichen (' ', '*' Kommentar, 'H' Hilfswert, 'Z' Zwischensumme, 'P' Positionssumme, 'S' Schätzmenge)
 * 13-21  Erläuterung (bei Kommentarzeilen 13-68)
 *    22  Vorzeichen des Faktors
 * 23-28  Faktor
 * 29-30  Formelnummer
 * 31-67  fünf Wertfelder (9 + 4x7), rechtsbündig; Formel 91: Ausdruck ab 31
 *        Formeln 21/22: Dicke D im ersten Feld, Koordinaten ab dem zweiten
 *    68  Rechenzeichen des Folgewertes bzw. Abschluss `=`
 * 69-74  Adresse
 * ```
 *
 * Ein Round-Trip ist **wertegleich, nicht byteweise gleich**: Werte und Abschluss
 * stehen danach an der Stelle, die der Satzaufbau vorsieht. Ein leeres Feld
 * zwischen den Werten bleibt als leerer Eintrag erhalten - sonst rückte der Wert
 * dahinter an den Platz eines anderen.
 *
 * Geschrieben wird nur, was unverfälscht passt: {@see split()} verteilt eine Zeile
 * auf mehrere Sätze, wo die Formel das erlaubt, alles Übrige lehnt der Schreiber mit
 * einer {@see TakeoffRecordException} ab. Gekürzt werden allein Erläuterungen.
 */
final class GaebTakeoffRecord {
    private const LENGTH = 80;

    /**
     * Offset und Breite der fünf Wertfelder. Das erste ist breiter; die
     * übrigen tragen das Rechenzeichen an ihrer ersten Stelle (REB-VB 23.003,
     * Abschnitt 2.2.2.2 - Stellen 32-40, 41-47, 48-54, 55-61, 62-68).
     */
    private const VALUE_FIELDS = [[31, 9], [40, 7], [47, 7], [54, 7], [61, 7]];

    /** Stelle 69: letztes Rechenzeichen bzw. Abschluss der Rechnung. */
    private const CLOSING_COLUMN = 68;

    /** Rechenzeichen zwischen den Werten (REB-VB 23.003, Abschnitt 2.1.3). */
    private const OPERATORS = ['+', '-', '*', '/'];

    /** Koordinatenformeln: Vor ihren Wertepaaren steht im ersten Feld die Dicke D. */
    private const COORDINATES = ['21', '22'];

    /** Formeln mit Rechenzeichen zwischen den Werten (REB-VB 23.003, 2.1.3 und Tabelle 1). */
    private const WITH_OPERATORS = ['00', '20', '30'];

    /** Formeln, deren Werte über mehrere Sätze laufen; bei allen anderen zählt die Stelle des Wertes. */
    private const FLOWING = ['00', '21', '22', '30', '31', '32'];

    /** Einzeln gilt ein Mittelwert auch ohne `=`, über mehrere Sätze verlangt er den Abschluss. */
    private const MEANS = ['31', '32'];

    /** Meiste Werte je Zeile einer Formel, die Höhe eingeschlossen (REB-VB 23.003, Tabelle 1). */
    public const MAX_VALUES = [
        '01' => 3, '02' => 4, '03' => 4, '04' => 3, '05' => 4, '07' => 3, '08' => 4, '09' => 3, '10' => 3,
        '11' => 4, '12' => 4, '13' => 5, '14' => 5, '15' => 5, '20' => 2, '23' => 5, '25' => 4,
    ];

    /** Meiste Werte über alle Sätze eines Ansatzes; der Ausdruck der freien Formel ist einer (Tabelle 1). */
    private const MAX_TOTAL = ['30' => 100, '31' => 100, '32' => 100, '91' => 1];

    /** Sätze, die ein Ansatz mit Rechenzeichen oder in freier Schreibweise höchstens umfasst (2.1.3, 2.1.4). */
    private const MAX_RECORDS = 20;

    /** Stellen der freien Formel (32-69), des Kommentars (14-69) und der Erläuterung (14-22). */
    private const EXPRESSION_LENGTH = 38;
    private const COMMENT_LENGTH = 56;
    private const EXPLANATION_LENGTH = 9;

    /**
     * Reads one record. Everything before column 12 belongs to the file around
     * it (data type, ordinal number) and is left to the caller.
     */
    public function parse(string $row): GaebTakeoffLine {
        // Zeichen zählen, nicht Bytes: „Aufmaß" verschiebt sonst jede folgende
        // Spalte, weil ein Umlaut in UTF-8 zwei Bytes belegt.
        $row .= str_repeat(' ', max(0, self::LENGTH - mb_strlen($row)));

        $kind = mb_substr($row, 12, 1);
        if ($kind === GaebTakeoffLine::KIND_COMMENT) {
            // Eine Kommentarzeile trägt nur Text - keine Felder.
            return new GaebTakeoffLine(
                kind: $kind,
                explanation: $this->read($row, 13, 56),
                address: $this->read($row, 69, 6),
                subtotalIndex: $this->read($row, 11, 1),
            );
        }

        $sign = trim(mb_substr($row, 22, 1));
        $factor = $this->read($row, 23, 6);
        $formula = $this->read($row, 29, 2);

        $values = [];
        if ($formula === '91') {
            // Die freie Formel kennt keine Wertfelder: alles hinter ihrer
            // Nummer ist ein Ausdruck, der über mehrere Zeilen laufen darf.
            $expression = rtrim(mb_substr($row, 31, 38));
            if ($expression !== '') {
                $values[] = ltrim($expression);
            }
        } else {
            $values = $this->values($row, in_array($formula, self::COORDINATES, true));

            // Das letzte Rechenzeichen gehört bereits zum ersten Wert der
            // Folgezeile; als eigener Eintrag bleibt es erhalten.
            $carry = mb_substr($row, self::CLOSING_COLUMN, 1);
            if (in_array($carry, self::OPERATORS, true)) {
                $values[] = $carry;
            }
        }

        return new GaebTakeoffLine(
            kind: $kind === '' ? ' ' : $kind,
            explanation: $this->read($row, 13, 9),
            // Ein Minus ohne Zahl ist ein Abzug: der Ansatz zählt einmal, mit negativem Vorzeichen.
            factor: $sign === '-' ? '-' . $factor : $factor,
            formula: $formula,
            values: $values,
            address: $this->read($row, 69, 6),
            // Ein Gleichheitszeichen schließt die Rechnung ab, aber nur hinter
            // den Werten - in der Erläuterung ist es Text.
            closesResult: str_contains(mb_substr($row, 31, 38), '='),
            subtotalIndex: $this->read($row, 11, 1),
        );
    }

    /**
     * Value fields up to the last one in use.
     *
     * @return list<string>
     */
    private function values(string $row, bool $coordinates): array {
        $values = [];
        foreach (self::VALUE_FIELDS as [$offset, $width]) {
            // Das Gleichheitszeichen schließt die Rechnung ab und ist kein
            // Wert - sonst zählt es als zusätzliche Koordinate.
            $values[] = trim(str_replace('=', '', mb_substr($row, $offset, $width)));
        }

        $thickness = $coordinates ? array_shift($values) : '';
        while ($values !== [] && $values[count($values) - 1] === '') {
            array_pop($values);
        }
        if ($thickness === '') {
            return $values;
        }

        // Die Dicke rückt hinter die Koordinaten, wo das Rechenwerk sie erwartet. Fehlt den
        // Werten dahinter einer zum Paar, ist das erste Feld selbst eine Koordinate.
        return count($values) % 2 === 0 ? [...$values, $thickness] : [$thickness, ...$values];
    }

    private function read(string $row, int $offset, int $length): ?string {
        $value = trim(mb_substr($row, $offset, $length));

        return $value === '' ? null : $value;
    }

    /**
     * The lines a line takes in the file, one for each record: the line itself, or
     * parts of it that carry the factor first and mark, address and `=` last
     * (REB-VB 23.003, 2.2.4, 2.2.6 and 2.2.8). The parts before the last have no
     * address yet; which ones are free only the document knows.
     *
     * @param  bool $alone no other line belongs to the calculation; a mean across records then gets its `=`
     * @return non-empty-list<GaebTakeoffLine>
     *
     * @throws TakeoffRecordException If the line does not fit even so
     */
    public function split(GaebTakeoffLine $line, bool $alone = false): array {
        $records = $this->records($line);
        $last = count($records) - 1;
        if ($last === 0) {
            return [$line];
        }

        $lines = [];
        foreach ($records as $index => $values) {
            $lines[] = new GaebTakeoffLine(
                kind: $index === $last ? $line->getKind() : ' ',
                explanation: $index === 0 ? $line->getExplanation() : null,
                factor: $index === 0 ? $line->getFactor() : null,
                formula: $line->getFormula(),
                values: $values,
                address: $index === $last ? $line->getAddress() : null,
                closesResult: $index === $last && ($line->closesResult() || ($alone && in_array($line->getFormula(), self::MEANS, true))),
                subtotalIndex: $line->getSubtotalIndex(),
            );
        }

        return $lines;
    }

    /**
     * Writes one record. A line that needs more of them goes through {@see split()} first.
     *
     * @throws TakeoffRecordException If a field does not fit; only the explanation is cut
     */
    public function render(GaebTakeoffLine $line): string {
        $row = str_repeat(' ', self::LENGTH);
        $row = $this->put($row, 11, $this->within('Zwischensummen-Index', (string) $line->getSubtotalIndex(), 1));
        $row = $this->put($row, 12, $this->within('Kennzeichen', $line->getKind(), 1));
        $row = $this->put($row, 13, mb_substr($this->explanation($line), 0, $this->explanationLength($line)));
        // Die Blatt-Nummer steht rechtsbündig (REB-VB 23.003, 2.2.5).
        $row = $this->put($row, 69, $this->right($this->within('Adresse', (string) $line->getAddress(), 6), 6));

        if ($line->isComment()) {
            // Die Kommentarzeile trägt nur Text - keine Felder, kein Abschluss.
            return $row;
        }

        $factor = trim((string) $line->getFactor());
        if ($factor !== '') {
            // Das Vorzeichen steht in einer eigenen Spalte vor dem Betrag.
            $signed = in_array($factor[0], ['+', '-'], true);
            $row = $this->put($row, 22, $factor[0] === '-' ? '-' : '');
            $row = $this->put($row, 23, $this->right($this->within('Faktor', $signed ? ltrim(substr($factor, 1)) : $factor, 6), 6));
        }

        $formula = (string) $line->getFormula();
        $row = $this->put($row, 29, $this->right($this->within('Formel', $formula, 2), 2));

        $records = $this->records($line);
        if (count($records) > 1) {
            throw new TakeoffRecordException('Werte', 'brauchen ' . count($records) . ' Sätze');
        }

        // Die freie Formel kennt keine Wertfelder; ihr Ausdruck trägt den Abschluss in sich.
        return $formula === '91'
            ? $this->put($row, 31, $records[0][0] ?? '')
            : $this->fields($row, $formula, $records[0], $line->closesResult());
    }

    /** Is the explanation longer than its field, so that {@see render()} cuts it? */
    public function shortens(GaebTakeoffLine $line): bool {
        return mb_strlen(rtrim($this->explanation($line))) > $this->explanationLength($line);
    }

    /** Ein Zeilenumbruch in der Erläuterung zerlegte den Satz der DA11 in zwei. */
    private function explanation(GaebTakeoffLine $line): string {
        return preg_replace('/[\x00-\x1F\x7F]/', ' ', (string) $line->getExplanation()) ?? '';
    }

    private function explanationLength(GaebTakeoffLine $line): int {
        return $line->isComment() ? self::COMMENT_LENGTH : self::EXPLANATION_LENGTH;
    }

    /**
     * Setzt die Wertfelder mit Rechenzeichen und Abschluss.
     *
     * @param list<string> $values Werte eines Satzes, wie {@see records()} sie liefert
     */
    private function fields(string $row, string $formula, array $values, bool $closes): string {
        // Ein reiner Vorzeichen-Eintrag hinter dem letzten Feld gehört zum
        // ersten Wert der Folgezeile.
        $carry = in_array($values[count($values) - 1] ?? '', self::OPERATORS, true) ? (string) array_pop($values) : '';
        if ($carry !== '' && $closes) {
            throw $this->missingValue($carry);
        }

        // Die Koordinatenformeln beginnen mit dem zweiten Feld; das breite erste
        // trägt die Dicke, den überzähligen Wert hinter den Paaren.
        $first = in_array($formula, self::COORDINATES, true) ? 1 : 0;
        if ($first === 1 && count($values) % 2 === 1) {
            [$offset, $width] = self::VALUE_FIELDS[0];
            $row = $this->put($row, $offset, $this->right((string) array_pop($values), $width));
        }

        foreach ($values as $index => $value) {
            [$offset, $width] = self::VALUE_FIELDS[$first + $index];
            if ($offset > self::VALUE_FIELDS[0][0] && $this->hasOperator($formula, $value)) {
                // Das Rechenzeichen steht an der ersten Stelle des Feldes, der Wert rechtsbündig dahinter.
                $value = $value[0] . $this->right(ltrim(substr($value, 1)), $width - 1);
            }
            $row = $this->put($row, $offset, $this->right($value, $width));
        }

        // Der Abschluss steht unmittelbar hinter dem letzten belegten Wertfeld, dort auch das
        // Rechenzeichen zum nächsten Satz; sind alle belegt, grenzt er direkt an die Adresse.
        $next = self::VALUE_FIELDS[$first + count($values)][0] ?? self::CLOSING_COLUMN;

        return $this->put($row, in_array($formula, self::WITH_OPERATORS, true) || $closes ? $next : self::CLOSING_COLUMN, $closes ? '=' : $carry);
    }

    /**
     * Values of every record the line takes, each of them checked against its field.
     * Behind an operator formula that goes on, the operator of the next value stands
     * at the end - just as {@see parse()} reads it.
     *
     * @return non-empty-list<list<string>>
     */
    private function records(GaebTakeoffLine $line): array {
        $formula = (string) $line->getFormula();
        $values = array_map(trim(...), $line->getValues());
        if ($line->isComment()) {
            return [[]];
        }
        if ($formula === '91') {
            $this->atMost($values, $formula);

            return $this->limited($this->expression($values[0] ?? '', $line->closesResult()));
        }

        $carry = in_array($values[count($values) - 1] ?? '', self::OPERATORS, true) ? [(string) array_pop($values)] : [];
        if (in_array($formula, self::WITH_OPERATORS, true)) {
            $values = $this->withOperators($formula === '20' ? $values : array_values(array_filter($values, static fn (string $value): bool => $value !== '')));
        }
        $this->atMost($values, $formula);

        $records = match (true) {
            in_array($formula, self::COORDINATES, true) => $this->points($values),
            in_array($formula, self::FLOWING, true) => $this->flow($formula, $values),
            default => [$values],
        };
        // Am Ende eines Satzes fiele ein leerer Wert beim Lesen weg, auch vor der Dicke: Aus einem
        // fehlenden Wert würde einer weniger.
        $end = in_array($formula, self::COORDINATES, true) && count($values) % 2 === 1 ? -2 : -1;
        if ($formula !== '' && in_array('', count($records) > 1 ? $values : array_slice($values, $end), true)) {
            throw new TakeoffRecordException('Wert', array_search('', $values, true) + 1 . ' ist leer');
        }
        foreach ($records as $record) {
            $this->checkWidths($formula, $record);
        }
        $records[count($records) - 1] = [...$records[count($records) - 1], ...$carry];

        return $formula === '00' ? $this->limited($records) : $records;
    }

    /**
     * Every value behind the first with its operator in front; one without is added
     * (REB-VB 23.003, 2.1.3). An own sign takes the place of a plus. The first value
     * stays as it is: on a continuation line it goes on with what came before.
     *
     * @param  list<string> $values
     * @return list<string>
     */
    private function withOperators(array $values): array {
        $out = [];
        $operator = '';
        foreach ($values as $value) {
            if (in_array($value, self::OPERATORS, true)) {
                $operator = $operator === '' ? $value : throw $this->missingValue($operator);

                continue;
            }
            if ($operator === '' && $out === []) {
                $out[] = $value;

                continue;
            }
            $signs = ['' => '[-+*\/]', '+' => '[-+]'][$operator] ?? null;
            if ($signs !== null && preg_match("/^(?:({$signs})\\s*(.+)|(.+?)\\s*([-+]))$/", $value, $match, PREG_UNMATCHED_AS_NULL) === 1) {
                $operator = $match[1] ?? $match[4] ?? '';
                $value = $match[2] ?? $match[3] ?? '';
            }
            $out[] = ($operator === '' && $value !== '' ? '+' : $operator) . $value;
            $operator = '';
        }

        return $operator === '' ? $out : throw $this->missingValue($operator);
    }

    /**
     * Fills record after record. The first field takes nine places, the others six:
     * a longer value starts a record of its own.
     *
     * @param  list<string> $values
     * @return non-empty-list<list<string>>
     */
    private function flow(string $formula, array $values): array {
        $records = [];
        $record = [];
        foreach ($values as $value) {
            if ($record !== [] && (count($record) === count(self::VALUE_FIELDS) || $this->places($formula, $value) > self::VALUE_FIELDS[1][1] - 1)) {
                if (in_array($formula, self::WITH_OPERATORS, true)) {
                    $record[] = $value[0];
                    $value = ltrim(substr($value, 1));
                }
                $records[] = $record;
                $record = [];
            }
            $record[] = $value;
        }

        return [...$records, $record];
    }

    /**
     * Two points a record; the thickness, the odd value behind the pairs, stays with the last.
     *
     * @param  list<string> $values
     * @return non-empty-list<list<string>>
     */
    private function points(array $values): array {
        $thickness = count($values) % 2 === 1 ? [(string) array_pop($values)] : [];
        $records = array_chunk($values, count(self::VALUE_FIELDS) - 1);
        $last = array_pop($records) ?? [];

        return [...$records, [...$last, ...$thickness]];
    }

    /**
     * Breaks the free formula between its parts: a number, an address, the name of a
     * function and `**` stay whole (REB-VB 23.003, 2.1.4).
     *
     * @return non-empty-list<list<string>>
     */
    private function expression(string $expression, bool $closes): array {
        if ($closes && !str_contains($expression, '=')) {
            $expression .= '=';
        }
        if (mb_strlen($expression) <= self::EXPRESSION_LENGTH) {
            return [$expression === '' ? [] : [$expression]];
        }

        $records = [];
        $record = '';
        preg_match_all('/\*\*|[^-+*\/^:=()\s]+|./s', $expression, $parts);
        foreach ($parts[0] as $part) {
            $this->within('Wert', $part, self::EXPRESSION_LENGTH);
            if (mb_strlen(rtrim($record . $part)) > self::EXPRESSION_LENGTH) {
                $records[] = [rtrim($record)];
                $record = '';
            }
            $record = ltrim($record . $part);
        }

        return [...$records, [$record]];
    }

    /** @param list<string> $record */
    private function checkWidths(string $formula, array $record): void {
        $coordinates = in_array($formula, self::COORDINATES, true);
        foreach ($record as $index => $value) {
            // Im breiten ersten Feld steht der erste Wert, bei den Koordinaten die Dicke am Ende.
            $wide = $coordinates ? $index === count($record) - 1 && count($record) % 2 === 1 : $index === 0;
            $places = $wide ? mb_strlen($value) : $this->places($formula, $value);
            // Ohne Formelnummer sind die Felder Text und kennen kein Rechenzeichen.
            $width = self::VALUE_FIELDS[$wide ? 0 : 1][1] - ($wide || !ctype_digit($formula) ? 0 : 1);
            if ($places > $width) {
                throw $this->tooWide('Wert', $value, $places, $width);
            }
        }
    }

    /** Places a value takes behind the column of its operator. */
    private function places(string $formula, string $value): int {
        return mb_strlen($this->hasOperator($formula, $value) ? ltrim(substr($value, 1)) : $value);
    }

    /** Ein Vorzeichen direkt vor der Zahl gehört zum Wert, ein abgesetztes steht in der Spalte davor. */
    private function hasOperator(string $formula, string $value): bool {
        return preg_match(in_array($formula, self::WITH_OPERATORS, true) ? '/^[-+*\/]/' : '/^[-+*\/]\s/', $value) === 1;
    }

    /** @param list<string> $values */
    private function atMost(array $values, string $formula): void {
        $most = self::MAX_VALUES[$formula] ?? self::MAX_TOTAL[$formula] ?? (in_array($formula, self::FLOWING, true) ? PHP_INT_MAX : count(self::VALUE_FIELDS));
        if (count($values) > $most) {
            throw new TakeoffRecordException('Werte', count($values) . ' angegeben, ' . ($formula === '' ? 'der Satz' : "die Formel {$formula}") . " nimmt höchstens {$most}");
        }
    }

    /**
     * @param  non-empty-list<list<string>> $records
     * @return non-empty-list<list<string>>
     */
    private function limited(array $records): array {
        if (count($records) > self::MAX_RECORDS) {
            throw new TakeoffRecordException('Werte', 'brauchen ' . count($records) . ' Sätze, zulässig sind ' . self::MAX_RECORDS);
        }

        return $records;
    }

    private function within(string $field, string $text, int $width): string {
        $places = mb_strlen($text);

        return $places <= $width ? $text : throw $this->tooWide($field, $text, $places, $width);
    }

    private function tooWide(string $field, string $text, int $places, int $width): TakeoffRecordException {
        return new TakeoffRecordException($field, "„{$text}“ hat {$places} Stellen, Platz ist für {$width}");
    }

    private function missingValue(string $operator): TakeoffRecordException {
        return new TakeoffRecordException('Wert', "fehlt hinter dem Rechenzeichen „{$operator}“");
    }

    private function right(string $text, int $width): string {
        return $text === '' ? '' : StringHelper::pad($text, $width, ' ', STR_PAD_LEFT);
    }

    /** Setzt einen Text an eine feste Spalte, ohne die Satzlänge zu verändern. */
    private function put(string $row, int $offset, string $text): string {
        if ($text === '') {
            return $row;
        }
        $length = mb_strlen($text);

        return mb_substr($row, 0, $offset) . $text . mb_substr($row, $offset + $length);
    }
}
