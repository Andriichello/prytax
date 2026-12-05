<?php

namespace PryTax\Console\Terminal;

/**
 * Class PlainOverview.
 *
 * The overview (`OverviewData`) as plain text, which `prytax:terminal` prints when it isn't on a terminal: the header,
 * then a row per year (its totals and its use of the income cap) and under it a row per quarter, newest first: period,
 * income, ЄП, ВЗ, ЄСВ owed, and the status in words. A tax not tracked in a period is a dash.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class PlainOverview
{
    /**
     * Get the lines of the table (the header line is the command's).
     *
     * @param array{profile: array<string, mixed>, years: list<array<string, mixed>>} $overview
     *
     * @return list<string>
     */
    public static function lines(array $overview): array
    {
        $text = TerminalText::of($overview['profile']);
        $rows = [];

        foreach ($overview['years'] as $year) {
            $rows[] = [
                (string) $year['year'],
                $text->money($year['income']),
                ...array_map(fn (?string $owed) => $text->money($owed), array_values($year['taxes'])),
                trans('terminal.cap', ['percent' => $year['cap']['percent']]),
            ];

            foreach ($year['quarters'] as $quarter) {
                $rows[] = [
                    '  ' . $text->quarter($quarter['quarter']),
                    $text->money($quarter['income']),
                    ...array_map(fn (?array $tax) => $text->money($tax['owed'] ?? null), array_values($quarter['taxes'])),
                    $text->status($quarter['status'], $quarter['due_at']),
                ];
            }
        }

        $headers = array_map(fn (string $column) => trans("terminal.columns.$column"), ['period', 'income', 'single_tax', 'military_levy', 'social_contribution', 'status']);

        return PlainTable::lines($headers, $rows, [1, 2, 3, 4]);
    }
}
