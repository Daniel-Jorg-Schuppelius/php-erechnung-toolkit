<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebTakeoffSheet.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebTakeoffLine};
use ERechnungToolkit\Exceptions\TakeoffRecordException;

/**
 * Writes the takeoff of a document as records of REB-VB 23.003, for the X31 as well
 * as for the DA11.
 *
 * {@see GaebTakeoffRecord} knows the columns of one line. Which addresses are free,
 * where a calculation ends and what a refused line is called follows from the
 * document around it.
 */
final class GaebTakeoffSheet {
    /** Zeilen je Blatt: Buchstabe A bis Z und eine Ziffer (REB-VB 23.003, 2.2.5). */
    private const ROWS_PER_SHEET = 260;

    /** Fundstellen, die eine Meldung einzeln nennt. */
    private const NAMED = 3;

    /** @var array<int, string> Ordnungszahl zu jeder vergebenen Adresse */
    private array $used = [];

    /** @var list<string> Zeilen mit gekürzter Erläuterung */
    private array $shortened = [];

    public function __construct(GaebBoq $boq, private readonly GaebTakeoffRecord $record = new GaebTakeoffRecord) {
        foreach ($boq->getItems() as $item) {
            foreach ($item->getTakeoffLines() as $line) {
                $position = self::position($line->getAddress());
                if ($position !== null) {
                    $this->used[$position] = $item->getReference();
                }
            }
        }
    }

    /**
     * Records of an item, 80 characters each.
     *
     * @return list<string>
     *
     * @throws TakeoffRecordException If a line cannot be written unaltered
     */
    public function rows(GaebItem $item): array {
        $lines = $item->getTakeoffLines();
        $rows = [];
        foreach ($lines as $index => $line) {
            $name = $line->getAddress() ?? (string) ($index + 1);
            try {
                $alone = !$this->continues($line, $lines[$index + 1] ?? null) && !$this->continues($lines[$index - 1] ?? null, $line);
                foreach ($this->addressed($this->record->split($line, $alone), $item->getReference()) as $part) {
                    $rows[] = $this->record->render($part);
                }
            } catch (TakeoffRecordException $e) {
                throw $e->at($item->getReference(), $name);
            }
            if ($this->record->shortens($line)) {
                $this->shortened[] = "{$item->getReference()}, Zeile {$name}";
            }
        }

        return $rows;
    }

    /**
     * What had to be shortened so far.
     *
     * @return list<string>
     */
    public function getLosses(): array {
        return $this->shortened === [] ? [] : [sprintf(
            '%d Erläuterung(en) des Aufmaßes sind länger als ihr Feld und wurden gekürzt (%s%s).',
            count($this->shortened),
            implode('; ', array_slice($this->shortened, 0, self::NAMED)),
            count($this->shortened) > self::NAMED ? '; …' : ''
        )];
    }

    /** Führt die Zeile dahinter dieselbe, noch offene Rechnung fort? */
    private function continues(?GaebTakeoffLine $line, ?GaebTakeoffLine $next): bool {
        return $line !== null && $next !== null
            && !$line->isComment() && !$next->isComment() && !$line->closesResult()
            && $line->getFormula() === $next->getFormula();
    }

    /**
     * Gives the records in front of the last one an address each, if that one has any.
     *
     * The addresses define the order in which the lines of an item are processed
     * (REB-VB 23.003, 2.2.5): records without one could end up behind the `=`. They get
     * the free addresses right below, without passing another line of the same item. In
     * a takeoff without addresses the order of the file counts, and it stays so.
     *
     * @param  non-empty-list<GaebTakeoffLine> $lines
     * @return non-empty-list<GaebTakeoffLine>
     */
    private function addressed(array $lines, string $reference): array {
        $last = count($lines) - 1;
        $address = $lines[$last]->getAddress();
        $position = self::position($address);
        if ($position === null) {
            return $lines;
        }

        $free = [];
        while (count($free) < $last) {
            do {
                $position--;
            } while (isset($this->used[$position]) && $this->used[$position] !== $reference);
            if ($position < 0 || isset($this->used[$position])) {
                throw new TakeoffRecordException('Adresse', "„{$address}“ lässt davor nur " . count($free) . " von {$last} nötigen Adressen frei");
            }
            $free[] = $position;
        }
        $this->used += array_fill_keys($free, $reference);

        return array_map($this->withAddress(...), $lines, array_reverse($free));
    }

    /** @param int|null $position null for the last record, which keeps its own */
    private function withAddress(GaebTakeoffLine $line, ?int $position): GaebTakeoffLine {
        if ($position === null) {
            return $line;
        }
        $row = $position % self::ROWS_PER_SHEET;

        return new GaebTakeoffLine(
            kind: $line->getKind(),
            explanation: $line->getExplanation(),
            factor: $line->getFactor(),
            formula: $line->getFormula(),
            values: $line->getValues(),
            address: sprintf('%04d%s%d', intdiv($position, self::ROWS_PER_SHEET), chr(ord('A') + intdiv($row, 10)), $row % 10),
            closesResult: $line->closesResult(),
            subtotalIndex: $line->getSubtotalIndex(),
        );
    }

    /** Place of an address in the order of the takeoff; null when it is none. */
    private static function position(?string $address): ?int {
        return preg_match('/^(\d{1,4})([A-Z])(\d)$/', strtoupper(trim((string) $address)), $match) === 1
            ? (int) $match[1] * self::ROWS_PER_SHEET + (ord($match[2]) - ord('A')) * 10 + (int) $match[3]
            : null;
    }
}
