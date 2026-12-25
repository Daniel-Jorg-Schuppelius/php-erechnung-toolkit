<?php
/*
 * Created on   : Sun Aug 16 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : Gaeb2000Parser.php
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
use ERechnungToolkit\Helper\Gaeb\{Gaeb2000Object, GaebOrdinalMask, GaebRtf};
use InvalidArgumentException;

/**
 * Reader for the GAEB 2000 family (`.p81` … `.p86`).
 *
 * Unlike GAEB 90 this format is not a grid but a keyword syntax: objects open
 * with `#begin[Name]` and close with `#end[Name]`, fields are written as
 * `[Tag]value[end]` and may run over several lines. Nesting carries the
 * structure, so groups (`LVBereich`) can contain groups, and the ordinal number
 * of a position arrives unsplit - how it divides into levels is declared once in
 * the header (`LVGlied`).
 *
 * Every field belongs to the object it stands in: the text of a sub description
 * is not the text of its position. Notes (`Hinweis`) become items of their own,
 * as in the other two families.
 *
 * Texts are RTF. They are reduced to plain text here: the format is a
 * transport detail, and keeping the control words would put markup into a field
 * that everything downstream treats as text.
 *
 * What is no number, and what this reader does not interpret, is named by
 * {@see GaebBoq::getWarnings()}.
 */
final class Gaeb2000Parser {
    /** Prices keep a tenth of a cent, like everywhere else in GAEB. */
    private const MONEY_SCALE = 4;

    /** Fields of a description that belong to the object around it. */
    private const DESCRIPTION_FIELDS = ['Kurztext', 'Langtext'];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<array{reference: string, parent: ?string}> */
    private array $sections = [];

    /** @throws InvalidArgumentException If the content is no GAEB 2000 document */
    public function parse(string $content, ?CurrencyCode $currency = null): GaebBoq {
        if (!str_contains($content, '#begin[')) {
            throw new InvalidArgumentException('File is not a valid GAEB 2000 document.');
        }

        $this->warnings = $this->sections = [];
        $mask = $this->mask($content);
        $documentCurrency = $currency ?? $this->currency($content);

        /** @var array<int, ?string> $labels */
        $labels = [];
        $items = [];
        /** @var array<string, int> $notes notes per group */
        $notes = [];
        $skipped = 0;

        /** @var list<Gaeb2000Object> $stack open objects */
        $stack = [];
        $offset = 0;
        $line = 1;
        $counted = 0;

        while (preg_match('/#(begin|end)\[([^\]\r\n]*)\]|\[([A-Za-z][A-Za-z0-9]*)\]/', $content, $token, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $line += substr_count($content, "\n", $counted, $token[0][1] - $counted);
            $counted = $token[0][1];
            $offset = $token[0][1] + strlen($token[0][0]);
            $parent = $stack === [] ? null : $stack[count($stack) - 1];

            if (isset($token[3])) {
                $value = $this->value($content, $offset);
                if ($value === null) {
                    $this->warnings[] = "Zeile {$line}: Das Feld {$token[3][0]} hat kein Ende und bleibt leer.";
                } elseif ($parent !== null) {
                    $parent->fields[$token[3][0]] = GaebRtf::isRtf($value) ? GaebRtf::toPlain($value) : $value;
                }

                continue;
            }

            if ($token[1][0] === 'begin') {
                // Eine Gruppe steht fest, sobald ihr erstes Kind beginnt - auch ohne Bezeichnung.
                if ($parent?->name === 'LVBereich') {
                    $this->enterGroup($parent, $mask);
                }
                $stack[] = new Gaeb2000Object($token[2][0], $line, $parent?->group);

                continue;
            }

            $object = array_pop($stack);
            if ($object === null) {
                continue;
            }
            $parent = $stack === [] ? null : $stack[count($stack) - 1];

            switch ($object->name) {
                case 'Beschreibung':
                    // Mehrere Beschreibungen eines Objekts ergeben zusammen seinen Text.
                    foreach (self::DESCRIPTION_FIELDS as $tag) {
                        $text = $object->get($tag);
                        if ($parent !== null && $text !== null) {
                            $parent->fields[$tag] = isset($parent->fields[$tag]) ? $parent->fields[$tag] . "\n" . $text : $text;
                        }
                    }
                    break;

                case 'UnterBeschr':
                    if ($parent !== null) {
                        $parent->subDescriptions[] = new GaebSubDescription($object->get('UbNr'), $this->number($object, 'Menge'), $object->get('ME'));
                    }
                    break;

                case 'LVBereich':
                    $this->enterGroup($object, $mask);
                    if ($object->section !== null) {
                        $labels[$object->section] = $this->inline($object->get('Bez'));
                    }
                    break;

                case 'Position':
                    $items[] = $this->item($object, $mask, $documentCurrency, count($items));
                    break;

                case 'Hinweis':
                    $key = $object->group ?? '';
                    $notes[$key] = ($notes[$key] ?? 0) + 1;
                    $items[] = new GaebItem(
                        reference: ($object->group !== null ? $object->group . '.' : '') . sprintf('H%02d', $notes[$key]),
                        sectionReference: $object->group,
                        type: GaebItemType::Note,
                        shortText: $this->inline($object->get('Kurztext')),
                        longText: $object->get('Langtext'),
                        position: count($items),
                    );
                    break;

                case 'AusfBeschr':
                    $skipped++;
                    break;
            }
        }

        if ($stack !== []) {
            $this->warnings[] = 'Die Datei bricht ab: ' . count($stack) . ' Objekte haben kein Ende, ihr Inhalt fehlt.';
        }
        if ($skipped > 0) {
            $this->warnings[] = "{$skipped} Ausführungsbeschreibungen (AusfBeschr) werden nicht gelesen.";
        }

        $sections = [];
        foreach ($this->sections as $position => $section) {
            $sections[] = new GaebSection(
                reference: $section['reference'],
                parentReference: $section['parent'],
                label: $labels[$position] ?? null,
                position: $position,
            );
        }

        return new GaebBoq(
            phaseCode: $this->field($content, 'DP'),
            projectName: $this->field($content, 'Name'),
            sections: $sections,
            items: $items,
            currency: $documentCurrency,
            ordinalMask: $mask?->toString(),
            warnings: $this->warnings,
        );
    }

    /**
     * Value behind an opening tag, up to its `[end]`. Null where the next object
     * begins first: the field was never closed, and reading on would put the
     * rest of the file into it.
     *
     * @param int $offset start of the value; afterwards the place to read on
     */
    private function value(string $content, int &$offset): ?string {
        if (preg_match('/\[end\]|[\r\n][ \t]*#(?:begin|end)\[/', $content, $match, PREG_OFFSET_CAPTURE, $offset) !== 1) {
            $offset = strlen($content);

            return null;
        }

        [$found, $position] = $match[0];
        $value = substr($content, $offset, $position - $offset);
        if ($found !== '[end]') {
            return null;
        }
        $offset = $position + strlen($found);

        return trim($value);
    }

    /** Enters a group into the list, once, and hands its number to everything below it. */
    private function enterGroup(Gaeb2000Object $group, ?GaebOrdinalMask $mask): void {
        if ($group->section !== null || $group->isSkipped) {
            return;
        }

        $reference = $this->reference($group->get('OZ'), $mask);
        if ($reference === '') {
            $group->isSkipped = true;
            $this->warnings[] = "Zeile {$group->line}: Eine Gruppe ohne Ordnungszahl wird übergangen, ihr Inhalt zählt zur Gruppe darüber.";

            return;
        }

        $group->section = count($this->sections);
        $this->sections[] = ['reference' => $reference, 'parent' => $group->group];
        $group->group = $reference;
    }

    private function item(Gaeb2000Object $object, ?GaebOrdinalMask $mask, CurrencyCode $currency, int $position): GaebItem {
        $reference = $this->reference($object->get('OZ'), $mask);
        if ($reference === '') {
            $this->warnings[] = "Zeile {$object->line}: Die Position hat keine Ordnungszahl.";
        }

        $number = (string) $object->get('ZZLfdNr');
        $alternativeNo = ctype_digit($number) ? (int) $number : null;
        $provision = match ($object->get('Bedarf')) {
            null => null,
            'M' => 'WithTotal',
            default => 'WithoutTotal',
        };

        return new GaebItem(
            reference: $reference,
            sectionReference: $object->group,
            type: match (true) {
                $provision !== null => GaebItemType::Optional,
                $alternativeNo === null => GaebItemType::Standard,
                $alternativeNo === 0 => GaebItemType::Base,
                default => GaebItemType::Alternative,
            },
            shortText: $this->inline($object->get('Kurztext') ?? $object->get('Bez')),
            longText: $object->get('Langtext'),
            quantity: $this->number($object, 'Menge'),
            unit: $object->get('ME'),
            unitPrice: $this->money($object, 'EP', $currency),
            totalPrice: $this->money($object, 'GB', $currency),
            provisionKind: $provision,
            alternativeGroup: $object->get('ZZGruppeNr'),
            alternativeNo: $alternativeNo,
            subDescriptions: $object->subDescriptions,
            position: $position,
        );
    }

    /**
     * Widths of the ordinal number levels, declared once in the header
     * (`LVGlied` with `Typ` and `Laenge`). Without them the number cannot be
     * split.
     */
    private function mask(string $content): ?GaebOrdinalMask {
        $groups = [];
        $item = 0;
        $index = 0;
        preg_match_all('/#begin\[LVGlied\](.*?)#end\[LVGlied\]/s', $content, $matches);
        foreach ($matches[1] as $level) {
            $length = $this->field($level, 'Laenge');
            if ($length === null || !ctype_digit($length) || (int) $length === 0) {
                continue;
            }
            match ($this->field($level, 'Typ')) {
                'Position' => $item = (int) $length,
                'Index' => $index = (int) $length,
                default => $groups[] = (int) $length,
            };
        }

        // Ohne Positionsstufe zählt die letzte Stufe die Positionen.
        $item = $item > 0 ? $item : (array_pop($groups) ?? 0);

        return $item > 0 ? new GaebOrdinalMask($groups, $item, $index) : null;
    }

    private function reference(?string $raw, ?GaebOrdinalMask $mask): string {
        $parts = $mask?->split((string) $raw);
        if ($parts === null) {
            return trim((string) $raw);
        }

        return implode('.', array_filter(
            [...$parts['groups'], $parts['item'], $parts['index']],
            static fn (string $part): bool => $part !== ''
        ));
    }

    private function currency(string $content): CurrencyCode {
        $code = $this->field($content, 'Wae');

        return $code === null ? CurrencyCode::Euro : (CurrencyCode::tryFrom(strtoupper($code)) ?? CurrencyCode::Euro);
    }

    private function field(string $content, string $tag): ?string {
        return preg_match('/\[' . preg_quote($tag, '/') . '\](.*?)\[end\]/s', $content, $matches) === 1
            ? trim($matches[1])
            : null;
    }

    /**
     * Number of a field: decimal comma as the format has it, decimal point as
     * this toolkit used to write it, thousands separators where they are
     * unmistakable.
     *
     * @return numeric-string|null
     */
    private function number(Gaeb2000Object $object, string $tag): ?string {
        $value = $object->get($tag);
        if ($value === null) {
            return null;
        }

        $plain = preg_match('/^[+-]?\d{1,3}(\.\d{3}){2,}$/', $value) === 1 ? str_replace('.', '', $value) : $value;
        $number = NumberHelper::normalizeDecimalStringOrNull($plain);
        if ($number === null) {
            $this->warnings[] = "Zeile {$object->line}: Das Feld {$tag} ist keine Zahl und bleibt leer.";
        }

        return $number;
    }

    private function money(Gaeb2000Object $object, string $tag, CurrencyCode $currency): ?Money {
        $number = $this->number($object, $tag);

        return $number === null ? null : Money::of($number, $currency, self::MONEY_SCALE);
    }

    /** Label or short text: one line. */
    private function inline(?string $value): ?string {
        return $value === null ? null : preg_replace('/\s*[\r\n]+\s*/', ' ', $value);
    }
}
