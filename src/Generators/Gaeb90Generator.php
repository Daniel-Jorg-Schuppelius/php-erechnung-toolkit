<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb90Generator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Generators;

use CommonToolkit\Enums\RoundingMode;
use CommonToolkit\Helper\Data\{NumberHelper, StringHelper};
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem};
use ERechnungToolkit\Enums\{GaebFormat, GaebItemType, GaebPhase};
use ERechnungToolkit\Helper\Gaeb\{GaebCalculator, GaebCharset, GaebOrdinalLayout, GaebOrdinalMask};
use InvalidArgumentException;

/**
 * Writer for the GAEB 90 family, counterpart of {@see \ERechnungToolkit\Parsers\Gaeb90Parser}.
 *
 * Everything about this format is positional: each record is exactly 80
 * characters, columns 75 to 80 hold a running number that must not have gaps,
 * and every field sits where the layout says. Two consequences shape the code -
 * a value that does not fit must not shift its neighbours, and the ordinal
 * number is folded back into the mask of the opening record.
 *
 * The mask is the one of the source file where the document still knows it, or
 * follows from the ordinal numbers (see {@see GaebOrdinalLayout}).
 *
 * The bid (`.d84`) carries no item records at all: only ordinal number and
 * price travel back, exactly as in the X84.
 *
 * The result is UTF-8 with one character per column; {@see GaebWriter} puts it
 * into the DOS code page the family travels in. The texts are already reduced
 * to what that code page holds, {@see getLosses()} says at what price.
 */
final class Gaeb90Generator {
    private const RECORD_LENGTH = 80;

    private const BODY_LENGTH = 74;

    /** Default mask: two levels of two digits, four for the item, one index. */
    public const DEFAULT_MASK = '1122PPPPI';

    /** The ordinal number takes at most nine places and four hierarchy levels. */
    private const MASK_LENGTH = 9;

    private const MASK_LEVELS = 4;

    private const QUANTITY_SCALE = 3;

    private const AMOUNT_SCALE = 2;

    /** Two decimals in the price field and the tenth of a cent in its own column. */
    private const UNIT_PRICE_SCALE = 3;

    private const UNIT_LENGTH = 4;

    private const LABEL_LENGTH = 72;

    private const PROJECT_LENGTH = 49;

    private const SHORT_TEXT_LENGTH = 70;

    /** Long text starts in column 6; 3 to 5 belong to the text complements. */
    private const LONG_TEXT_LENGTH = 55;

    private const LONG_TEXT_INDENT = '   ';

    private readonly GaebCalculator $calculator;

    private int $replaced = 0;

    private int $rounded = 0;

    private int $missing = 0;

    private int $negative = 0;

    private int $shortUnits = 0;

    private int $shortLabels = 0;

    private int $lostAlternativeNumbers = 0;

    public function __construct(?GaebCalculator $calculator = null) {
        $this->calculator = $calculator ?? new GaebCalculator;
    }

    /**
     * How a document is laid out in GAEB 90: its mask and its ordinal numbers.
     *
     * @throws InvalidArgumentException If the ordinal numbers do not fit nine places
     */
    public static function layout(GaebBoq $boq, ?string $mask = null): GaebOrdinalLayout {
        return GaebOrdinalLayout::for(
            $boq,
            'GAEB 90',
            self::MASK_LENGTH,
            self::MASK_LEVELS,
            new GaebOrdinalMask([2, 2], 4, 1),
            fixed: GaebOrdinalMask::fromString($mask)
        );
    }

    /**
     * @param string|null $mask ordinal number mask to use instead of the one that follows from the document
     *
     * @throws InvalidArgumentException If the ordinal numbers do not fit the mask
     */
    public function generate(GaebBoq $boq, GaebPhase $phase, ?string $mask = null): string {
        $this->replaced = $this->rounded = $this->missing = $this->negative = 0;
        $this->shortUnits = $this->shortLabels = $this->lostAlternativeNumbers = 0;

        $layout = self::layout($boq, $mask);
        $bodies = [$this->opening($phase, $layout->getMask()->toString(), $boq->getProjectName() ?? '')];

        if ($phase->carriesTexts()) {
            $bodies = array_merge($bodies, $this->documentBodies($boq, $layout));
        }

        // Preise reisen in jeder preisführenden Phase mit - im Auftrag neben den
        // Texten, in der Angebotsabgabe als einziger Inhalt.
        if ($phase->carriesPrices()) {
            foreach ($boq->getItems() as $item) {
                if ($item->getType() !== GaebItemType::Note) {
                    $bodies[] = $this->priceRecord($boq, $item, $layout);
                }
            }
        }

        $bodies[] = $this->closing($this->countBillableItems($boq));

        return $this->assemble($bodies);
    }

    /**
     * What the last {@see generate()} had to change to make it fit the columns
     * and the code page.
     *
     * @return list<string>
     */
    public function getLosses(): array {
        $losses = [];
        if ($this->negative > 0) {
            $losses[] = "{$this->negative} negative Werte tragen ihr Vorzeichen in der Stelle davor; GAEB 90 beschreibt das nur für Summen, nicht jeder Empfänger liest es.";
        }
        if ($this->missing > 0) {
            $losses[] = "{$this->missing} Werte sind keine Zahl oder zu groß für ihre Spalte und fehlen in der Datei.";
        }
        if ($this->rounded > 0) {
            $losses[] = "{$this->rounded} Werte haben mehr Nachkommastellen als GAEB 90 und wurden gerundet.";
        }
        if ($this->lostAlternativeNumbers > 0) {
            $losses[] = "{$this->lostAlternativeNumbers} Wahlpositionen verlieren ihre laufende Nummer; GAEB 90 hat dafür eine Stelle.";
        }
        if ($this->shortUnits > 0) {
            $losses[] = "{$this->shortUnits} Einheiten sind länger als vier Zeichen und wurden gekürzt.";
        }
        if ($this->shortLabels > 0) {
            $losses[] = "{$this->shortLabels} Bezeichnungen sind länger als ihre Spalte und wurden gekürzt.";
        }
        if ($this->replaced > 0) {
            $losses[] = "{$this->replaced} Zeichen kennt die Codepage 850 nicht; dort steht ein Fragezeichen.";
        }

        return $losses;
    }

    /**
     * Groups, items and their texts.
     *
     * @return list<string>
     */
    private function documentBodies(GaebBoq $boq, GaebOrdinalLayout $layout): array {
        $bodies = [];
        $groupNumbers = $this->alternativeGroups($boq);

        foreach ($boq->getSections() as $section) {
            $bodies[] = '11' . $this->ordinal($layout->section($section->getReference())) . 'N';
            if ($section->getLabel() !== null) {
                $bodies[] = '12' . $this->cut($this->text($section->getLabel()), self::LABEL_LENGTH, $this->shortLabels);
            }
        }

        foreach ($boq->getItems() as $item) {
            if ($item->getType() === GaebItemType::Note) {
                continue;
            }

            [$sign, $quantity] = $this->number($item->getQuantity(), 11, self::QUANTITY_SCALE);

            // Die Positionsarten folgen unmittelbar auf die Ordnungszahl; ein
            // Zeichen zu viel verschiebt Menge und Einheit aus ihren Spalten.
            $bodies[] = '21' . $this->ordinal($layout->item($item))
                . $this->kinds($item, $groupNumbers)
                . ' '
                . ($item->getType() === GaebItemType::Markup ? 'Z' : ' ')
                . '  '
                . $sign . $quantity
                . $this->cell($this->cut($this->text((string) $item->getUnit()), self::UNIT_LENGTH, $this->shortUnits), self::UNIT_LENGTH);

            if ($item->getShortText() !== null) {
                foreach ($this->wrap($this->text($item->getShortText()), self::SHORT_TEXT_LENGTH) as $line) {
                    $bodies[] = '25' . $line;
                }
            }
            foreach ($this->longTextLines($item) as $line) {
                $bodies[] = '26' . $line;
            }
        }

        return $bodies;
    }

    /**
     * Columns 12 to 18: kind of the item (N normal, G base execution, A
     * alternative, S hourly work), provisional kind (N none, E without, M with
     * total), description type, group and serial number of the alternatives.
     *
     * @param array<string, string> $groupNumbers
     */
    private function kinds(GaebItem $item, array $groupNumbers): string {
        $isBase = self::isBase($item);
        $isAlternative = !$isBase && ($item->getType() === GaebItemType::Alternative || ($item->getAlternativeNo() ?? 0) > 0);

        $kind = match (true) {
            $isBase => 'G',
            $isAlternative => 'A',
            $item->isHourlyItem() => 'S',
            default => 'N',
        };
        $provision = match (true) {
            $item->getProvisionKind() === 'WithTotal' => 'M',
            $item->getProvisionKind() !== null, $item->getType() === GaebItemType::Optional => 'E',
            default => 'N',
        };

        $number = ' ';
        if ($isAlternative && $item->getAlternativeNo() !== null) {
            $number = $item->getAlternativeNo() <= 9 ? (string) $item->getAlternativeNo() : ' ';
            $this->lostAlternativeNumbers += $number === ' ' ? 1 : 0;
        }
        $group = $isBase || $isAlternative ? ($groupNumbers[(string) $item->getAlternativeGroup()] ?? '') : '';

        return $kind . $provision . 'N' . $this->cell($group, 3) . $number;
    }

    private static function isBase(GaebItem $item): bool {
        return $item->getType() === GaebItemType::Base
            || ($item->getAlternativeGroup() !== null && $item->getAlternativeNo() === 0);
    }

    /**
     * Three digit numbers of the alternative groups. A document that names its
     * groups otherwise gets them numbered - the number only ties them together.
     *
     * @return array<string, string>
     */
    private function alternativeGroups(GaebBoq $boq): array {
        $names = [];
        foreach ($boq->getItems() as $item) {
            $name = (string) $item->getAlternativeGroup();
            if ($name !== '') {
                $names[$name] = strval($name);
            }
        }

        $numbers = [];
        foreach ($names as $name) {
            if (preg_match('/^\d{1,3}$/', $name) !== 1) {
                $position = 0;

                return array_map(static function () use (&$position): string {
                    return str_pad((string) ++$position, 3, '0', STR_PAD_LEFT);
                }, $names);
            }
            $numbers[$name] = str_pad($name, 3, '0', STR_PAD_LEFT);
        }

        return $numbers;
    }

    /**
     * Price record: ordinal number, unit price with its tenth of a cent, total.
     * A position without a price keeps its record - in GAEB 90 that is how "not
     * offered" travels, and dropping it loses the position for the recipient.
     *
     * A markup item has no unit price: its percentage and the base it applies
     * to follow behind the total.
     */
    private function priceRecord(GaebBoq $boq, GaebItem $item, GaebOrdinalLayout $layout): string {
        $isMarkup = $item->getType() === GaebItemType::Markup;
        $total = $item->getTotalPrice();
        if ($isMarkup && $total === null && $item->getUnitPrice() !== null) {
            $total = $this->calculator->markupAmount($boq, $item);
        }

        [$priceSign, $price] = $isMarkup ? [' ', str_repeat(' ', 11)] : $this->price($item->getUnitPrice());
        [$totalSign, $amount] = $this->number($total?->getAmount(), 12, self::AMOUNT_SCALE);
        $record = '23' . $this->ordinal($layout->item($item)) . $priceSign . $price . $totalSign . $amount;

        if ($isMarkup && $item->getUnitPrice() !== null) {
            [$rateSign, $rate] = $this->number($item->getUnitPrice()->getAmount(), 5, self::AMOUNT_SCALE);
            [$baseSign, $base] = $this->number($this->calculator->markupBase($boq, $item)->getAmount(), 12, self::AMOUNT_SCALE);
            $record .= str_repeat(' ', 19) . $rateSign . $rate . $baseSign . $base;
        }

        return $record;
    }

    /**
     * Unit price across eleven columns: ten for the price itself, one for the
     * tenth of a cent that GAEB 90 keeps separate.
     *
     * @return array{string, string} sign and field
     */
    private function price(?Money $price): array {
        [$sign, $digits] = $this->number($price?->getAmount(), 11, self::UNIT_PRICE_SCALE);

        return [$sign, str_ends_with($digits, '0') ? substr($digits, 0, -1) . ' ' : $digits];
    }

    private function opening(GaebPhase $phase, string $mask, string $project): string {
        $body = $this->cell('00', 10) . $this->cell(substr($phase->value, 0, 2), 2) . 'L'
            . $this->cut($this->text($project), self::PROJECT_LENGTH, $this->shortLabels);

        // Nicht belegte Stellen der OZ-Maske stehen auf „0".
        return $this->cell($body, 62) . str_pad($mask, self::MASK_LENGTH, '0') . '90';
    }

    /** Closing record; its last columns state how many items the file holds. */
    private function closing(int $items): string {
        return str_pad('99', 68) . str_pad((string) $items, 6, '0', STR_PAD_LEFT);
    }

    private function countBillableItems(GaebBoq $boq): int {
        $count = 0;
        foreach ($boq->getItems() as $item) {
            if ($item->getType() !== GaebItemType::Note) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Long text split into what fits a record. A text read from GAEB 90 keeps
     * its first three columns (blank, or number and part of a text complement);
     * any other text is set behind them, or a reader takes its first letters
     * for a text complement.
     *
     * @return list<string>
     */
    private function longTextLines(GaebItem $item): array {
        $source = StringHelper::lines($item->getLongText());
        $gridded = preg_match('/^(   |\d\d[AB]\S)/m', (string) $item->getLongText()) === 1;
        foreach ($source as $line) {
            $gridded = $gridded && (trim($line) === '' || preg_match('/^(   |\d\d[AB])/', $line) === 1);
        }

        $lines = [];
        foreach ($source as $line) {
            $line = $this->text($line);
            $prefix = self::LONG_TEXT_INDENT;
            if ($gridded) {
                $prefix = $this->cell(mb_substr($line, 0, 3), 3);
                $line = mb_substr($line, 3);
            }
            foreach ($this->wrap($line, self::LONG_TEXT_LENGTH) as $chunk) {
                $lines[] = $prefix . $chunk;
            }
        }

        return $lines;
    }

    /** @return non-empty-list<string> */
    private function wrap(string $text, int $width): array {
        return mb_strlen($text) <= $width ? [$text] : explode("\n", StringHelper::wrap($text, $width, "\n", true));
    }

    private function text(string $text): string {
        return GaebCharset::fit($text, GaebFormat::Gaeb90, $this->replaced);
    }

    private function cut(string $text, int $length, int &$counter): string {
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $counter++;

        return mb_substr($text, 0, $length);
    }

    private function cell(string $text, int $length): string {
        return StringHelper::pad($text, $length);
    }

    /** The mask may take fewer than nine places; the columns stay nine. */
    private function ordinal(string $ordinal): string {
        return $this->cell($ordinal, self::MASK_LENGTH);
    }

    /**
     * Fixed point field: digits only, right aligned, zero padded. The sign goes
     * into the column before it, as in the totals of a group (record 32) -
     * inside the digits it would make the field unreadable.
     *
     * @return array{string, string} sign and field
     */
    private function number(?string $value, int $length, int $scale): array {
        $blank = [' ', str_repeat(' ', $length)];
        if ($value === null || trim($value) === '') {
            return $blank;
        }

        $value = is_numeric($value) ? NumberHelper::normalizeDecimalStringOrNull($value) : null;
        $rounded = $value === null ? '' : NumberHelper::roundPrecise($value, $scale, RoundingMode::HalfUp);
        $digits = ltrim(str_replace(['-', '.'], '', $rounded), '0');
        if ($value === null || strlen($digits) > $length) {
            $this->missing++;

            return $blank;
        }
        if (NumberHelper::comparePrecise($rounded, $value, 12) !== 0) {
            $this->rounded++;
        }
        $isNegative = str_starts_with($rounded, '-');
        $this->negative += $isNegative ? 1 : 0;

        return [$isNegative ? '-' : ' ', str_pad($digits, $length, '0', STR_PAD_LEFT)];
    }

    /**
     * Records to file: body padded to 74 characters, then the running number in
     * columns 75 to 80. The number has no gaps - readers use it to notice loss.
     *
     * @param  list<string>  $bodies
     */
    private function assemble(array $bodies): string {
        $out = '';
        foreach ($bodies as $index => $body) {
            $record = $this->cell(mb_substr($body, 0, self::BODY_LENGTH), self::BODY_LENGTH)
                . str_pad((string) ($index + 1), 6, '0', STR_PAD_LEFT);
            $out .= mb_substr($record, 0, self::RECORD_LENGTH) . "\r\n";
        }

        return $out;
    }
}
