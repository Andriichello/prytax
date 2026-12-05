<?php

namespace PryTax\Console\Terminal;

/**
 * Class Glyphs.
 *
 * The characters the full-screen app draws with: box drawing, block eighths for the chart, `›` for the cursor and `●`
 * for a status; or, with `--ascii` (or `PRYTAX_TERMINAL_ASCII=1`), plain ASCII for a terminal or a font without them:
 * `#` bars, `>` cursor, `*` dots, `...`. Every glyph is one cell wide.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class Glyphs
{
    /**
     * Glyphs constructor.
     *
     * @param bool $ascii
     * @param string $cursor The selected row's marker.
     * @param string $range The marker of the other rows of a range.
     * @param string $dot A status's dot.
     * @param string $ellipsis Where text is cut.
     * @param string $rule A horizontal line's piece.
     * @param string $separator A vertical line between the table and the panel.
     * @param list<string> $eighths A bar's top, by eighths of a cell: none to full.
     * @param string $filled A filled cell of the cap's bar.
     * @param string $empty An empty cell of the cap's bar.
     * @param string $mark The marker under a selected bar of the chart.
     * @param string $up
     * @param string $down
     * @param string $left
     * @param string $right
     */
    public function __construct(
        public readonly bool $ascii,
        public readonly string $cursor,
        public readonly string $range,
        public readonly string $dot,
        public readonly string $ellipsis,
        public readonly string $rule,
        public readonly string $separator,
        public readonly array $eighths,
        public readonly string $filled,
        public readonly string $empty,
        public readonly string $mark,
        public readonly string $up,
        public readonly string $down,
        public readonly string $left,
        public readonly string $right,
    ) {}

    /**
     * Get the glyphs: Unicode, or ASCII.
     *
     * @param bool $ascii
     *
     * @return self
     */
    public static function of(bool $ascii): self
    {
        return $ascii
            ? new self(true, '>', '|', '*', '...', '-', '|', [' ', ' ', ' ', ' ', '#', '#', '#', '#', '#'], '#', '.', '^', 'up', 'down', 'left', 'right')
            : new self(false, '›', '│', '●', '…', '─', '│', [' ', '▁', '▂', '▃', '▄', '▅', '▆', '▇', '█'], '█', '░', '▔', '↑', '↓', '←', '→');
    }

    /**
     * Determine if the app draws in ASCII: `--ascii`, or `PRYTAX_TERMINAL_ASCII` set to a true value.
     *
     * @param bool $option
     * @param array<string, string|false> $env
     *
     * @return bool
     */
    public static function asciiFor(bool $option, array $env): bool
    {
        $value = strtolower(trim((string) ($env['PRYTAX_TERMINAL_ASCII'] ?? '')));

        return $option || in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
