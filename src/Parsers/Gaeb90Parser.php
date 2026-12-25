<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb90Parser.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Parsers;

use CommonToolkit\Enums\CurrencyCode;
use CommonToolkit\Helper\Data\NumberHelper;
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebSection, GaebSubDescription};
use ERechnungToolkit\Enums\GaebItemType;
use ERechnungToolkit\Helper\Gaeb\GaebOrdinalMask;
use InvalidArgumentException;

/**
 * Reader for the GAEB 90 family (`.d81` … `.d86`).
 *
 * A GAEB 90 file is a grid, not a markup language: every record is exactly 80
 * characters, the first two hold the record type and the last six a gapless
 * running number. Fields sit at fixed columns, and the opening record carries
 * the mask that says how the nine digit ordinal number is split into levels.
 *
 * Column layout, verified against the public GAEB test files (33 of 34 priced
 * items reproduce quantity x unit price = total exactly):
 *
 * | Record | Columns | Field |
 * | --- | --- | --- |
 * | `00` | 11-12 / 63-71 / 72-73 | phase, ordinal number mask, edition year |
 * | `11` | 3-11 | ordinal number of a group |
 * | `12` | 3-74 | label of the group |
 * | `21` | 3-11 / 12-14 / 15-18 / 24-34 / 35-38 | ordinal number, item kinds, group and number of alternatives, quantity (8,3), unit |
 * | `23` | 3-11 / 13-22 / 23 / 25-36 | ordinal number, unit price (8,2), tenth of a cent, total (10,2) |
 * | `25` | 3-72 / 73-74 | short text (one item may have several records), number of its text complement |
 * | `26` | 3-74 | long text, columns 3 to 5 naming its text complement |
 * | `T0` / `T1` / `T9` | 3-74 | start, text and end of the contractual terms ahead of `00` |
 * | `20` | - | start of a note; its `25`/`26` records belong to the note, not to the item above |
 * | `31` | 3-11 | end of the group with this ordinal number |
 * | `99` | last columns | number of items - the reader checks itself against it |
 *
 * A minus sits in the column ahead of its number, as the group totals (`32`)
 * show it. What is no number at all is reported by {@see GaebBoq::getWarnings()}
 * and missing in the result; an ordinal number that names two items refuses the
 * file, because their prices could not be told apart.
 *
 * The result is the same {@see GaebBoq} the DA XML reader produces, so
 * everything downstream stays untouched.
 */
final class Gaeb90Parser {
    private const RECORD_LENGTH = 80;

    /**
     * Satzarten, die dieser Leser deutet. Alles andere ist entweder
     * herstellerfrei (70–89) oder gehört zu einem Bereich, den wir nicht
     * auswerten — {@see unknownRecordTypes()} macht es sichtbar, statt es
     * still zu verschlucken.
     *
     * @var list<string>
     */
    private const KNOWN_TYPES = ['T0', 'T1', 'T9', '00', '11', '12', '20', '21', '23', '24', '25', '26', '31', '99'];

    /** Quantities carry three decimals, prices two plus a tenth of a cent. */
    private const QUANTITY_SCALE = 3;

    private const PRICE_SCALE = 2;

    /** Prices keep the tenth of a cent, so money is held with four decimals. */
    private const MONEY_SCALE = 4;

    private const NORMAL_ITEM = ['type' => GaebItemType::Standard, 'provisionKind' => null, 'alternativeGroup' => null, 'alternativeNo' => null, 'hourlyItem' => false];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @throws InvalidArgumentException If the content is no GAEB 90 document or names an ordinal number twice
     */
    public function parse(string $content, CurrencyCode $currency = CurrencyCode::Euro): GaebBoq {
        $records = $this->records($content);
        if ($records === []) {
            throw new InvalidArgumentException('File is not a valid GAEB 90 document.');
        }

        $opening = $this->firstOfType($records, '00');
        $maskText = $opening !== null ? trim(mb_substr($opening, 62, 9)) : '';
        $mask = GaebOrdinalMask::fromString($maskText);
        $phaseCode = $opening !== null ? trim(mb_substr($opening, 10, 2)) : null;

        $this->warnings = [];
        $sections = [];
        $items = [];
        $prices = $this->prices($records, $currency, $mask);
        $labels = [];
        $lastGroup = null;
        $lastItem = null;
        $counters = ['section' => 0, 'item' => 0];
        /** @var array<string, string> $shortTexts */
        $shortTexts = [];
        /** @var array<string, list<string>> $longTexts */
        $longTexts = [];
        /** @var array<string, list<array{no: ?string, quantity: ?string, unit: ?string}>> $subs */
        $subs = [];
        /** @var array<string, array{reference: string, group: ?string, position: int}> $notes */
        $notes = [];
        /** @var array<string, int> $noteNumbers */
        $noteNumbers = [];
        /** @var list<list<string>> $preamble */
        $preamble = [];
        // Wem Kurz- und Langtext gehören: der Position, ihrer Unterbeschreibung,
        // einem Hinweistext - oder niemandem. Früher hing jeder 25/26-Satz an der
        // letzten Position, auch der Text eines Hinweises nach dem Gruppenende.
        $owner = 'none';
        $lastNote = null;
        $openGroup = null;

        foreach ($records as $record) {
            $type = mb_substr($record, 0, 2);
            $body = rtrim(mb_substr($record, 2, 72));

            if ($type === 'T0') {
                $preamble[] = [];

                continue;
            }

            if ($type === 'T1') {
                if ($preamble === []) {
                    $preamble[] = [];
                }
                $preamble[count($preamble) - 1][] = $body;

                continue;
            }

            if ($type === '11') {
                $lastGroup = $this->reference(mb_substr($record, 2, 9), $mask)['reference'];
                $labels[$lastGroup] = null;
                $openGroup = $lastGroup;
                $owner = 'none';

                continue;
            }

            if ($type === '31') {
                $openGroup = $this->parentOf($this->reference(mb_substr($record, 2, 9), $mask)['reference']);
                $owner = 'none';

                continue;
            }

            // Hinweistext: eigene Einheit wie `Remark` in DA XML, mit einer
            // H-Stufe unter der offenen Gruppe statt einer Ordnungszahl. Ältere
            // Dateien schreiben ihn als Satz 21 der Art H ohne Ordnungszahl.
            if ($type === '20' || ($type === '21' && mb_substr($record, 13, 1) === 'H' && trim(mb_substr($record, 2, 9)) === '')) {
                $key = $openGroup ?? '';
                $noteNumbers[$key] = ($noteNumbers[$key] ?? 0) + 1;
                $lastNote = ($openGroup !== null ? $openGroup . '.' : '') . sprintf('H%02d', $noteNumbers[$key]);
                $notes[$lastNote] = ['reference' => $lastNote, 'group' => $openGroup, 'position' => $counters['item']++];
                $longTexts[$lastNote] = [];
                $owner = 'note';

                continue;
            }

            // Ein Block, den dieser Leser nicht deutet (41/42): seine Texte gehören
            // nicht der Position davor.
            if ($type === '41') {
                $owner = 'none';

                continue;
            }

            if ($type === '12' && $lastGroup !== null && ($labels[$lastGroup] ?? null) === null) {
                $labels[$lastGroup] = trim($body);

                continue;
            }

            if ($type === '21') {
                ['reference' => $reference, 'section' => $section] = $this->reference(mb_substr($record, 2, 9), $mask);
                if (isset($items[$reference])) {
                    throw $this->duplicate($record, 'Position');
                }
                $lastItem = $reference;
                $owner = 'item';
                $longTexts[$reference] = [];
                $items[$reference] = [
                    'reference' => $reference,
                    'section' => $section,
                    'quantity' => $this->number($record, 23, 11, self::QUANTITY_SCALE, 'Menge'),
                    'unit' => trim(mb_substr($record, 34, 4)) ?: null,
                    'position' => $counters['item']++,
                    ...$this->kinds($record),
                ];

                continue;
            }

            // Zeilenart 24 eröffnet eine Unterbeschreibung: laufende Nummer,
            // eigene Menge und Einheit (Preis hat sie keinen) und - wo die
            // Leistung dem Standardleistungsbuch entnommen ist - dessen Nummer.
            if ($type === '24' && $lastItem !== null) {
                $subs[$lastItem][] = [
                    'no' => trim(mb_substr($record, 2, 2)) ?: null,
                    'quantity' => $this->number($record, 5, 11, self::QUANTITY_SCALE, 'Menge der Unterbeschreibung'),
                    'unit' => trim(mb_substr($record, 16, 4)) ?: null,
                ];
                $owner = 'sub';

                continue;
            }

            // Der Kurztext nach einer Unterbeschreibung gehört ihr; früher
            // überschrieb er den der Position.
            $textOwner = match ($owner) {
                'item' => $lastItem,
                'note' => $lastNote,
                default => null,
            };
            if ($type === '25' && $textOwner !== null) {
                // Die letzten zwei Stellen nennen die Textergänzung im Kurztext.
                $body = preg_replace('/^(.{69} )\d\d$/u', '$1', $body) ?? $body;
                $shortTexts[$textOwner] = trim(($shortTexts[$textOwner] ?? '') . ' ' . trim($body));

                continue;
            }

            if ($type === '26' && $textOwner !== null) {
                $longTexts[$textOwner][] = rtrim($body);
            }
        }

        foreach (array_keys($labels) as $reference) {
            $sections[] = new GaebSection(
                reference: (string) $reference,
                parentReference: $this->parentOf((string) $reference),
                label: $labels[$reference],
                position: $counters['section']++,
            );
        }

        // Die Angebotsabgabe trägt keine Positionssätze: dort stehen nur
        // Ordnungszahl und Preis, genau wie in der X84.
        if ($items === []) {
            foreach ($prices as $reference => $price) {
                $items[$reference] = [
                    'reference' => (string) $reference,
                    'section' => $price['section'],
                    'quantity' => null,
                    'unit' => null,
                    'position' => $counters['item']++,
                    ...self::NORMAL_ITEM,
                ];
            }
        }
        $orphans = count(array_diff_key($prices, $items));
        if ($orphans > 0) {
            $this->warnings[] = "{$orphans} Preissätze nennen eine Ordnungszahl, zu der die Datei keine Position führt.";
        }

        $entities = [];
        foreach ($items as $reference => $item) {
            $long = implode("\n", $longTexts[$reference] ?? []);
            $entities[] = new GaebItem(
                reference: $item['reference'],
                sectionReference: $item['section'],
                type: $item['type'],
                shortText: $shortTexts[$reference] ?? null,
                longText: trim($long) === '' ? null : $long,
                quantity: $item['quantity'],
                unit: $item['unit'],
                unitPrice: $prices[$reference]['unit'] ?? null,
                totalPrice: $prices[$reference]['total'] ?? null,
                provisionKind: $item['provisionKind'],
                alternativeGroup: $item['alternativeGroup'],
                alternativeNo: $item['alternativeNo'],
                hourlyItem: $item['hourlyItem'],
                position: $item['position'],
                subDescriptions: array_map(
                    static fn (array $sub): GaebSubDescription => new GaebSubDescription($sub['no'], $sub['quantity'], $sub['unit']),
                    $subs[$reference] ?? []
                ),
            );
        }

        foreach ($notes as $reference => $note) {
            $long = implode("\n", $longTexts[$reference] ?? []);
            $entities[] = new GaebItem(
                reference: $note['reference'],
                sectionReference: $note['group'],
                type: GaebItemType::Note,
                shortText: $shortTexts[$reference] ?? null,
                longText: trim($long) === '' ? null : $long,
                position: $note['position'],
            );
        }
        usort($entities, static fn (GaebItem $a, GaebItem $b): int => $a->getPosition() <=> $b->getPosition());

        return new GaebBoq(
            phaseCode: $phaseCode,
            sections: $sections,
            items: $entities,
            currency: $currency,
            preamble: array_values(array_filter(
                array_map(static fn (array $lines): string => trim(implode("\n", $lines), "\n"), $preamble),
                static fn (string $text): bool => trim($text) !== ''
            )),
            ordinalMask: $maskText !== '' ? $maskText : null,
            warnings: $this->warnings,
        );
    }

    /**
     * Columns 12 to 20 of an item record: normal, base or alternative item or
     * hourly work, then the provisional kind, then the group of alternatives
     * and the number within it. In column 20 a `Z` marks a markup item.
     *
     * @return array{type: GaebItemType, provisionKind: ?string, alternativeGroup: ?string, alternativeNo: ?int, hourlyItem: bool}
     */
    private function kinds(string $record): array {
        $kind = mb_substr($record, 11, 1);
        $provision = match (mb_substr($record, 12, 1)) {
            'E' => 'WithoutTotal',
            'M' => 'WithTotal',
            default => null,
        };

        $isAlternative = $kind === 'G' || $kind === 'A';
        $group = $isAlternative ? trim(mb_substr($record, 14, 3)) : '';
        $number = trim(mb_substr($record, 17, 1));

        // Ein Zuschlag trägt nur einen Gesamtbetrag. Als Zuschlagsposition
        // fiele er aus jeder Summe (siehe GaebCalculator), deshalb bleibt er
        // hier eine Position mit Betrag - und wird genannt.
        if (mb_substr($record, 19, 1) === 'Z') {
            $this->warnings[] = "Satz {$this->recordNumber($record)}: Die Zuschlagsposition wird als Position mit festem Betrag gelesen.";
        }

        return [
            'type' => match (true) {
                $provision !== null => GaebItemType::Optional,
                $kind === 'G' => GaebItemType::Base,
                $kind === 'A' => GaebItemType::Alternative,
                default => GaebItemType::Standard,
            },
            'provisionKind' => $provision,
            'alternativeGroup' => $group === '' ? null : (ltrim($group, '0') ?: '0'),
            'alternativeNo' => match (true) {
                $kind === 'G' => 0,
                $kind === 'A' && ctype_digit($number) => (int) $number,
                default => null,
            },
            'hourlyItem' => $kind === 'S',
        ];
    }

    private function duplicate(string $record, string $what): InvalidArgumentException {
        return new InvalidArgumentException(
            "GAEB-90-Datei nicht eindeutig: Satz {$this->recordNumber($record)} führt eine zweite {$what} unter derselben Ordnungszahl."
        );
    }

    /** Running number of a record - names the place without quoting the content. */
    private function recordNumber(string $record): string {
        return ltrim(trim(mb_substr($record, 74, 6)), '0') ?: '?';
    }

    /**
     * Number of items the closing record states. It is what a reader checks
     * itself against - a mismatch means records were lost, not merely skipped.
     */
    public function statedItemCount(string $content): ?int {
        $closing = $this->firstOfType($this->records($content), '99');
        if ($closing === null) {
            return null;
        }

        $digits = trim(mb_substr($closing, 68, 6));

        return $digits !== '' && ctype_digit($digits) ? (int) $digits : null;
    }

    /**
     * Records of exactly 80 characters. Shorter lines are padded: writers pad
     * with spaces, and some drop the trailing ones.
     *
     * @return list<string>
     */
    /**
     * Satzarten der Datei, die dieser Leser **nicht** deutet — je Art die Zahl
     * der Sätze.
     *
     * Der Grund ist der Bereich **70–89**: GAEB 90 lässt ihn herstellerfrei,
     * und manche Systeme legen dort Kostengruppen ab. Eine feste Bedeutung hat
     * keine dieser Zeilenarten (in keiner der amtlichen Referenzdateien kommt
     * eine davon vor), also wird nichts geraten — aber wer eine Datei
     * einliest, soll erfahren, dass sie etwas trägt, das hier niemand deutet.
     *
     * @return array<string, int>
     */
    public function unknownRecordTypes(string $content): array {
        $unknown = [];
        foreach ($this->records($content) as $record) {
            $type = mb_substr($record, 0, 2);
            if (in_array($type, self::KNOWN_TYPES, true)) {
                continue;
            }
            $unknown[$type] = ($unknown[$type] ?? 0) + 1;
        }
        ksort($unknown);

        return $unknown;
    }

    /**
     * Davon die herstellerfreien (70–89) — dort liegen die Kostengruppen, wenn
     * ein System sie überhaupt ablegt.
     *
     * @return array<string, int>
     */
    public function vendorRecordTypes(string $content): array {
        return array_filter(
            $this->unknownRecordTypes($content),
            static fn (int $count, string $type): bool => ctype_digit($type) && (int) $type >= 70 && (int) $type <= 89,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Die Sätze der Datei — 80 Zeichen je Zeile, Leerzeilen übergangen.
     *
     * @return list<string>
     */
    private function records(string $content): array {
        $records = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            // Zeichen zählen, nicht Bytes: ein Umlaut im Text verschiebt sonst
            // jede Spalte dahinter, sobald die Datei als UTF-8 vorliegt.
            $line = mb_substr($line, 0, self::RECORD_LENGTH);
            $records[] = $line . str_repeat(' ', max(0, self::RECORD_LENGTH - mb_strlen($line)));
        }

        return $records;
    }

    /**
     * Prices of the bid records (`23`).
     *
     * @param  list<string>  $records
     * @return array<string, array{section: ?string, unit: ?Money, total: ?Money}>
     */
    private function prices(array $records, CurrencyCode $currency, ?GaebOrdinalMask $mask): array {
        $prices = [];
        foreach ($records as $record) {
            if (mb_substr($record, 0, 2) !== '23') {
                continue;
            }

            ['reference' => $reference, 'section' => $section] = $this->reference(mb_substr($record, 2, 9), $mask);
            if (isset($prices[$reference])) {
                throw $this->duplicate($record, 'Preiszeile');
            }

            $unit = $this->number($record, 12, 10, self::PRICE_SCALE, 'Einheitspreis');
            $tenth = trim(mb_substr($record, 22, 1));
            if ($unit !== null && is_numeric($unit) && ctype_digit($tenth)) {
                // The eleventh column holds a tenth of a cent - dropping it
                // changes the price of every item that uses it.
                $part = NumberHelper::dividePrecise($tenth, '1000', self::MONEY_SCALE);
                $unit = str_starts_with($unit, '-')
                    ? NumberHelper::subtractPrecise($unit, $part, self::MONEY_SCALE)
                    : NumberHelper::addPrecise($unit, $part, self::MONEY_SCALE);
            }

            $total = $this->number($record, 24, 12, self::PRICE_SCALE, 'Gesamtbetrag');
            $prices[$reference] = [
                'section' => $section,
                'unit' => $unit !== null ? Money::of($unit, $currency, self::MONEY_SCALE) : null,
                'total' => $total !== null ? Money::of($total, $currency, self::MONEY_SCALE) : null,
            ];
        }

        return $prices;
    }

    /** @param list<string> $records */
    private function firstOfType(array $records, string $type): ?string {
        foreach ($records as $record) {
            if (mb_substr($record, 0, 2) === $type) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Ordinal number as the XML side writes it, and the group it belongs to.
     * The mask of the opening record says which columns form which level
     * (`1122PPPPI`: two levels of two digits, four for the item counter, one
     * for the index); without a mask the raw digits are kept so that price
     * records still match their items.
     *
     * @return array{reference: string, section: ?string}
     */
    private function reference(string $raw, ?GaebOrdinalMask $mask): array {
        $parts = $mask?->split($raw);
        if ($parts === null) {
            return ['reference' => trim($raw), 'section' => null];
        }

        $filled = static fn (string $part): bool => $part !== '';
        $groups = array_filter($parts['groups'], $filled);

        return [
            'reference' => implode('.', array_filter([...$groups, $parts['item'], $parts['index']], $filled)),
            'section' => $groups === [] ? null : implode('.', $groups),
        ];
    }

    /** Parent of an ordinal number: everything but its last level. */
    private function parentOf(string $reference): ?string {
        $position = strrpos($reference, '.');

        return $position === false ? null : substr($reference, 0, $position);
    }

    /**
     * Fixed point field: digits only, the last places are decimals, a minus in
     * the column ahead of it. Blank means "not given"; anything else that is no
     * number is reported.
     *
     * @param int $offset first column of the field, counted from zero
     */
    private function number(string $record, int $offset, int $length, int $scale, string $what): ?string {
        $raw = trim(mb_substr($record, $offset, $length));
        if ($raw === '') {
            return null;
        }

        // Bis 0.25 schrieb dieses Toolkit das Minus in die Ziffern: 00000-1235.
        $negative = mb_substr($record, $offset - 1, 1) === '-';
        if (preg_match('/^0*-(\d+)$/', $raw, $matches) === 1) {
            $negative = true;
            $raw = $matches[1];
        }
        if (!ctype_digit($raw)) {
            $this->warnings[] = "Satz {$this->recordNumber($record)}: Das Feld {$what} ist keine Zahl und bleibt leer.";

            return null;
        }

        $raw = str_pad(ltrim($raw, '0'), $scale + 1, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '') . substr($raw, 0, -$scale) . '.' . substr($raw, -$scale);
    }
}
