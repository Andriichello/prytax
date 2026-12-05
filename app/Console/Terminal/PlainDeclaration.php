<?php

namespace PryTax\Console\Terminal;

use PryTax\Helpers\Decimal;

/**
 * Class PlainDeclaration.
 *
 * A quarter's declaration (`QuarterData`) as plain text, which `prytax:declaration` prints: the period with its dates
 * and the declaration's status; the readings as the form has them (income, ЄП, ВЗ by since 1 January, previously
 * declared, this quarter); ЄСВ; the income cap; what is left to pay; the deadlines; the quarter's status; and what was
 * received per currency.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class PlainDeclaration
{
    /**
     * Get the lines of the declaration (the header line is the command's).
     *
     * @param array<string, mixed> $quarter
     *
     * @return list<string>
     */
    public static function lines(array $quarter): array
    {
        $text = TerminalText::of($quarter['profile']);
        $declaration = $quarter['declaration'];
        $reading = fn (string $label, array $row) => [$label, $text->money($row['ytd']), $text->money($row['previous']), $text->money($row['quarter'])];

        $title = trans('terminal.declaration.title', ['quarter' => $text->quarter($quarter['quarter'], $quarter['year'])])
            . ($quarter['is_annual'] ? ' (' . trans('terminal.declaration.annual') . ')' : '')
            . ' · ' . $text->date($quarter['start']) . ' – ' . $text->date($quarter['end'])
            . ' · ' . trans('terminal.declaration.status.' . $declaration['status']);

        $table = PlainTable::lines(
            array_map(fn (string $column) => trans("terminal.declaration.columns.$column"), ['row', 'ytd', 'previous', 'quarter']),
            [
                $reading(trans('terminal.declaration.income'), $declaration['income']),
                $reading(trans('terminal.declaration.single_tax', ['rate' => $text->percent($declaration['single_tax']['rate'])]), $declaration['single_tax']),
                $reading(trans('terminal.declaration.military_levy', ['rate' => $text->percent($declaration['military_levy']['rate'])]), $declaration['military_levy']),
            ],
            [1, 2, 3],
        );

        $cap = $quarter['income_cap'];
        $capLine = trans('terminal.declaration.cap', ['ytd' => $text->money($cap['ytd_income']), 'cap' => $text->money($cap['income_cap']), 'percent' => $cap['percent']]);

        if (Decimal::of($cap['excess'])->isPositive()) {
            $capLine .= ', ' . trans('terminal.declaration.excess', ['excess' => $text->money($cap['excess']), 'tax' => $text->money($cap['excess_tax'])]);
        }

        $remaining = array_map(fn (array $tax) => $text->money($tax['to_pay']), $quarter['remaining']);

        return array_values(array_filter([
            $title,
            '',
            ...$table,
            '',
            trans('terminal.declaration.esv', [
                'quarter' => $text->money($quarter['esv']['quarter']),
                'months' => $quarter['esv']['months'],
                'monthly' => $text->money($quarter['esv']['monthly']),
                'ytd' => $text->money($quarter['esv']['ytd']),
            ]),
            $capLine,
            trans('terminal.declaration.to_pay', ['total' => $text->money($quarter['to_pay'])]) . ' (' . trans('terminal.declaration.to_pay_each', $remaining) . ')',
            trans('terminal.declaration.due', array_map(fn (string $date) => $text->date($date), $quarter['due'])),
            trans('terminal.declaration.state', ['status' => $text->status($quarter['status'], $quarter['due_at'])]),
            trans('terminal.declaration.received', ['amounts' => $text->amounts($quarter['received'])]),
            $quarter['is_tracked'] ? null : trans('terminal.declaration.not_tracked'),
        ], fn (?string $line) => $line !== null));
    }
}
