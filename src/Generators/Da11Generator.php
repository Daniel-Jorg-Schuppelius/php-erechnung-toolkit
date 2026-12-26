<?php
/*
 * Created on   : Sun Aug 17 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Da11Generator.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Generators;

use CommonToolkit\Helper\Data\StringHelper;
use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem};
use ERechnungToolkit\Enums\GaebFormat;
use ERechnungToolkit\Helper\Gaeb\{GaebCharset, GaebOrdinalLayout, GaebOrdinalMask, GaebTakeoffRecord, GaebTakeoffSheet};
use InvalidArgumentException;

/**
 * Writes a DA11 file - the quantity survey as the GAEB 90 world exchanges it.
 *
 * The file is a header record and one line per computed row. Everything from
 * column 13 onwards is the record {@see GaebTakeoffRecord} also writes into the
 * X31, so both formats stay in step by construction.
 *
 * The result is UTF-8 with one character per column; {@see GaebWriter} puts it
 * into the DOS code page the family travels in.
 */
final class Da11Generator {
    /** Verfahren und Ausgabe, nach denen gerechnet wurde (Kopfsatz). */
    private const PROCEDURE = '23.003';
    private const EDITION = '2009';

    /** Standard-OZ-Struktur des Leistungsverzeichnisses (REB-VB 23.003). */
    public const DEFAULT_MASK = '1122PPPPI';

    /** The ordinal number takes at most nine places and four hierarchy levels. */
    private const MASK_LENGTH = 9;

    private const MASK_LEVELS = 4;

    private const TITLE_LENGTH = 51;

    private readonly GaebTakeoffRecord $record;

    public function __construct(?GaebTakeoffRecord $record = null) {
        $this->record = $record ?? new GaebTakeoffRecord;
    }

    /**
     * What the last {@see generate()} had to change to make it fit the columns
     * and the code page.
     *
     * @var list<string>
     */
    private array $losses = [];

    /** @return list<string> */
    public function getLosses(): array {
        return $this->losses;
    }

    /**
     * @param string|null $mask ordinal number mask to use instead of the one that follows from the document
     *
     * @throws InvalidArgumentException If the ordinal numbers do not fit nine places or a line does not fit its record
     */
    public function generate(GaebBoq $boq, ?string $mask = null, ?string $contract = null): string {
        $this->losses = [];
        $surveyed = array_values(array_filter($boq->getItems(), static fn (GaebItem $item): bool => $item->getTakeoffLines() !== []));
        $layout = GaebOrdinalLayout::for(
            $boq,
            'die DA11',
            self::MASK_LENGTH,
            self::MASK_LEVELS,
            new GaebOrdinalMask([2, 2], 4, 1),
            $surveyed,
            GaebOrdinalMask::fromString($mask)
        );

        // Neun Stellen sind das Maximum der REB-VB 23.003 (Ausgabe 2009).
        $shortened = $layout->getShortened();
        if ($shortened !== []) {
            $this->losses[] = sprintf(
                '%d Ordnungszahl(en) sind länger als neun Stellen und stehen ohne führende Nullen in der Datei (%s%s).',
                count($shortened),
                implode(', ', array_slice($shortened, 0, 3)),
                count($shortened) > 3 ? ', …' : ''
            );
        }

        $replaced = 0;
        $title = GaebCharset::fit((string) $boq->getProjectName(), GaebFormat::Da11, $replaced);
        if (mb_strlen($title) > self::TITLE_LENGTH) {
            $this->losses[] = 'Die Überschrift ist länger als ' . self::TITLE_LENGTH . ' Zeichen und wurde gekürzt.';
        }
        $lines = [$this->header($title, $layout->getMask()->toString(), $contract)];

        $sheet = new GaebTakeoffSheet($boq, $this->record);
        foreach ($surveyed as $item) {
            $reference = StringHelper::pad($layout->item($item), self::MASK_LENGTH);
            foreach ($sheet->rows($item) as $row) {
                // Datenart und Ordnungszahl stehen vor dem Satz; ab Stelle 12
                // ist er mit dem der X31 identisch.
                $lines[] = '11' . $reference . $this->fit(mb_substr($row, 11), $replaced);
            }
        }
        $this->losses = [...$this->losses, ...$sheet->getLosses()];

        if ($replaced > 0) {
            $this->losses[] = "{$replaced} Zeichen kennt die Codepage 850 nicht; dort steht ein Fragezeichen.";
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    private function header(string $title, string $mask, ?string $contract): string {
        return '00'
            . StringHelper::pad(mb_substr((string) $contract, 0, 8), 8)
            . str_pad(self::PROCEDURE, 6)
            . str_pad(self::EDITION, 4)
            . StringHelper::pad(mb_substr($title, 0, self::TITLE_LENGTH), self::TITLE_LENGTH)
            // Nicht belegte Stellen stehen rechts auf „0" (REB-VB 23.003, Kopfsatz).
            . str_pad($mask, self::MASK_LENGTH, '0');
    }

    /** A record is built already: a character may be replaced, but only by one. */
    private function fit(string $record, int &$replaced): string {
        $out = '';
        foreach (mb_str_split($record) as $char) {
            $fitted = GaebCharset::fit($char, GaebFormat::Da11, $replaced);
            if (mb_strlen($fitted) !== 1) {
                $fitted = '?';
                $replaced++;
            }
            $out .= $fitted;
        }

        return $out;
    }
}
