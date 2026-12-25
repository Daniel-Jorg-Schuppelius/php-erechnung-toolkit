<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebOrdinalMask.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

/**
 * How many places each level of an ordinal number takes - the `1122PPPPI` of
 * the GAEB 90 opening record: hierarchy levels, item counter, index.
 *
 * GAEB 90, GAEB 2000 and the DA11 all write the number without separators, so
 * the widths are the only thing that says where one level ends.
 *
 * @phpstan-type OrdinalParts array{groups: list<string>, item: string, index: string}
 */
final class GaebOrdinalMask {
    /** @param list<int> $groups places per hierarchy level */
    public function __construct(
        private readonly array $groups,
        private readonly int $item,
        private readonly int $index = 0
    ) {}

    /**
     * Reads a mask. Each run of equal markers is a level, the `I` run the index
     * and the `P` run (or, in foreign masks, the last one) the item counter;
     * `0` and blanks fill up places that are not in use.
     */
    public static function fromString(?string $mask): ?self {
        $mask = strtoupper((string) $mask);
        if (preg_match_all('/([^0 ])\1*/', $mask, $matches) < 1) {
            return null;
        }

        $runs = $matches[0];
        $index = 0;
        if (count($runs) > 1 && $runs[count($runs) - 1][0] === 'I') {
            $index = strlen((string) array_pop($runs));
        }
        $item = strlen((string) array_pop($runs));

        return new self(array_map(strlen(...), $runs), $item, $index);
    }

    /** @return list<int> places per hierarchy level */
    public function getGroups(): array {
        return $this->groups;
    }

    public function getItem(): int {
        return $this->item;
    }

    public function getIndex(): int {
        return $this->index;
    }

    public function length(): int {
        return array_sum($this->groups) + $this->item + $this->index;
    }

    public function toString(): string {
        $mask = '';
        foreach ($this->groups as $level => $width) {
            $mask .= str_repeat((string) ($level + 1), $width);
        }

        return $mask . str_repeat('P', $this->item) . str_repeat('I', $this->index);
    }

    /**
     * Takes an ordinal number of the file apart. Levels without content stay
     * empty; null when the number is longer than the mask.
     *
     * @return OrdinalParts|null
     */
    public function split(string $raw): ?array {
        $raw = rtrim($raw);
        if (mb_strlen($raw) > $this->length()) {
            $raw = trim($raw);
            if (mb_strlen($raw) > $this->length()) {
                return null;
            }
        }

        $offset = 0;
        $take = static function (int $width) use ($raw, &$offset): string {
            $part = trim(mb_substr($raw, $offset, $width));
            $offset += $width;

            return $part;
        };

        return ['groups' => array_map($take, $this->groups), 'item' => $take($this->item), 'index' => $take($this->index)];
    }

    /** @param OrdinalParts $parts */
    public function fits(array $parts): bool {
        if (count($parts['groups']) > count($this->groups)) {
            return false;
        }
        foreach ($parts['groups'] as $level => $group) {
            if (mb_strlen($group) > $this->groups[$level]) {
                return false;
            }
        }

        return mb_strlen($parts['item']) <= $this->item && mb_strlen($parts['index']) <= $this->index;
    }

    /**
     * The number as the file carries it: every level right aligned in its
     * places, a missing one blank.
     *
     * @param OrdinalParts $parts
     */
    public function render(array $parts): string {
        $out = '';
        foreach ($this->groups as $level => $width) {
            $out .= self::cell($parts['groups'][$level] ?? '', $width);
        }

        return $out . self::cell($parts['item'], $this->item) . self::cell($parts['index'], $this->index);
    }

    private static function cell(string $value, int $width): string {
        return str_repeat(' ', max(0, $width - mb_strlen($value))) . $value;
    }
}
