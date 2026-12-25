<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebOrdinals.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebSection};
use ERechnungToolkit\Enums\GaebItemType;

/**
 * The ordinal numbers of a bill of quantity, taken apart into groups, item
 * counter and index.
 *
 * The dotted form does not say which part is which: `01.02.0010` may be two
 * groups and an item or a group, an item and an index. The group of the item
 * decides, then the groups of the document, then the mask of the source file;
 * only what is left is read off the shape of the number.
 *
 * @phpstan-import-type OrdinalParts from GaebOrdinalMask
 */
final class GaebOrdinals {
    /** @var array<string, true> */
    private array $sections = [];

    /** @var array<string, true> */
    private array $references = [];

    private readonly ?GaebOrdinalMask $mask;

    public function __construct(GaebBoq $boq) {
        foreach ($boq->getSections() as $section) {
            $this->sections[$section->getReference()] = true;
        }
        foreach ($boq->getItems() as $item) {
            $this->references[$item->getReference()] = true;
        }
        $this->mask = GaebOrdinalMask::fromString($boq->getOrdinalMask());
    }

    /**
     * Remarks without an ordinal number carry an internal `H` level that never
     * reaches a file (see the readers).
     */
    public static function hasOrdinal(GaebItem $item): bool {
        return $item->getType() !== GaebItemType::Note
            || preg_match('/(^|\.)H\d+$/', $item->getReference()) !== 1;
    }

    /** @return OrdinalParts */
    public function parts(GaebItem $item): array {
        $reference = $item->getReference();
        $section = $item->getSectionReference();
        $known = $section !== null && str_starts_with($reference, $section . '.');
        if (!$known) {
            $section = $this->knownGroupOf($reference);
        }

        $groups = $section === null ? [] : explode('.', $section);
        $rest = explode('.', $section === null ? $reference : substr($reference, strlen($section) + 1));

        $index = '';
        if (count($rest) > 1 && $this->endsWithIndex($rest, $groups, $reference, $known)) {
            $index = (string) array_pop($rest);
        }
        $counter = (string) array_pop($rest);

        return ['groups' => array_merge($groups, $rest), 'item' => $counter, 'index' => $index];
    }

    /** @return OrdinalParts */
    public static function groupParts(string $reference): array {
        return ['groups' => explode('.', $reference), 'item' => '', 'index' => ''];
    }

    /**
     * The document with every group its items and groups name. Bid files carry
     * prices only, so their items point to groups nobody wrote down - a writer
     * that walks the groups top down would lose them all.
     */
    public static function withGroups(GaebBoq $boq): GaebBoq {
        $ordinals = new self($boq);
        $sections = $boq->getSections();
        $known = $ordinals->sections;
        $changed = false;

        $add = static function (?string $reference) use (&$sections, &$known, &$changed): void {
            $path = null;
            foreach ($reference === null ? [] : explode('.', $reference) as $part) {
                $parent = $path;
                $path = $path === null ? $part : $path . '.' . $part;
                if (!isset($known[$path])) {
                    $known[$path] = true;
                    $sections[] = new GaebSection(reference: $path, parentReference: $parent, position: count($sections));
                    $changed = true;
                }
            }
        };

        foreach ($boq->getSections() as $section) {
            $parent = $section->getParentReference();
            if ($parent !== null && !isset($known[$parent])) {
                $add($parent);
            }
        }

        $items = [];
        foreach ($boq->getItems() as $item) {
            $section = $item->getSectionReference();
            if ($section === null && self::hasOrdinal($item)) {
                $groups = $ordinals->parts($item)['groups'];
                $section = $groups === [] ? null : implode('.', $groups);
            }
            if ($section !== null && !isset($known[$section])) {
                $add($section);
            }
            if ($section !== $item->getSectionReference()) {
                $item = $item->withSectionReference($section);
                $changed = true;
            }
            $items[] = $item;
        }

        return $changed ? $boq->withStructure($sections, $items) : $boq;
    }

    /** The longest group of the document this number starts with. */
    private function knownGroupOf(string $reference): ?string {
        $end = strrpos($reference, '.');
        while ($end !== false && $end > 0) {
            $candidate = substr($reference, 0, $end);
            if (isset($this->sections[$candidate])) {
                return $candidate;
            }
            $end = strrpos($candidate, '.');
        }

        return null;
    }

    /**
     * Is the last part the index? It is exactly one character long.
     *
     * @param non-empty-list<string> $rest   parts behind the known group
     * @param list<string>           $groups parts of the known group
     */
    private function endsWithIndex(array $rest, array $groups, string $reference, bool $known): bool {
        $last = $rest[count($rest) - 1];
        if (mb_strlen($last) !== 1) {
            return false;
        }
        if ($known && count($rest) === 2 || !ctype_digit($last)) {
            return true;
        }
        if ($this->mask !== null) {
            $levels = count($this->mask->getGroups());

            return $this->mask->getIndex() > 0 && count($groups) + count($rest) === $levels + 2;
        }
        if (isset($this->references[substr($reference, 0, -2)])) {
            return true;
        }

        // Ohne Gruppe und Maske bleibt die Form: der Positionszähler ist länger als die Gruppen davor.
        $counter = strlen($rest[count($rest) - 2]);
        $before = array_merge($groups, array_slice($rest, 0, -2));

        return $before === [] ? $counter > 3 : $counter > max(array_map(strlen(...), $before));
    }
}
