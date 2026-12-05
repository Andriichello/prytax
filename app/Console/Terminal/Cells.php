<?php

namespace PryTax\Console\Terminal;

/**
 * Class Cells.
 *
 * Text measured in the terminal's cells, not in bytes or characters: the width of a line is its `mb_strwidth` without
 * its escape codes (so Cyrillic, `—` and the narrow no-break space U+202F, which the money format groups digits with,
 * are one cell each), and lines are padded and truncated by that width, keeping their escape codes, with an ellipsis
 * where text is cut.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class Cells
{
    /**
     * An escape code: a CSI sequence (colours, cursor) or an OSC one.
     *
     * @var string
     */
    protected const string ESCAPE = '/\e\[[0-9;?]*[ -\/]*[@-~]|\e\][^\a\e]*(?:\a|\e\\\\)/';

    /**
     * Get the text without its escape codes.
     *
     * @param string $text
     *
     * @return string
     */
    public static function strip(string $text): string
    {
        return (string) preg_replace(self::ESCAPE, '', $text);
    }

    /**
     * Get the width of the text in cells.
     *
     * @param string $text
     *
     * @return int
     */
    public static function width(string $text): int
    {
        return mb_strwidth(self::strip($text));
    }

    /**
     * Cut the text to the width, ending it with the ellipsis where it is cut, and keeping its escape codes.
     *
     * @param string $text
     * @param int $width
     * @param string $ellipsis
     *
     * @return string
     */
    public static function truncate(string $text, int $width, string $ellipsis = '…'): string
    {
        if ($width <= 0) {
            return '';
        }

        if (self::width($text) <= $width) {
            return $text;
        }

        $room = max(0, $width - mb_strwidth($ellipsis));
        $ellipsis = mb_strwidth($ellipsis) > $width ? '' : $ellipsis;
        $result = '';
        $used = 0;
        $styled = false;

        foreach (self::tokens($text) as [$token, $isEscape]) {
            if ($isEscape) {
                $result .= $token;
                $styled = true;

                continue;
            }

            $cell = mb_strwidth($token);

            if ($used + $cell > $room) {
                break;
            }

            $result .= $token;
            $used += $cell;
        }

        return $result . $ellipsis . ($styled ? "\e[0m" : '');
    }

    /**
     * Pad the text with spaces to the width (cutting it when it is wider), on the right or, aligned right, on the left.
     *
     * @param string $text
     * @param int $width
     * @param bool $alignRight
     * @param string $ellipsis
     *
     * @return string
     */
    public static function pad(string $text, int $width, bool $alignRight = false, string $ellipsis = '…'): string
    {
        $text = self::truncate($text, $width, $ellipsis);
        $spaces = str_repeat(' ', max(0, $width - self::width($text)));

        return $alignRight ? $spaces . $text : $text . $spaces;
    }

    /**
     * Put two texts on a line of the width: the first on the left, the second on the right, the first cut to leave
     * the second room.
     *
     * @param string $left
     * @param string $right
     * @param int $width
     * @param string $ellipsis
     *
     * @return string
     */
    public static function spread(string $left, string $right, int $width, string $ellipsis = '…'): string
    {
        $rightWidth = self::width($right);

        if ($rightWidth + 1 > $width) {
            return self::pad($left, $width, false, $ellipsis);
        }

        return self::pad($left, $width - $rightWidth - 1, false, $ellipsis) . ' ' . $right;
    }

    /**
     * Center the text in the width.
     *
     * @param string $text
     * @param int $width
     * @param string $ellipsis
     *
     * @return string
     */
    public static function center(string $text, int $width, string $ellipsis = '…'): string
    {
        $text = self::truncate($text, $width, $ellipsis);

        return str_repeat(' ', intdiv(max(0, $width - self::width($text)), 2)) . $text;
    }

    /**
     * Split the text into its characters and escape codes.
     *
     * @param string $text
     *
     * @return list<array{0: string, 1: bool}> Each token, and whether it is an escape code.
     */
    protected static function tokens(string $text): array
    {
        $tokens = [];

        foreach (preg_split('/(' . trim(self::ESCAPE, '/') . ')/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if ($part[0] === "\e") {
                $tokens[] = [$part, true];

                continue;
            }

            foreach (mb_str_split($part) as $character) {
                $tokens[] = [$character, false];
            }
        }

        return $tokens;
    }
}
