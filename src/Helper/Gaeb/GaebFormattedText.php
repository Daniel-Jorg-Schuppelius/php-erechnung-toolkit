<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebFormattedText.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use CommonToolkit\Helper\Data\StringHelper;
use DOMDocument;
use DOMElement;
use ERechnungToolkit\Helper\XmlText;
use SimpleXMLElement;

/**
 * Formatted text of GAEB DA XML and the plain text behind it.
 *
 * A `span` is a single line: the schema types it as `xs:normalizedString`
 * ("Einzeilige Zeichenkette"), so a line break inside it reaches the reader as
 * a space. Lines are separated by `br`, as in the examples of the technical
 * documentation, or by blocks (`p`, `div`, list items, table rows).
 *
 * @internal
 */
final class GaebFormattedText {
    private const BLOCKS = ['p', 'div', 'ul', 'ol', 'li', 'table', 'tr'];

    private function __construct() {
        // Static helper.
    }

    /** Writes the lines of a text below `$parent`: one `span` each, `br` in between. */
    public static function append(DOMDocument $dom, DOMElement $parent, string $text): void {
        $lines = StringHelper::lines($text) ?: [''];
        foreach ($lines as $index => $line) {
            if ($index > 0) {
                $parent->appendChild($dom->createElement('br'));
            }
            if ($line !== '' || count($lines) === 1) {
                $parent->appendChild($dom->createElement('span', XmlText::escape($line)));
            }
        }
    }

    /** Plain text of a node with its line breaks; null where there is none. */
    public static function read(?SimpleXMLElement $node): ?string {
        $text = $node === null ? '' : trim(self::collect($node));

        return $text === '' ? null : $text;
    }

    /** Like {@see read()}, but with the breaks at both ends - for a part of a longer text. */
    public static function collect(SimpleXMLElement $node): string {
        $own = (string) $node;
        if ($node->count() === 0) {
            // Ein Umbruch am Rand stammt von der Einrückung der Datei, nicht aus dem Text.
            return str_contains($own, "\n") ? trim($own) : $own;
        }

        $text = trim($own);
        $previous = $text;
        $afterBlock = false;
        $isFirst = $text === '';
        foreach ($node->children() as $child) {
            $name = strtolower($child->getName());
            $part = $name === 'br' ? "\n" : self::collect($child);
            $isBlock = in_array($name, self::BLOCKS, true);

            // Ein Block beginnt und endet mit der Zeile; ein br am Ende des Blocks zählt nicht doppelt.
            if (!$isFirst && ($isBlock || $afterBlock) && !($afterBlock && str_ends_with($previous, "\n"))) {
                $text .= "\n" . $part;
            } else {
                $text = self::join($text, $part);
            }
            $previous = $part;
            $afterBlock = $isBlock;
            $isFirst = false;
        }

        return $text;
    }

    /** Two parts of one line, with a space where neither brings one. */
    public static function join(string $left, string $right): string {
        $isOpen = $left !== '' && $right !== '' && !ctype_space(substr($left, -1)) && !ctype_space($right[0]);

        return $left . ($isOpen ? ' ' : '') . $right;
    }
}
