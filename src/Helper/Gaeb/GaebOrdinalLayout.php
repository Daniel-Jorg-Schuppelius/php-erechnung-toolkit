<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebOrdinalLayout.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem};
use InvalidArgumentException;

/**
 * The mask a document is written with, and its ordinal numbers in that mask.
 *
 * The mask of the source file wins, then the usual `1122PPPPI`, then one taken
 * from the numbers themselves. Where even that is too long, leading zeros go -
 * they carry no meaning. Nothing beyond that is cut: a shortened ordinal number
 * names another item, so a document that does not fit is refused.
 *
 * @phpstan-import-type OrdinalParts from GaebOrdinalMask
 */
final class GaebOrdinalLayout {
    /** @param list<string> $shortened */
    private function __construct(
        private readonly GaebOrdinals $ordinals,
        private readonly GaebOrdinalMask $mask,
        private readonly bool $compact = false,
        private readonly array $shortened = []
    ) {}

    /**
     * @param string                $format  name of the format for the message
     * @param list<GaebItem>|null   $items   items that reach the file; null = all with an ordinal number
     * @param GaebOrdinalMask|null  $fixed   mask the caller insists on
     *
     * @throws InvalidArgumentException If the ordinal numbers do not fit the format
     */
    public static function for(
        GaebBoq $boq,
        string $format,
        int $maxLength,
        int $maxLevels,
        GaebOrdinalMask $usual,
        ?array $items = null,
        ?GaebOrdinalMask $fixed = null
    ): self {
        $ordinals = new GaebOrdinals($boq);
        $all = [];
        foreach ($items ?? $boq->getItems() as $item) {
            if (GaebOrdinals::hasOrdinal($item)) {
                $all[$item->getReference()] = $ordinals->parts($item);
            }
        }
        foreach ($items === null ? $boq->getSections() : [] as $section) {
            $all[$section->getReference()] ??= GaebOrdinals::groupParts($section->getReference());
        }

        if ($fixed !== null) {
            if (!self::allFit($fixed, $all)) {
                throw new InvalidArgumentException("Die Ordnungszahlen passen nicht in die vorgegebene OZ-Maske {$fixed->toString()}.");
            }

            return new self($ordinals, $fixed);
        }

        $within = static fn (GaebOrdinalMask $mask): bool => $mask->length() <= $maxLength && count($mask->getGroups()) <= $maxLevels;

        $source = GaebOrdinalMask::fromString($boq->getOrdinalMask());
        if ($source !== null && $within($source) && self::allFit($source, $all)) {
            return new self($ordinals, $source);
        }

        // Die übliche Maske nennt zwei Gruppenstufen; ein flacheres Verzeichnis bekäme sonst leere.
        $derived = self::derive($all);
        if ($all === [] || (count($derived->getGroups()) === count($usual->getGroups()) && self::allFit($usual, $all))) {
            return new self($ordinals, $usual);
        }
        if ($within($derived)) {
            return new self($ordinals, $derived);
        }

        $compact = array_map(self::withoutZeros(...), $all);
        $derived = self::derive($compact);
        if (!$within($derived) || count(array_unique(array_map(serialize(...), $compact))) !== count($all)) {
            throw new InvalidArgumentException(sprintf(
                'Die Ordnungszahlen passen nicht in %s (höchstens %d Stellen und %d Gruppenstufen); gekürzt würden sie auf andere Positionen zeigen.',
                $format,
                $maxLength,
                $maxLevels
            ));
        }

        $shortened = array_filter(array_keys($all), static fn (int|string $reference): bool => $all[$reference] !== $compact[$reference]);

        return new self($ordinals, $derived, true, array_map(strval(...), array_values($shortened)));
    }

    public function getMask(): GaebOrdinalMask {
        return $this->mask;
    }

    /** @return list<string> ordinal numbers written without their leading zeros */
    public function getShortened(): array {
        return $this->shortened;
    }

    /** Ordinal number of an item, every level in its places. */
    public function item(GaebItem $item): string {
        return $this->render($this->ordinals->parts($item));
    }

    /** Ordinal number of a group; the places of the levels below stay blank. */
    public function section(string $reference): string {
        return $this->render(GaebOrdinals::groupParts($reference));
    }

    /** @param OrdinalParts $parts */
    private function render(array $parts): string {
        return $this->mask->render($this->compact ? self::withoutZeros($parts) : $parts);
    }

    /** @param array<int|string, OrdinalParts> $all */
    private static function allFit(GaebOrdinalMask $mask, array $all): bool {
        foreach ($all as $parts) {
            if (!$mask->fits($parts)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int|string, OrdinalParts> $all */
    private static function derive(array $all): GaebOrdinalMask {
        $groups = [];
        $item = 1;
        $index = 0;
        foreach ($all as $parts) {
            foreach ($parts['groups'] as $level => $group) {
                $groups[$level] = max($groups[$level] ?? 1, mb_strlen($group));
            }
            $item = max($item, mb_strlen($parts['item']));
            $index = max($index, mb_strlen($parts['index']));
        }
        ksort($groups);

        return new GaebOrdinalMask(array_values($groups), $item, $index);
    }

    /**
     * @param  OrdinalParts $parts
     * @return OrdinalParts
     */
    private static function withoutZeros(array $parts): array {
        $strip = static fn (string $part): string => $part === '' ? '' : (ltrim($part, '0') ?: '0');

        return ['groups' => array_map($strip, $parts['groups']), 'item' => $strip($parts['item']), 'index' => $parts['index']];
    }
}
