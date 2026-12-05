<?php

namespace PryTax\Console\Terminal;

use PryTax\Helpers\Decimal;

/**
 * Class QuarterScreen.
 *
 * The body of a quarter (or of a range of quarters): a line of the period, the status, what is left to pay and its
 * dates; the declaration as the form has it (rows income, ЄП, ВЗ; columns since 1 January, previously declared, this
 * quarter, the last in bold), the last quarter's for a range; ЄСВ, the income cap, what is left to pay and the
 * deadlines; then the receipts (and refunds) behind it, oldest first (a range's under each quarter's name), scrolled
 * by the app, with which of them are in view.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class QuarterScreen
{
    /**
     * The first receipt's line shown, after the body is drawn (kept in range).
     *
     * @var int
     */
    public int $offset;

    /**
     * The number of the receipts' lines, which fit, after the body is drawn: what a page scrolls.
     *
     * @var int
     */
    public int $page = 1;

    /**
     * The text of the ФОП.
     *
     * @var TerminalText
     */
    protected TerminalText $text;

    /**
     * QuarterScreen constructor.
     *
     * @param list<array<string, mixed>> $quarters The quarters (`QuarterData`), oldest first; the declaration is the last one's.
     * @param int $offset The first receipt's line shown before.
     * @param Style $style
     */
    public function __construct(protected array $quarters, int $offset, protected Style $style)
    {
        $this->offset = $offset;
        $this->text = TerminalText::of($quarters[0]['profile']);
    }

    /**
     * Get the lines of the body.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    public function lines(int $width, int $height): array
    {
        $quarter = $this->quarters[array_key_last($this->quarters)];
        $top = [
            ...$this->heading($quarter),
            '',
            ...$this->declaration($quarter, $width),
            '',
        ];
        [$header, $receipts] = $this->receipts($width);
        $this->page = max(1, $height - count($top) - 2);
        $this->offset = max(0, min($this->offset, count($receipts) - $this->page));
        $shown = array_slice($receipts, $this->offset, $this->page);
        $position = count($receipts) > $this->page
            ? trans('terminal.app.quarter.receipts') . ' ' . ($this->offset + 1) . '–' . ($this->offset + count($shown)) . ' / ' . count($receipts)
            : trans('terminal.app.quarter.receipts');

        return array_map(fn (string $line) => $this->style->truncate($line, $width), [
            ...$top,
            $this->style->bold($position),
            $header,
            ...$shown,
        ]);
    }

    /**
     * Get the heading: the period, the status, what is left to pay and its dates; and for a range, its span.
     *
     * @param array<string, mixed> $quarter
     *
     * @return list<string>
     */
    protected function heading(array $quarter): array
    {
        $lines = [
            $this->style->bold($this->text->quarter($quarter['quarter'], $quarter['year']))
            . ' · ' . $this->style->dot($quarter['status']) . ' ' . $this->text->status($quarter['status'], $quarter['due_at'])
            . ' · ' . trans('terminal.app.quarter.left_to_pay', ['amount' => $this->text->money($quarter['to_pay'])])
            . $this->style->dim(' · ' . $this->text->date($quarter['start']) . ' – ' . $this->text->date($quarter['end'])),
        ];

        if (count($this->quarters) > 1) {
            $first = $this->quarters[0];
            $lines[] = $this->style->dim(trans('terminal.app.quarter.range', [
                'from' => $this->text->quarter($first['quarter'], $first['year']),
                'to' => $this->text->quarter($quarter['quarter'], $quarter['year']),
                'quarter' => $this->text->quarter($quarter['quarter'], $quarter['year']),
            ]));
        }

        return $lines;
    }

    /**
     * Get the declaration's block: its title, its readings as the form has them, ЄСВ, the cap, what is left to pay
     * and the deadlines.
     *
     * @param array<string, mixed> $quarter
     * @param int $width
     *
     * @return list<string>
     */
    protected function declaration(array $quarter, int $width): array
    {
        $declaration = $quarter['declaration'];
        $title = trans('terminal.declaration.title', ['quarter' => $this->text->quarter($quarter['quarter'], $quarter['year'])])
            . ($quarter['is_annual'] ? ' (' . trans('terminal.declaration.annual') . ')' : '');
        $rows = [
            [trans('terminal.declaration.income'), $declaration['income']],
            [trans('terminal.declaration.single_tax', ['rate' => $this->text->percent($declaration['single_tax']['rate'])]), $declaration['single_tax']],
            [trans('terminal.declaration.military_levy', ['rate' => $this->text->percent($declaration['military_levy']['rate'])]), $declaration['military_levy']],
        ];
        $headers = array_map(fn (string $column) => trans("terminal.declaration.columns.$column"), ['row', 'ytd', 'previous', 'quarter']);
        $cells = array_map(fn (array $row) => [$row[0], $this->text->money($row[1]['ytd']), $this->text->money($row[1]['previous']), $this->text->money($row[1]['quarter'])], $rows);
        $widths = [];

        foreach ([$headers, ...$cells] as $row) {
            foreach ($row as $index => $cell) {
                $widths[$index] = max($widths[$index] ?? 0, Cells::width($cell));
            }
        }

        $line = fn (array $row, bool $isHeader) => $this->style->pad($row[0], $widths[0])
            . '  ' . $this->style->pad($row[1], $widths[1], true)
            . '  ' . $this->style->pad($row[2], $widths[2], true)
            . '  ' . ($isHeader ? $this->style->pad($row[3], $widths[3], true) : $this->style->bold($this->style->pad($row[3], $widths[3], true)));
        $cap = $quarter['income_cap'];
        $capLine = trans('terminal.declaration.cap', ['ytd' => $this->text->money($cap['ytd_income']), 'cap' => $this->text->money($cap['income_cap']), 'percent' => $cap['percent']]);

        if (Decimal::of($cap['excess'])->isPositive()) {
            $capLine .= ', ' . $this->style->color(trans('terminal.declaration.excess', ['excess' => $this->text->money($cap['excess']), 'tax' => $this->text->money($cap['excess_tax'])]), 'danger');
        }

        $remaining = array_map(fn (array $tax) => $this->text->money($tax['to_pay']), $quarter['remaining']);

        return array_values(array_filter([
            $this->style->bold($title) . $this->style->dim(' · ' . trans('terminal.declaration.status.' . $declaration['status'])),
            $this->style->dim($line($headers, true)),
            ...array_map(fn (array $row) => $line($row, false), $cells),
            '',
            trans('terminal.declaration.esv', [
                'quarter' => $this->text->money($quarter['esv']['quarter']),
                'months' => $quarter['esv']['months'],
                'monthly' => $this->text->money($quarter['esv']['monthly']),
                'ytd' => $this->text->money($quarter['esv']['ytd']),
            ]),
            $capLine,
            trans('terminal.declaration.to_pay', ['total' => $this->text->money($quarter['to_pay'])]) . $this->style->dim(' (' . trans('terminal.declaration.to_pay_each', $remaining) . ')'),
            trans('terminal.declaration.due', array_map(fn (string $date) => $this->text->date($date), $quarter['due'])),
            $quarter['is_tracked'] ? null : $this->style->dim(trans('terminal.declaration.not_tracked')),
        ], fn (?string $line) => $line !== null));
    }

    /**
     * Get the receipts' header and lines: a line per receipt (a range's under each quarter's name).
     *
     * @param int $width
     *
     * @return array{0: string, 1: list<string>}
     */
    protected function receipts(int $width): array
    {
        $headers = array_map(fn (string $column) => trans("terminal.app.quarter.columns.$column"), ['date', 'amount', 'currency', 'rate', 'uah', 'client']);
        $groups = [];

        foreach ($this->quarters as $quarter) {
            $groups[] = [
                'name' => $this->text->quarter($quarter['quarter'], $quarter['year']),
                'rows' => array_map(fn (array $receipt) => [
                    $this->text->date($receipt['date']),
                    $this->text->money($receipt['amount']),
                    $receipt['currency'],
                    $receipt['nbu_rate'],
                    $this->text->money($receipt['uah_amount']),
                    trim(($receipt['client'] ?? $receipt['description'] ?? '') . ($receipt['kind'] === 'refund' ? ' (' . trans('terminal.app.quarter.refund') . ')' : '')),
                ], $quarter['receipts']),
            ];
        }

        $all = array_merge([$headers], ...array_column($groups, 'rows'));

        if (count($all) === 1) {
            return [$this->style->dim(trans('terminal.app.quarter.no_receipts')), []];
        }

        $widths = array_fill(0, 5, 0);

        foreach ($all as $row) {
            foreach (array_slice($row, 0, 5) as $index => $cell) {
                $widths[$index] = max($widths[$index], Cells::width($cell));
            }
        }

        $line = function (array $row) use ($widths, $width): string {
            $text = $this->style->pad($row[0], $widths[0])
                . '  ' . $this->style->pad($row[1], $widths[1], true)
                . '  ' . $this->style->pad($row[2], $widths[2])
                . '  ' . $this->style->pad($row[3], $widths[3], true)
                . '  ' . $this->style->pad($row[4], $widths[4], true)
                . '  ';

            return $text . $this->style->truncate($row[5], max(0, $width - Cells::width($text)));
        };

        $lines = [];

        foreach ($groups as $group) {
            if (count($this->quarters) > 1) {
                $lines[] = $this->style->dim($group['name']);
            }

            foreach ($group['rows'] as $row) {
                $lines[] = $line($row);
            }
        }

        return [$this->style->dim($line($headers)), $lines];
    }
}
