<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebWriter.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Generators;

use ERechnungToolkit\Entities\Gaeb\{GaebBoq, GaebItem, GaebParty};
use ERechnungToolkit\Enums\{GaebFormat, GaebItemType, GaebPhase};
use ERechnungToolkit\Helper\Gaeb\{GaebCharset, GaebOrdinals};
use InvalidArgumentException;

/**
 * Writes a bill of quantity into a chosen family - and says what does not fit.
 *
 * Converting between the families is lossy in one direction: GAEB DA XML holds
 * things the older grid simply has no columns for. Silently dropping them is
 * the dangerous part, because the receiving side cannot tell a missing text
 * complement from one that was never there. Every write therefore returns a
 * list of what was left behind, meant to be shown or logged, never swallowed.
 *
 * The other direction is safe: a document read from GAEB 90 or 2000 carries
 * less, so writing it as DA XML loses nothing.
 *
 * What cannot be lost without damage is refused instead: an ordinal number that
 * does not fit would point at another item once it is cut, a value of the takeoff
 * would become another quantity.
 *
 * The content is what goes into the file, in the code page of its family -
 * GAEB 90 and DA11 in 850, GAEB 2000 in Windows-1252, DA XML in UTF-8.
 */
final class GaebWriter {
    public function __construct(
        private readonly GaebDaXmlGenerator $xml = new GaebDaXmlGenerator,
        private readonly Gaeb90Generator $gaeb90 = new Gaeb90Generator,
        private readonly Gaeb2000Generator $gaeb2000 = new Gaeb2000Generator,
        private readonly Da11Generator $da11 = new Da11Generator,
    ) {}

    /**
     * @param  string|null     $date       date of the file (ISO); GAEB 90 and DA11 have no field for it
     * @param  GaebParty|null  $contractor bidder, mandatory in X84/X86/X87
     * @return array{content: string, losses: list<string>}
     *
     * @throws InvalidArgumentException If the format cannot be written, the ordinal numbers do not fit into it or
     *                                  a line of the takeoff does not fit its record
     */
    public function write(
        GaebBoq $boq,
        GaebFormat $format,
        GaebPhase $phase,
        ?string $date = null,
        ?GaebParty $contractor = null,
        ?GaebParty $client = null
    ): array {
        if (!$format->isWritable()) {
            throw new InvalidArgumentException("Writing {$format->value} is not supported yet.");
        }

        $result = match ($format) {
            GaebFormat::DaXml => [
                'content' => $this->xml->generate($boq, $phase, $boq->getCurrency()->value, $date, 'php-erechnung-toolkit', null, null, $contractor, $client),
                'losses' => array_merge($this->lossesForDaXml($boq), $this->xml->getLosses()),
            ],
            GaebFormat::Gaeb2000 => [
                'content' => $this->gaeb2000->generate($boq, $phase, null, $date),
                'losses' => array_merge($this->lossesForKeywordFormat($boq, $phase), $this->gaeb2000->getLosses()),
            ],
            // Die DA11 trägt ausschließlich die Mengenermittlung - Texte,
            // Mengen und Preise des Verzeichnisses haben dort keinen Platz.
            GaebFormat::Da11 => [
                'content' => $this->da11->generate($boq),
                'losses' => array_merge($this->da11->getLosses(), $this->lossesForDa11($boq, $phase)),
            ],
            default => [
                'content' => $this->gaeb90->generate($boq, $phase),
                'losses' => array_merge($this->lossesForGrid($boq, $phase), $this->gaeb90->getLosses()),
            ],
        };
        $result['content'] = GaebCharset::encode($result['content'], $format);

        return $result;
    }

    /**
     * What DA XML rejects even though the model holds it.
     *
     * The addendum number is the case in point: GAEB defines it as a number up
     * to 999 (`tgCONo`), while the application may well carry a speaking one.
     * Writing it anyway produces a file the other side refuses - naming it here
     * puts the problem where it can be fixed.
     *
     * @return list<string>
     */
    public function lossesForDaXml(GaebBoq $boq): array {
        $offending = [];
        foreach ($boq->getItems() as $item) {
            $number = $item->getChangeOrderNo();
            if ($number === null) {
                continue;
            }
            if (preg_match('/^\d{1,3}$/', $number) !== 1) {
                $offending[$item->getReference()] = $number;
            }
        }

        if ($offending === []) {
            return [];
        }

        $sample = array_slice($offending, 0, 3, true);
        $named = [];
        foreach ($sample as $reference => $number) {
            $named[] = "{$reference}: \"{$number}\"";
        }

        return [sprintf(
            '%d Nachtragsnummer(n) sind für GAEB unzulässig (erlaubt sind 0 bis 999): %s%s.',
            count($offending),
            implode(', ', $named),
            count($offending) > 3 ? ' …' : ''
        )];
    }

    /**
     * What the DA11 cannot carry. It is a quantity survey, not a bill of
     * quantity: everything the award document describes stays behind.
     *
     * @return list<string>
     */
    public function lossesForDa11(GaebBoq $boq, GaebPhase $phase): array {
        $losses = [];

        if ($phase !== GaebPhase::QuantitySurvey) {
            $losses[] = 'Die DA11 trägt nur die Mengenermittlung; Texte, Mengen und Preise der Phase ' . $phase->label() . ' entfallen.';
        }

        $withoutLines = 0;
        foreach ($boq->getItems() as $item) {
            if ($item->getTakeoffLines() === []) {
                $withoutLines++;
            }
        }
        if ($withoutLines > 0) {
            $losses[] = "{$withoutLines} Position(en) ohne Aufmaßzeilen erscheinen nicht in der Datei.";
        }
        if ($boq->getSections() !== []) {
            $losses[] = 'Die Gliederung steckt in der Ordnungszahl; eigene Gruppensätze kennt die DA11 nicht.';
        }

        return $losses;
    }

    /**
     * What GAEB 2000 cannot carry. It holds more than the grid - long texts
     * keep their line breaks, the ordinal number is not capped at nine digits -
     * but the additions of DA XML have no place there either.
     *
     * @param  GaebPhase|null  $phase  phase to be written; null names what any of them would lose
     * @return list<string>
     */
    public function lossesForKeywordFormat(GaebBoq $boq, ?GaebPhase $phase = null): array {
        $complements = 0;
        $assignments = 0;
        $splits = 0;
        $shares = 0;

        foreach ($boq->getItems() as $item) {
            if ($item->getTextComplements() !== []) {
                $complements++;
            }
            if ($item->getCatalogAssignments() !== []) {
                $assignments++;
            }
            if ($item->getQuantitySplits() !== []) {
                $splits++;
            }
            if ($item->getUnitPriceComponents() !== []) {
                $shares++;
            }
        }

        $losses = $this->ordinalLosses($boq, 'GAEB 2000', 14, static fn (GaebBoq $boq): array => Gaeb2000Generator::layout($boq)->getShortened());
        if ($complements > 0) {
            $losses[] = "{$complements} Positionen tragen Textergänzungen, die GAEB 2000 nicht kennt.";
        }
        if ($assignments > 0) {
            $losses[] = "{$assignments} Positionen tragen Katalogzuordnungen (z. B. Kostengruppen), die entfallen.";
        }
        if ($splits > 0) {
            $losses[] = "{$splits} Positionen haben Teilmengen, die GAEB 2000 nicht abbildet.";
        }
        if ($shares > 0) {
            $losses[] = "{$shares} Positionen tragen aufgegliederte Einheitspreise; die Anteile entfallen.";
        }
        if ($phase?->carriesTexts() === false) {
            return $losses;
        }

        return array_merge($losses, $this->countedLosses($boq, [
            '%d Bedarfspositionen mit Gesamtbetrag stehen als Normalpositionen in der Datei.' => static fn (GaebItem $item): bool => $item->getProvisionKind() === 'WithTotal',
            '%d Stundenlohnpositionen stehen als Normalpositionen in der Datei.' => static fn (GaebItem $item): bool => $item->isHourlyItem(),
            '%d Zuschlagspositionen stehen als Positionen mit festem Betrag in der Datei; Satz und Bezug entfallen.' => static fn (GaebItem $item): bool => $item->getType() === GaebItemType::Markup,
            '%d Nachtragspositionen verlieren Nummer und Status.' => static fn (GaebItem $item): bool => $item->getChangeOrderNo() !== null,
        ]), $this->commonLosses($boq));
    }

    /**
     * What GAEB 90 cannot carry. Each entry names the cause and how often it
     * occurs, so the finding can be acted on instead of merely noted.
     *
     * @param  GaebPhase|null  $phase  phase to be written; null names what any of them would lose
     * @return list<string>
     */
    public function lossesForGrid(GaebBoq $boq, ?GaebPhase $phase = null): array {
        $ordinals = new GaebOrdinals($boq);
        $alphanumeric = 0;
        $complements = 0;
        $shares = 0;
        $assignments = 0;
        $splits = 0;
        $changeOrders = 0;
        $notes = 0;

        foreach ($boq->getItems() as $item) {
            // Der Index darf ein Buchstabe sein, die Stufen davor nicht.
            $parts = $ordinals->parts($item);
            if (GaebOrdinals::hasOrdinal($item) && preg_match('/[^0-9]/', implode('', $parts['groups']) . $parts['item']) === 1) {
                $alphanumeric++;
            }
            if ($item->getTextComplements() !== []) {
                $complements++;
            }
            if ($item->getUnitPriceComponents() !== []) {
                $shares++;
            }
            if ($item->getCatalogAssignments() !== []) {
                $assignments++;
            }
            if ($item->getQuantitySplits() !== []) {
                $splits++;
            }
            if ($item->getChangeOrderNo() !== null) {
                $changeOrders++;
            }
            if ($item->getType()->value === 'note') {
                $notes++;
            }
        }

        $losses = $this->ordinalLosses($boq, 'GAEB 90', 9, static fn (GaebBoq $boq): array => Gaeb90Generator::layout($boq)->getShortened());
        if ($alphanumeric > 0) {
            $losses[] = "{$alphanumeric} Ordnungszahlen enthalten Buchstaben; GAEB 90 sieht dafür nur den Index vor.";
        }
        if ($complements > 0) {
            $losses[] = "{$complements} Positionen tragen Textergänzungen, die GAEB 90 nicht kennt.";
        }
        if ($shares > 0) {
            $losses[] = "{$shares} Positionen tragen aufgegliederte Einheitspreise; die Anteile entfallen.";
        }
        if ($assignments > 0) {
            $losses[] = "{$assignments} Positionen tragen Katalogzuordnungen (z. B. Kostengruppen), die entfallen.";
        }
        if ($splits > 0) {
            $losses[] = "{$splits} Positionen haben Teilmengen, die GAEB 90 nicht abbildet.";
        }
        if ($changeOrders > 0) {
            $losses[] = "{$changeOrders} Nachtragspositionen verlieren Nummer und Status.";
        }
        if ($notes > 0) {
            $losses[] = "{$notes} Hinweistexte werden nicht übertragen.";
        }
        if ($boq->getCatalogs() !== []) {
            $losses[] = 'Die Katalogdefinitionen des Kopfes entfallen.';
        }
        if ($phase?->carriesTexts() === false) {
            return $losses;
        }

        return array_merge($losses, $this->countedLosses($boq, [
            '%d Zuschlagspositionen nennen Satz und Grundlage, aber nicht, für welche Positionen sie gelten.' => static fn (GaebItem $item): bool => $item->getType() === GaebItemType::Markup,
            '%d Wahlpositionen verlieren das Kennzeichen Stundenlohn.' => static fn (GaebItem $item): bool => $item->isHourlyItem()
                && ($item->getAlternativeNo() !== null || $item->getType() === GaebItemType::Base || $item->getType() === GaebItemType::Alternative),
        ]), $this->commonLosses($boq));
    }

    /**
     * Additions neither of the two older families has a place for.
     *
     * @return list<string>
     */
    private function commonLosses(GaebBoq $boq): array {
        $losses = $this->countedLosses($boq, [
            '%d Positionen tragen Unterbeschreibungen, die entfallen.' => static fn (GaebItem $item): bool => $item->getSubDescriptions() !== [],
            '%d Positionen fragen die Menge beim Bieter an; das Kennzeichen entfällt.' => static fn (GaebItem $item): bool => $item->hasFreeQuantity(),
            '%d entfallene Positionen stehen ohne dieses Kennzeichen in der Datei.' => static fn (GaebItem $item): bool => $item->isNotApplicable(),
            '%d Positionen tragen einen Nachlass, der entfällt.' => static fn (GaebItem $item): bool => $item->getDiscountPercent() !== null,
            '%d Bieterkommentare entfallen.' => static fn (GaebItem $item): bool => $item->getBidderComment() !== null,
        ]);
        if ($boq->getPreamble() !== []) {
            $losses[] = 'Die Vorbemerkungen vor dem Leistungsverzeichnis entfallen.';
        }

        return $losses;
    }

    /**
     * @param  array<string, callable(GaebItem): bool>  $kinds  message with a place for the number, and what it counts
     * @return list<string>
     */
    private function countedLosses(GaebBoq $boq, array $kinds): array {
        $losses = [];
        foreach ($kinds as $message => $applies) {
            $count = count(array_filter($boq->getItems(), $applies));
            if ($count > 0) {
                $losses[] = sprintf($message, $count);
            }
        }

        return $losses;
    }

    /**
     * Ordinal numbers that only fit without their leading zeros - or not at
     * all, in which case the writer refuses the document.
     *
     * @param  callable(GaebBoq): list<string>  $shortened
     * @return list<string>
     */
    private function ordinalLosses(GaebBoq $boq, string $format, int $places, callable $shortened): array {
        try {
            $count = count($shortened($boq));
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage()];
        }

        return $count === 0 ? [] : ["{$count} Ordnungszahlen sind länger als die {$places} Stellen von {$format} und stehen ohne führende Nullen in der Datei."];
    }
}
