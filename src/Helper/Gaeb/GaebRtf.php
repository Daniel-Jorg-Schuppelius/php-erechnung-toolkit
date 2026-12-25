<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebRtf.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use ERechnungToolkit\Enums\GaebFormat;

/**
 * The RTF in which GAEB 2000 carries its texts, reduced to plain text and back.
 *
 * Only what the text says survives: paragraphs, line breaks and characters.
 * Control words, font tables and text marks are the transport.
 */
final class GaebRtf {
    /** Groups that hold no text of the document. */
    private const DESTINATIONS = [
        'fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'object', 'header', 'footer', 'footnote',
        'bkmkstart', 'bkmkend', 'listtable', 'listoverridetable', 'generator', 'fldinst',
    ];

    /** Control words that stand for a character. */
    private const CHARACTERS = [
        'par' => "\n", 'line' => "\n", 'sect' => "\n", 'page' => "\n", 'row' => "\n", 'cell' => ' ', 'tab' => ' ',
        'emdash' => "\u{2014}", 'endash' => "\u{2013}", 'bullet' => "\u{2022}",
        'lquote' => "\u{2018}", 'rquote' => "\u{2019}", 'ldblquote' => "\u{201C}", 'rdblquote' => "\u{201D}",
    ];

    /** Control word, hexadecimal character, escaped character, brace, line end of the source or plain text. */
    private const TOKENS = '/\\\\(?<word>[a-zA-Z]+)(?<number>-?\d+)? ?|\\\\\'(?<hex>[0-9a-fA-F]{2})|\\\\(?<symbol>[^a-zA-Z\x80-\xFF])|(?<brace>[{}])|[\r\n]+|(?<text>[^\\\\{}\r\n]+)/';

    public static function isRtf(string $text): bool {
        return str_contains($text, '\\rtf');
    }

    /**
     * Text of an RTF document in one pass over its tokens. Replacing the
     * control words one after the other cannot work: `\par` is also the
     * beginning of `\pard`, and an escaped `\\par` is no paragraph at all.
     */
    public static function toPlain(string $rtf): string {
        preg_match_all(self::TOKENS, $rtf, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        $out = '';
        $fallback = 1;          // \ucN: Ersatzzeichen hinter jedem \uN
        $skip = 0;              // davon noch zu überlesen
        $high = null;           // erste Hälfte eines Zeichens jenseits der BMP
        $silent = false;
        /** @var list<array{bool, int}> $stack */
        $stack = [];

        foreach ($tokens as $token) {
            if ($token['brace'] !== null) {
                $skip = 0;
                if ($token['brace'] === '{') {
                    $stack[] = [$silent, $fallback];
                } else {
                    [$silent, $fallback] = array_pop($stack) ?? [false, 1];
                }

                continue;
            }

            $word = $token['word'];
            if ($silent || $token['symbol'] === '*' || ($word !== null && in_array($word, self::DESTINATIONS, true))) {
                $silent = true;

                continue;
            }

            if ($word === 'uc') {
                $fallback = max(0, (int) $token['number']);

                continue;
            }
            if ($word === 'u' && $token['number'] !== null) {
                $code = ((int) $token['number'] + 0x10000) % 0x10000;
                if ($code >= 0xD800 && $code < 0xDC00) {
                    $high = $code;
                } elseif ($code >= 0xDC00 && $code < 0xE000) {
                    $out .= $high === null ? '?' : mb_chr(0x10000 + (($high - 0xD800) << 10) + ($code - 0xDC00), 'UTF-8');
                    $high = null;
                } else {
                    $out .= mb_chr($code, 'UTF-8');
                }
                $skip = $fallback;

                continue;
            }

            $text = match (true) {
                $word !== null => self::CHARACTERS[$word] ?? '',
                $token['hex'] !== null => mb_convert_encoding((string) hex2bin($token['hex']), 'UTF-8', 'Windows-1252'),
                $token['symbol'] !== null => match ($token['symbol']) {
                    '~' => ' ',
                    '_' => '-',
                    "\n", "\r" => "\n",
                    '\\', '{', '}' => $token['symbol'],
                    default => '',
                },
                default => (string) $token['text'],
            };
            if ($skip > 0 && $text !== '') {
                $length = mb_strlen($text);
                $text = mb_substr($text, $skip);
                $skip = max(0, $skip - $length);
            }
            $out .= $text;
        }

        // Einrückung des Quelltextes und Leerraum am Absatzende tragen nichts.
        return trim(preg_replace(['/[ \t]+/', '/ ?\n ?/'], [' ', "\n"], $out) ?? $out);
    }

    /** Plain text as an RTF document; characters outside Windows-1252 as `\uN`. */
    public static function fromPlain(string $text): string {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $out = '';
        foreach (mb_str_split($text) as $char) {
            $out .= match (true) {
                $char === "\n" => "\\par\r\n",
                $char === '\\', $char === '{', $char === '}' => '\\' . $char,
                $char === "\t" => '\\tab ',
                // Als „[end]" schlösse der Text sein eigenes Feld.
                $char === '[' => "\\'5b",
                $char < ' ' => ' ',
                default => GaebCharset::isEncodable($char, GaebFormat::Gaeb2000) ? $char : self::unicode($char),
            };
        }

        return '{\rtf1{\fonttbl{\f0\fswiss Arial ;}}' . "\r\n" . $out . "\\par}";
    }

    /** `\uN?` per UTF-16 unit, N signed as RTF wants it. */
    private static function unicode(string $char): string {
        $out = '';
        foreach (unpack('n*', mb_convert_encoding($char, 'UTF-16BE', 'UTF-8')) ?: [] as $unit) {
            $out .= '\\u' . ($unit > 0x7FFF ? $unit - 0x10000 : $unit) . '?';
        }

        return $out;
    }
}
