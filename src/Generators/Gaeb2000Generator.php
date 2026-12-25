<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb2000Generator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Generators;

use CommonToolkit\Helper\Data\{DateHelper, NumberHelper};
use CommonToolkit\ValueObjects\Money;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem};
use ERechnungToolkit\Enums\{GaebFormat, GaebItemType, GaebPhase};
use ERechnungToolkit\Helper\Gaeb\{GaebCalculator, GaebCharset, GaebOrdinalLayout, GaebOrdinalMask, GaebOrdinals, GaebRtf};
use InvalidArgumentException;

/**
 * Writer for the GAEB 2000 family, counterpart of {@see \ERechnungToolkit\Parsers\Gaeb2000Parser}.
 *
 * The format is a keyword syntax: objects are framed by `#begin[Name]` and
 * `#end[Name]`, fields written as `[Tag]value[end]`, and nesting carries the
 * structure. Three things have to be restored on the way out:
 *
 * - the ordinal number goes back **unsplit** (`01.01.0001` becomes `01010001`),
 *   while the level widths are declared once in the header as `LVGlied` (see
 *   {@see GaebOrdinalLayout});
 * - groups nest inside each other, so a group closes only after its children -
 *   and a bid, which names no groups, gets the ones its items stand in;
 * - long texts return as RTF, because that is what a reader of this family
 *   expects - plain text in that field would be shown with its control words
 *   missing rather than as text.
 *
 * Field names follow what the published sample file uses (`OZ`, `Menge`, `ME`,
 * `Bedarf`, `ZZGruppeNr`, `Kurztext`, `Langtext`), and numbers its decimal
 * comma. Prices are written as `EP` and `GB`, the names GAEB 90 uses for them;
 * the reader takes the same ones, so a round trip is stable either way.
 *
 * The result is UTF-8; {@see GaebWriter} puts it into the ANSI code page the
 * header declares. The texts are already reduced to what it holds, and
 * {@see getLosses()} says at what price.
 */
final class Gaeb2000Generator {
    /** The ordinal number takes at most fourteen places and five hierarchy levels. */
    private const MASK_LENGTH = 14;

    private const MASK_LEVELS = 5;

    private readonly GaebCalculator $calculator;

    private int $replaced = 0;

    private int $missing = 0;

    public function __construct(?GaebCalculator $calculator = null) {
        $this->calculator = $calculator ?? new GaebCalculator;
    }

    /**
     * How a document is laid out in GAEB 2000: level widths and ordinal numbers.
     *
     * @param list<int>|null $levels widths to use instead, the last one for the item
     *
     * @throws InvalidArgumentException If the ordinal numbers do not fit
     */
    public static function layout(GaebBoq $boq, ?array $levels = null): GaebOrdinalLayout {
        $fixed = null;
        if ($levels !== null && $levels !== []) {
            $item = array_pop($levels);
            $fixed = new GaebOrdinalMask($levels, $item);
        }

        return GaebOrdinalLayout::for($boq, 'GAEB 2000', self::MASK_LENGTH, self::MASK_LEVELS, new GaebOrdinalMask([2, 2], 4), fixed: $fixed);
    }

    /**
     * @param list<int>|null $levels widths of the ordinal number levels to use instead of the ones that follow from the document
     * @param string|null    $date   date of the file, ISO or `TT.MM.JJJJ`
     *
     * @throws InvalidArgumentException If the ordinal numbers do not fit the widths or the date is none
     */
    public function generate(GaebBoq $boq, GaebPhase $phase, ?array $levels = null, ?string $date = null): string {
        $this->replaced = $this->missing = 0;
        $boq = GaebOrdinals::withGroups($boq);
        $layout = self::layout($boq, $levels);

        $out = "#begin[GAEB]\r\n";
        $out .= $this->gaebInfo($date);
        $out .= $this->projectInfo($boq);

        $out .= " #begin[Vergabe]\r\n";
        $out .= $this->field('DP', $phase->value, 2);
        $out .= "  #begin[LV]\r\n";
        $out .= $this->lvInfo($boq, $layout->getMask());
        $out .= $this->body($boq, $phase, $layout);
        $out .= "  #end[LV]\r\n";
        $out .= " #end[Vergabe]\r\n";
        $out .= "#end[GAEB]\r\n";

        return $out;
    }

    /**
     * What the last {@see generate()} had to change to make it fit.
     *
     * @return list<string>
     */
    public function getLosses(): array {
        $losses = [];
        if ($this->missing > 0) {
            $losses[] = "{$this->missing} Mengen sind keine Zahl und fehlen in der Datei.";
        }
        if ($this->replaced > 0) {
            $losses[] = "{$this->replaced} Zeichen kennt der Zeichensatz ANSI nicht; dort steht ein Fragezeichen.";
        }

        return $losses;
    }

    private function gaebInfo(?string $date): string {
        $german = $date === null || DateHelper::isGermanDate($date) ? $date : DateHelper::isoToGerman($date);
        if ($german === false) {
            throw new InvalidArgumentException('Das Datum der GAEB-2000-Datei ist weder ISO noch TT.MM.JJJJ.');
        }

        return " #begin[GAEBInfo]\r\n"
            . $this->field('Version', '1.1', 2)
            . $this->field('VersMon', '11', 2)
            . $this->field('VersJahr', '2000', 2)
            . $this->field('Datum', $german ?? '01.01.2026', 2)
            . $this->field('Zeichensatz', 'ANSI', 2)
            . $this->field('ProgSystem', 'php-erechnung-toolkit', 2)
            . " #end[GAEBInfo]\r\n";
    }

    private function projectInfo(GaebBoq $boq): string {
        return " #begin[PrjInfo]\r\n"
            . $this->field('Name', $boq->getProjectName() ?? '', 2)
            . $this->field('Wae', $boq->getCurrency()->value, 2)
            . " #end[PrjInfo]\r\n";
    }

    private function lvInfo(GaebBoq $boq, GaebOrdinalMask $mask): string {
        $out = "   #begin[LVInfo]\r\n"
            . $this->field('Name', $boq->getProjectName() ?? '', 4);

        $levels = array_map(static fn (int $width): array => ['LVStufe', $width], $mask->getGroups());
        $levels[] = ['Position', $mask->getItem()];
        if ($mask->getIndex() > 0) {
            $levels[] = ['Index', $mask->getIndex()];
        }
        foreach ($levels as [$type, $length]) {
            $out .= "    #begin[LVGlied]\r\n"
                . $this->field('Typ', $type, 5)
                . $this->field('Laenge', (string) $length, 5)
                . "    #end[LVGlied]\r\n";
        }

        return $out . "   #end[LVInfo]\r\n";
    }

    /**
     * Groups with their children. A group is written around everything below
     * it, so the nesting of the file mirrors the hierarchy.
     */
    private function body(GaebBoq $boq, GaebPhase $phase, GaebOrdinalLayout $layout, ?string $parent = null, int $depth = 3): string {
        $out = '';
        $indent = str_repeat(' ', $depth);

        foreach ($boq->getSections() as $section) {
            if ($section->getParentReference() !== $parent) {
                continue;
            }

            $out .= "{$indent}#begin[LVBereich]\r\n"
                . $this->field('OZ', rtrim($layout->section($section->getReference())), $depth + 1)
                . $this->field('Bez', $section->getLabel() ?? '', $depth + 1)
                . $this->body($boq, $phase, $layout, $section->getReference(), $depth + 1)
                . "{$indent}#end[LVBereich]\r\n";
        }

        foreach ($boq->getItems() as $item) {
            if ($item->getSectionReference() !== $parent) {
                continue;
            }
            $out .= $item->getType() === GaebItemType::Note ? $this->note($item, $depth) : $this->item($boq, $item, $phase, $layout, $depth);
        }

        return $out;
    }

    private function item(GaebBoq $boq, GaebItem $item, GaebPhase $phase, GaebOrdinalLayout $layout, int $depth): string {
        $indent = str_repeat(' ', $depth);
        $inner = $depth + 1;

        $out = "{$indent}#begin[Position]\r\n"
            . $this->field('OZ', rtrim($layout->item($item)), $inner);

        if ($phase->carriesTexts()) {
            $out .= $this->kind($item, $inner);
        }

        $quantity = $item->getQuantity() === null ? null : NumberHelper::normalizeDecimalStringOrNull($item->getQuantity());
        if ($quantity !== null) {
            $out .= $this->field('Menge', str_replace('.', ',', $quantity), $inner);
        } elseif ($item->getQuantity() !== null) {
            $this->missing++;
        }
        if ($item->getUnit() !== null) {
            $out .= $this->field('ME', $item->getUnit(), $inner);
        }

        // Der Satz eines Zuschlags ist kein Einheitspreis: nur sein Betrag reist mit.
        $total = $item->getTotalPrice();
        if ($item->getType() === GaebItemType::Markup) {
            $total ??= $item->getUnitPrice() === null ? null : $this->calculator->markupAmount($boq, $item);
        } elseif ($item->getUnitPrice() !== null) {
            $out .= $this->field('EP', $this->amount($item->getUnitPrice()), $inner);
        }
        if ($total !== null) {
            $out .= $this->field('GB', $this->amount($total), $inner);
        }

        return $out . $this->description($item, $inner) . "{$indent}#end[Position]\r\n";
    }

    /** Alternatives share a group; number 0 is the base execution, `Bedarf` marks a provisional item. */
    private function kind(GaebItem $item, int $depth): string {
        $out = '';
        $number = $item->getAlternativeNo() ?? ($item->getType() === GaebItemType::Base ? 0 : null);
        if ($item->getAlternativeGroup() !== null) {
            $out .= $this->field('ZZGruppeNr', $item->getAlternativeGroup(), $depth);
        }
        if ($number !== null) {
            $out .= $this->field('ZZLfdNr', (string) $number, $depth);
        }
        if ($item->getProvisionKind() !== 'WithTotal' && ($item->getProvisionKind() !== null || $item->getType() === GaebItemType::Optional)) {
            $out .= $this->field('Bedarf', 'E', $depth);
        }

        return $out;
    }

    private function note(GaebItem $item, int $depth): string {
        $indent = str_repeat(' ', $depth);

        return "{$indent}#begin[Hinweis]\r\n" . $this->description($item, $depth + 1) . "{$indent}#end[Hinweis]\r\n";
    }

    private function description(GaebItem $item, int $depth): string {
        if ($item->getShortText() === null && $item->getLongText() === null) {
            return '';
        }

        $indent = str_repeat(' ', $depth);
        $out = "{$indent}#begin[Beschreibung]\r\n";
        if ($item->getShortText() !== null) {
            $out .= $this->field('Kurztext', $item->getShortText(), $depth + 1);
        }
        if ($item->getLongText() !== null) {
            $out .= str_repeat(' ', $depth + 1) . '[Langtext]' . GaebRtf::fromPlain($item->getLongText()) . "\r\n"
                . str_repeat(' ', $depth + 1) . "[end]\r\n";
        }

        return $out . "{$indent}#end[Beschreibung]\r\n";
    }

    /** Amount with a decimal comma: at least two decimals, more only where the price has them. */
    private function amount(Money $amount): string {
        $trimmed = NumberHelper::trimTrailingZeros($amount->getAmount());
        $decimals = str_contains($trimmed, '.') ? strlen($trimmed) - (int) strpos($trimmed, '.') - 1 : 0;

        return str_replace('.', ',', $decimals < 2 ? $amount->withScale(2)->getAmount() : $trimmed);
    }

    /** One field on one line. A value must not close itself. */
    private function field(string $tag, string $value, int $depth): string {
        $value = str_replace('[end]', '(end)', GaebCharset::fit($value, GaebFormat::Gaeb2000, $this->replaced));

        return str_repeat(' ', $depth) . "[{$tag}]{$value}[end]\r\n";
    }
}
