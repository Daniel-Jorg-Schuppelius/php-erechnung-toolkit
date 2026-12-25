<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GaebCharset.php
 * License      : AGPL-3.0-or-later
 * License Uri  : https://www.gnu.org/licenses/agpl-3.0.html
 */

declare(strict_types=1);

namespace ERechnungToolkit\Helper\Gaeb;

use ERechnungToolkit\Enums\GaebFormat;

/**
 * Code pages of the GAEB families that predate UTF-8: the DOS code page 850 for
 * the fixed grids (GAEB 90, DA11), Windows-1252 for GAEB 2000, whose files name
 * it `[Zeichensatz]ANSI`.
 *
 * Both are single byte. A UTF-8 umlaut takes two, which moves every column
 * behind it - so the text is reduced to the code page before a record is built,
 * and one character stays one byte.
 */
final class GaebCharset {
    private const DOS = 'CP850';

    private const ANSI = 'Windows-1252';

    /** Characters with an obvious counterpart; anything else becomes a question mark. */
    private const REPLACEMENTS = [
        "\u{2010}" => '-',
        "\u{2011}" => '-',
        "\u{2012}" => '-',
        "\u{2013}" => '-',
        "\u{2014}" => '-',
        "\u{2212}" => '-',
        "\u{2018}" => "'",
        "\u{2019}" => "'",
        "\u{201A}" => "'",
        "\u{201C}" => '"',
        "\u{201D}" => '"',
        "\u{201E}" => '"',
        "\u{2022}" => '-',
        "\u{2026}" => '...',
        "\u{20AC}" => 'EUR',
        "\u{202F}" => ' ',
        "\u{2009}" => ' ',
        "\u{00AD}" => '',
        "\u{200B}" => '',
        "\u{FEFF}" => '',
    ];

    /** Code page of a family, null where the file is UTF-8. */
    public static function codepage(GaebFormat $format): ?string {
        return match ($format) {
            GaebFormat::Gaeb90, GaebFormat::Da11 => self::DOS,
            GaebFormat::Gaeb2000 => self::ANSI,
            default => null,
        };
    }

    /**
     * One field as the family can carry it, still UTF-8: line breaks and other
     * control characters become blanks, characters outside the code page their
     * counterpart or a question mark.
     *
     * @param int $replaced counts the characters that became a question mark
     */
    public static function fit(string $text, GaebFormat $format, int &$replaced): string {
        $text = preg_replace('/\r\n|[\x00-\x1F\x7F]/', ' ', $text) ?? $text;
        if (self::isEncodable($text, $format)) {
            return $text;
        }

        $out = '';
        foreach (mb_str_split($text) as $char) {
            if (self::isEncodable($char, $format)) {
                $out .= $char;
            } elseif (isset(self::REPLACEMENTS[$char])) {
                $out .= self::REPLACEMENTS[$char];
            } else {
                $out .= '?';
                $replaced++;
            }
        }

        return $out;
    }

    /** Does the code page of the family hold this text? */
    public static function isEncodable(string $text, GaebFormat $format): bool {
        $codepage = self::codepage($format);

        return $codepage === null
            || mb_convert_encoding(mb_convert_encoding($text, $codepage, 'UTF-8'), 'UTF-8', $codepage) === $text;
    }

    /** The finished document in the code page of its family. */
    public static function encode(string $content, GaebFormat $format): string {
        $codepage = self::codepage($format);

        return $codepage === null ? $content : mb_convert_encoding($content, $codepage, 'UTF-8');
    }

    /** File content as UTF-8. */
    public static function decode(string $raw, GaebFormat $format): string {
        $codepage = self::codepage($format);
        $text = $codepage === null ? $raw : mb_convert_encoding($raw, 'UTF-8', $codepage);

        return $text === false ? $raw : $text;
    }
}
