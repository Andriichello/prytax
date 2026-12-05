<?php

namespace PryTax\Console\Terminal;

/**
 * Class PlainTable.
 *
 * A table as plain text, for piped output: columns aligned by display width (`mb_strwidth`, so Cyrillic lines up),
 * two spaces between them, the chosen ones aligned right, no borders and no escape codes.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class PlainTable
{
    /**
     * Get the lines of the table, its headers first.
     *
     * @param list<string> $headers
     * @param list<list<string>> $rows
     * @param list<int> $right The indexes of the columns aligned right.
     *
     * @return list<string>
     */
    public static function lines(array $headers, array $rows, array $right = []): array
    {
        $all = [$headers, ...$rows];
        $widths = [];

        foreach ($all as $row) {
            foreach (array_values($row) as $index => $cell) {
                $widths[$index] = max($widths[$index] ?? 0, mb_strwidth($cell));
            }
        }

        return array_map(function (array $row) use ($widths, $right) {
            $cells = [];

            foreach ($widths as $index => $width) {
                $cell = (string) ($row[$index] ?? '');
                $pad = str_repeat(' ', $width - mb_strwidth($cell));
                $cells[] = in_array($index, $right, true) ? $pad . $cell : $cell . $pad;
            }

            return rtrim(implode('  ', $cells));
        }, $all);
    }
}
