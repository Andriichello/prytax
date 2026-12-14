<?php

namespace PryTax\Console\Terminal;

/**
 * Class Frame.
 *
 * A whole screen of the full-screen app as lines: exactly `rows` lines of at most `cols` cells each, a header (the
 * title and, on the right where it fits beside it, when the data was loaded), a rule (with the tabs on it, once a ФОП
 * is open: each key and name, the one shown marked on the selection's background), the screen's body, and a footer of
 * keys, which drops the least needed keys where they don't fit (or lines of its own: a question, a message wrapped
 * onto a few lines, which the body gives up). Under the smallest size it is one centred line asking for a larger
 * window instead.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class Frame
{
    /**
     * The fewest columns the screens are drawn in.
     *
     * @var int
     */
    public const int MIN_COLS = 60;

    /**
     * The fewest rows the screens are drawn in.
     *
     * @var int
     */
    public const int MIN_ROWS = 15;

    /**
     * The lines of the frame around the body: the header, the rule and the footer.
     *
     * @var int
     */
    public const int CHROME = 3;

    /**
     * Determine if the terminal is too small for the screens.
     *
     * @param int $cols
     * @param int $rows
     *
     * @return bool
     */
    public static function isTooSmall(int $cols, int $rows): bool
    {
        return $cols < self::MIN_COLS || $rows < self::MIN_ROWS;
    }

    /**
     * Get the height of a body in a terminal of the rows.
     *
     * @param int $rows
     *
     * @return int
     */
    public static function bodyHeight(int $rows): int
    {
        return max(0, $rows - self::CHROME);
    }

    /**
     * Get the lines of a frame.
     *
     * @param int $cols
     * @param int $rows
     * @param string $title
     * @param string $aside The header's right side, such as when the data was loaded.
     * @param list<string> $body
     * @param list<array{0: string, 1: string, 2?: int}>|string $keys The footer's keys and what they do, each with its priority (the lowest goes first where they don't fit), or its lines as they are, joined by a newline.
     * @param Style $style
     * @param list<array{0: string, 1: string, 2: bool}> $tabs The tabs on the rule: each key, name and whether it is shown.
     *
     * @return list<string>
     */
    public static function lines(int $cols, int $rows, string $title, string $aside, array $body, array|string $keys, Style $style, array $tabs = []): array
    {
        if (self::isTooSmall($cols, $rows)) {
            return self::tooSmall($cols, $rows, $style);
        }

        $footer = is_string($keys) ? array_map(fn (string $line) => ' ' . $style->truncate($line, $cols - 2), explode("\n", $keys)) : [' ' . self::footer($keys, $cols - 2, $style)];
        $height = max(0, self::bodyHeight($rows) - count($footer) + 1);
        $body = array_slice($body, 0, $height);

        // The right side gives way before the title is cut
        if (Cells::width($title) + 1 + Cells::width($aside) > $cols - 2) {
            $aside = '';
        }

        return self::fit([
            ' ' . Cells::spread($style->accent('PryTax') . mb_substr($title, mb_strlen('PryTax')), $style->dim($aside), $cols - 2, $style->glyphs->ellipsis),
            $tabs === [] ? $style->rule($cols) : self::tabs($tabs, $cols, $style),
            ...$body,
            ...array_fill(0, $height - count($body), ''),
            ...$footer,
        ], $cols, $rows, $style);
    }

    /**
     * Get the rule with the tabs on it: `─ 1 Огляд ─ 2 Інвойси ───`, the tab shown in bold on the selection's
     * background (reverse video without colour), the others dim.
     *
     * @param list<array{0: string, 1: string, 2: bool}> $tabs
     * @param int $cols
     * @param Style $style
     *
     * @return string
     */
    public static function tabs(array $tabs, int $cols, Style $style): string
    {
        $line = $style->dim($style->glyphs->rule);

        foreach ($tabs as [$key, $name, $isShown]) {
            $label = " $key $name ";
            $line .= ($isShown ? $style->selected($style->bold($label)) : $style->dim($label)) . $style->dim($style->glyphs->rule);
        }

        return $line . $style->rule(max(0, $cols - Cells::width($line)));
    }

    /**
     * Get the lines of a terminal too small for the screens: a centred message asking for a larger window.
     *
     * @param int $cols
     * @param int $rows
     * @param Style $style
     *
     * @return list<string>
     */
    public static function tooSmall(int $cols, int $rows, Style $style): array
    {
        $message = trans('terminal.app.too_small', ['min_cols' => self::MIN_COLS, 'min_rows' => self::MIN_ROWS, 'cols' => $cols, 'rows' => $rows]);
        $lines = array_fill(0, max(0, $rows), '');
        $wrapped = self::wrap($message, $cols);
        $top = max(0, intdiv($rows - count($wrapped), 2));

        foreach ($wrapped as $index => $line) {
            if ($top + $index < $rows) {
                $lines[$top + $index] = Cells::center($line, $cols, $style->glyphs->ellipsis);
            }
        }

        return self::fit($lines, $cols, $rows, $style);
    }

    /**
     * Wrap the text by words into lines of at most the width (a word wider than it is cut later).
     *
     * @param string $text
     * @param int $width
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $lines = [''];

        foreach (explode(' ', $text) as $word) {
            $last = array_key_last($lines);
            $joined = $lines[$last] === '' ? $word : $lines[$last] . ' ' . $word;

            if ($lines[$last] !== '' && mb_strwidth($joined) > $width) {
                $lines[] = $word;
            } else {
                $lines[$last] = $joined;
            }
        }

        return $lines;
    }

    /**
     * Get the footer: the keys, which fit in the width, in their order, each key in bold and what it does dim.
     *
     * @param list<array{0: string, 1: string, 2?: int}> $keys
     * @param int $width
     * @param Style $style
     *
     * @return string
     */
    public static function footer(array $keys, int $width, Style $style): string
    {
        $shown = $keys;
        $measure = fn (array $keys) => Cells::width(implode('  ', array_map(fn (array $key) => "$key[0] $key[1]", $keys)));

        while (count($shown) > 1 && $measure($shown) > $width) {
            $priorities = array_map(fn (array $key) => $key[2] ?? 0, $shown);
            $lowest = array_search(min($priorities), $priorities, true);
            unset($shown[$lowest]);
            $shown = array_values($shown);
        }

        return $style->truncate(implode('  ', array_map(fn (array $key) => $style->bold($key[0]) . ' ' . $style->dim($key[1]), $shown)), $width);
    }

    /**
     * Make the lines exactly `rows` lines of at most `cols` cells, in ASCII and Cyrillic letters alone in ASCII.
     *
     * @param list<string> $lines
     * @param int $cols
     * @param int $rows
     * @param Style $style
     *
     * @return list<string>
     */
    public static function fit(array $lines, int $cols, int $rows, Style $style): array
    {
        $lines = array_slice(array_values($lines), 0, max(0, $rows));

        while (count($lines) < $rows) {
            $lines[] = '';
        }

        return array_map(
            fn (string $line) => $style->truncate($style->glyphs->ascii ? Glyphs::asciiOf($line) : $line, $cols),
            $lines,
        );
    }
}
