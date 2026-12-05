<?php

namespace PryTax\Console\Terminal;

use PryTax\Helpers\Decimal;

/**
 * Class Chart.
 *
 * A column chart in the terminal's cells: a bar per value, scaled to the highest one shown, its top drawn in eighths
 * of a cell (`▁▂▃▄▅▆▇█`, or whole `#` cells in ASCII), the selected bars in the accent and the others dim, a row of
 * labels under the bars and a row of their groups (a quarter's year) under those. Without colour a row of marks under
 * the bars shows which are selected. When the bars don't fit, it shows the latest ones, or those from the first
 * selected one, when it is older. The scale is drawing only: no figure is computed from it.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class Chart
{
    /**
     * Get the lines of the chart: `height` lines of bars, a line of marks without colour, a line of labels, and a line
     * of groups when any bar has one.
     *
     * @param list<array{value: string, label: string, group?: string|null, selected: bool}> $bars Oldest first.
     * @param int $width
     * @param int $height
     * @param Style $style
     * @param int $barWidth
     *
     * @return list<string>
     */
    public static function lines(array $bars, int $width, int $height, Style $style, int $barWidth = 2): array
    {
        $fits = max(1, intdiv($width + 1, $barWidth + 1));
        $bars = self::window($bars, $fits);
        $max = 0.0;

        foreach ($bars as $bar) {
            $max = max($max, (float) (string) Decimal::of($bar['value']));
        }

        $levels = array_map(fn (array $bar) => $max <= 0.0 ? 0 : (int) round(max(0.0, (float) (string) Decimal::of($bar['value'])) / $max * $height * 8), $bars);
        $lines = [];

        for ($row = $height - 1; $row >= 0; $row--) {
            $cells = [];

            foreach ($bars as $index => $bar) {
                $eighths = max(0, min(8, $levels[$index] - $row * 8));
                $glyph = str_repeat($style->glyphs->eighths[$eighths], $barWidth);
                $cells[] = $eighths === 0 ? $glyph : ($bar['selected'] ? $style->color($glyph, 'accent') : $style->dim($glyph));
            }

            $lines[] = implode(' ', $cells);
        }

        if (!$style->theme->hasColor()) {
            $lines[] = implode(' ', array_map(fn (array $bar) => str_repeat($bar['selected'] ? $style->glyphs->mark : ' ', $barWidth), $bars));
        }

        $lines[] = $style->dim(rtrim(implode(' ', array_map(fn (array $bar) => Cells::pad($bar['label'], $barWidth, false, ''), $bars))));

        if (array_any($bars, fn (array $bar) => ($bar['group'] ?? null) !== null)) {
            $lines[] = $style->dim(self::groups($bars, $barWidth, $width));
        }

        return array_map(fn (string $line) => rtrim($line), $lines);
    }

    /**
     * Get the bars, which fit: the latest ones, or those from the first selected one, when it is older.
     *
     * @param list<array{value: string, label: string, group?: string|null, selected: bool}> $bars
     * @param int $fits
     *
     * @return list<array{value: string, label: string, group?: string|null, selected: bool}>
     */
    protected static function window(array $bars, int $fits): array
    {
        if (count($bars) <= $fits) {
            return $bars;
        }

        $selected = array_keys(array_filter($bars, fn (array $bar) => $bar['selected']));
        $start = count($bars) - $fits;

        if ($selected !== [] && min($selected) < $start) {
            $start = min($selected);
        }

        return array_slice($bars, $start, $fits);
    }

    /**
     * Get the line of the groups: each written under its first bar, shortened to its last two characters where its
     * bars are narrower than it.
     *
     * @param list<array{value: string, label: string, group?: string|null, selected: bool}> $bars
     * @param int $barWidth
     * @param int $width
     *
     * @return string
     */
    protected static function groups(array $bars, int $barWidth, int $width): string
    {
        $line = '';
        $spans = [];

        foreach ($bars as $index => $bar) {
            $group = $bar['group'] ?? null;

            if ($group !== null && ($spans === [] || $spans[array_key_last($spans)][0] !== $group)) {
                $spans[] = [$group, $index, 0];
            }

            if ($group !== null) {
                $spans[array_key_last($spans)][2]++;
            }
        }

        foreach ($spans as [$group, $first, $count]) {
            $at = $first * ($barWidth + 1);
            $room = $count * ($barWidth + 1) - 1;
            // A group too wide for its bars is written by its last two characters: `25` for 2025
            $text = mb_strwidth($group) <= $room ? $group : mb_substr($group, -2);

            if ($at >= mb_strwidth($line)) {
                $line = Cells::pad($line, $at) . $text . ' ';
            }
        }

        return Cells::truncate(rtrim($line), $width, '');
    }
}
