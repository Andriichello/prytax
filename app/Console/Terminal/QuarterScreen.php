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
     * The fewest receipts' lines shown under the fixed declaration: with less room the whole body scrolls as one.
     *
     * @var int
     */
    public const int MIN_RECEIPTS = 5;

    /**
     * The narrowest the «from whom» column is made before a column of numbers is given up for it (it is never
     * narrower than its heading).
     *
     * @var int
     */
    public const int CLIENT_WIDTH = 12;

    /**
     * Get the lines of the body: the declaration fixed and the receipts scrolled under it, or, where fewer than
     * `MIN_RECEIPTS` of them would be in view, the whole body scrolled as one (without the blank lines between its
     * blocks) above a line saying which receipts are in view and whether it goes on below the window.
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
            ...$this->heading($quarter, $width),
            '',
            ...$this->declaration($quarter, $width),
            '',
        ];
        [$header, $receipts, $numbers] = $this->receipts($width);
        $total = count(array_filter($numbers, fn (?int $number) => $number !== null));
        $title = trans('terminal.app.quarter.receipts');

        if ($height - count($top) - 2 >= min(self::MIN_RECEIPTS, max(1, count($receipts)))) {
            $this->page = max(1, $height - count($top) - 2);
            $this->offset = max(0, min($this->offset, count($receipts) - $this->page));
            $shown = array_slice($receipts, $this->offset, $this->page);
            $position = count($receipts) > $this->page
                ? $this->position(array_slice($numbers, $this->offset, $this->page), $total)
                : $title;

            return $this->fit([...$top, $this->style->bold($position), $header, ...$shown], $width);
        }

        // Scrolled as one, the body leaves out the blank lines between its blocks, so more of it is in view
        $top = array_values(array_filter($top, fn (string $line) => $line !== ''));
        $body = [...$top, $this->style->bold($title), $header, ...$receipts];
        $this->page = max(1, $height - 1);
        $this->offset = max(0, min($this->offset, count($body) - $this->page));
        $inView = array_slice([...array_fill(0, count($top) + 2, null), ...$numbers], $this->offset, $this->page);
        $below = $this->offset + $this->page < count($body);

        return $this->fit([
            ...array_slice($body, $this->offset, $this->page),
            $this->style->bold($this->bottom($inView, $total, $below)),
        ], $width);
    }

    /**
     * Get the last line of the body scrolled as one: which receipts are in view, and whether it goes on below the
     * window (how many receipts there are, when none is in view yet); empty when neither.
     *
     * @param list<int|null> $numbers The number of each receipt's line in view (null for the other lines).
     * @param int $total
     * @param bool $below Whether any line is below the window.
     *
     * @return string
     */
    protected function bottom(array $numbers, int $total, bool $below): string
    {
        if (array_filter($numbers, fn (?int $number) => $number !== null) !== []) {
            $position = $this->position($numbers, $total);

            return $below ? trans('terminal.app.quarter.in_view_below', ['position' => $position]) : $position;
        }

        if (!$below) {
            return '';
        }

        return $total > 0 ? trans('terminal.app.quarter.below', ['count' => $total]) : trans('terminal.app.quarter.more_below');
    }

    /**
     * Get which receipts are in view, as `Надходження 1–5 / 10` (or `Надходження 1 / 10` for one).
     *
     * @param list<int|null> $numbers The number of each receipt's line in view (null for the other lines).
     * @param int $total
     *
     * @return string
     */
    protected function position(array $numbers, int $total): string
    {
        $numbers = array_values(array_filter($numbers, fn (?int $number) => $number !== null));

        $last = $numbers[array_key_last($numbers)];

        return trans('terminal.app.quarter.receipts') . ' ' . ($last === $numbers[0] ? $last : $numbers[0] . '–' . $last) . ' / ' . $total;
    }

    /**
     * Cut the lines to the width (only what is already narrower: a name in its column has been shortened before).
     *
     * @param list<string> $lines
     * @param int $width
     *
     * @return list<string>
     */
    protected function fit(array $lines, int $width): array
    {
        return array_map(fn (string $line) => $this->style->truncate($line, $width), $lines);
    }

    /**
     * Get the heading: the period, the status, what is left to pay and its dates; and for a range, its span; wrapped
     * between its parts where the width is short.
     *
     * @param array<string, mixed> $quarter
     * @param int $width
     *
     * @return list<string>
     */
    protected function heading(array $quarter, int $width): array
    {
        $lines = $this->style->flow([
            [self::unbroken($this->text->quarter($quarter['quarter'], $quarter['year'])), 'bold'],
            [' · '],
            [$this->style->glyphs->dot, Style::STATUS_ROLES[$quarter['status']] ?? null],
            [' ' . $this->text->status($quarter['status'], $quarter['due_at']) . ' · '],
            [trans('terminal.app.quarter.left_to_pay', ['amount' => $this->text->money($quarter['to_pay'])])],
            [' · ' . self::unbroken($this->text->date($quarter['start']) . ' – ' . $this->text->date($quarter['end'])), 'dim'],
        ], $width);

        if (count($this->quarters) > 1) {
            $first = $this->quarters[0];
            $lines = [...$lines, ...$this->style->flow([[trans('terminal.app.quarter.range', [
                'from' => self::unbroken($this->text->quarter($first['quarter'], $first['year'])),
                'to' => self::unbroken($this->text->quarter($quarter['quarter'], $quarter['year'])),
                'quarter' => self::unbroken($this->text->quarter($quarter['quarter'], $quarter['year'])),
            ]), 'dim']], $width)];
        }

        return $lines;
    }

    /**
     * Get the declaration's block: its title, its readings as the form has them, ЄСВ, the cap, what is left to pay
     * and the deadlines. The table takes the short headings where the full ones don't fit, and puts them on two lines
     * where even those don't; the running text wraps.
     *
     * @param array<string, mixed> $quarter
     * @param int $width
     *
     * @return list<string>
     */
    protected function declaration(array $quarter, int $width): array
    {
        $declaration = $quarter['declaration'];
        $title = trans('terminal.declaration.title', ['quarter' => self::unbroken($this->text->quarter($quarter['quarter'], $quarter['year']))])
            . ($quarter['is_annual'] ? ' (' . trans('terminal.declaration.annual') . ')' : '');
        $rows = [
            [trans('terminal.declaration.income'), $declaration['income']],
            [trans('terminal.declaration.single_tax', ['rate' => $this->text->percent($declaration['single_tax']['rate'])]), $declaration['single_tax']],
            [trans('terminal.declaration.military_levy', ['rate' => $this->text->percent($declaration['military_levy']['rate'])]), $declaration['military_levy']],
        ];
        $cells = array_map(fn (array $row) => [$row[0], $this->text->money($row[1]['ytd']), $this->text->money($row[1]['previous']), $this->text->money($row[1]['quarter'])], $rows);
        $cap = $quarter['income_cap'];
        $capParts = [[trans('terminal.declaration.cap', ['ytd' => $this->text->money($cap['ytd_income']), 'cap' => $this->text->money($cap['income_cap']), 'percent' => $cap['percent']])]];

        if (Decimal::of($cap['excess'])->isPositive()) {
            $capParts[] = [', '];
            $capParts[] = [trans('terminal.declaration.excess', ['excess' => $this->text->money($cap['excess']), 'tax' => $this->text->money($cap['excess_tax'])]), 'danger'];
        }

        $remaining = array_map(fn (array $tax) => $this->text->money($tax['to_pay']), $quarter['remaining']);

        return [
            ...$this->style->flow([[$title, 'bold'], [' · ' . trans('terminal.declaration.status.' . $declaration['status']), 'dim']], $width),
            ...$this->table($cells, $width),
            '',
            ...$this->style->flow([[trans('terminal.declaration.esv', [
                'quarter' => $this->text->money($quarter['esv']['quarter']),
                'months' => $quarter['esv']['months'],
                'monthly' => $this->text->money($quarter['esv']['monthly']),
                'ytd' => $this->text->money($quarter['esv']['ytd']),
            ])]], $width),
            ...$this->style->flow($capParts, $width),
            ...$this->style->flow([
                [trans('terminal.declaration.to_pay', ['total' => $this->text->money($quarter['to_pay'])])],
                [' (' . trans('terminal.declaration.to_pay_each', $remaining) . ')', 'dim'],
            ], $width),
            ...$this->style->flow([[trans('terminal.declaration.due', array_map(fn (string $date) => $this->text->date($date), $quarter['due']))]], $width),
            ...($quarter['is_tracked'] ? [] : $this->style->flow([[trans('terminal.declaration.not_tracked'), 'dim']], $width)),
        ];
    }

    /**
     * Get the declaration's table: its headings (full, short, or short on two lines: whichever fits first) dim, and
     * its rows, the last column in bold.
     *
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $cells
     * @param int $width
     *
     * @return list<string>
     */
    protected function table(array $cells, int $width): array
    {
        $columns = ['ytd', 'previous', 'quarter'];
        $widths = [];

        foreach ($cells as $row) {
            foreach ($row as $index => $cell) {
                $widths[$index] = max($widths[$index] ?? 0, Cells::width($cell));
            }
        }

        $total = fn (array $widths) => array_sum($widths) + 2 * (count($widths) - 1);
        $headings = null;

        foreach (['columns', 'columns_short'] as $key) {
            $texts = array_map(fn (string $column) => trans("terminal.declaration.$key.$column"), $columns);
            $fitted = [$widths[0], ...array_map(fn (string $text, int $index) => max($widths[$index + 1], Cells::width($text)), $texts, array_keys($texts))];

            if ($total($fitted) <= $width) {
                [$headings, $widths] = [array_map(fn (string $text) => [$text], $texts), $fitted];

                break;
            }
        }

        if ($headings === null) {
            $texts = array_map(fn (string $column) => trans("terminal.declaration.columns_short.$column"), $columns);

            foreach ($texts as $index => $text) {
                $widths[$index + 1] = max($widths[$index + 1], ...array_map(mb_strwidth(...), explode(' ', $text)));
            }

            $headings = array_map(fn (string $text, int $index) => Frame::wrap($text, $widths[$index + 1]), $texts, array_keys($texts));
        }

        $line = fn (array $row, bool $isHeader) => $this->style->pad($row[0], $widths[0])
            . '  ' . $this->style->pad($row[1], $widths[1], true)
            . '  ' . $this->style->pad($row[2], $widths[2], true)
            . '  ' . ($isHeader ? $this->style->pad($row[3], $widths[3], true) : $this->style->bold($this->style->pad($row[3], $widths[3], true)));
        $lines = [];

        for ($index = 0; $index < max(array_map('count', $headings)); $index++) {
            $lines[] = $this->style->dim($line(['', ...array_map(fn (array $heading) => $heading[$index] ?? '', $headings)], true));
        }

        foreach ($cells as $row) {
            $lines[] = $line($row, false);
        }

        return $lines;
    }

    /**
     * Get the receipts' header, their lines (a range's under each quarter's name) and each line's receipt number
     * (null for a quarter's name). Where they don't fit, the NBU rate is given up first, then the currency is put
     * beside the amount, then the «from whom» column; a number is never cut, only a name, with the ellipsis, in a
     * column at least as wide as its heading.
     *
     * @param int $width
     *
     * @return array{0: string, 1: list<string>, 2: list<int|null>}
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

        $rows = array_merge(...array_column($groups, 'rows'));

        if ($rows === []) {
            return [$this->style->dim(trans('terminal.app.quarter.no_receipts')), [], []];
        }

        [$columns, $clientWidth] = $this->receiptColumns($headers, $rows, $width);
        $cell = fn (array $row, int $column) => self::cell($row, $column, $columns, $row === $headers);
        $widths = [];

        foreach ([$headers, ...$rows] as $row) {
            foreach ($columns as $column) {
                $widths[$column] = max($widths[$column] ?? 0, Cells::width($cell($row, $column)));
            }
        }

        $line = function (array $row) use ($columns, $cell, $widths, $clientWidth): string {
            $cells = array_map(fn (int $column) => $this->style->pad($cell($row, $column), $widths[$column], !in_array($column, [0, 2], true)), $columns);

            if ($clientWidth > 0) {
                $cells[] = $this->style->truncate($row[5], $clientWidth);
            }

            return implode('  ', $cells);
        };

        $lines = [];
        $numbers = [];
        $number = 0;

        foreach ($groups as $group) {
            if (count($this->quarters) > 1) {
                $lines[] = $this->style->dim($group['name']);
                $numbers[] = null;
            }

            foreach ($group['rows'] as $row) {
                $lines[] = $line($row);
                $numbers[] = ++$number;
            }
        }

        return [$this->style->dim($line($headers)), $lines, $numbers];
    }

    /**
     * Choose the receipts' columns of numbers which fit, and the room left for «from whom» (0 when it's left out):
     * all of them where the name gets `CLIENT_WIDTH` (or its whole width); else without the rate; else with the
     * currency beside the amount; else the name only as wide as its heading; else without it.
     *
     * @param list<string> $headers
     * @param list<list<string>> $rows
     * @param int $width
     *
     * @return array{0: list<int>, 1: int}
     */
    protected function receiptColumns(array $headers, array $rows, int $width): array
    {
        $layouts = [[0, 1, 2, 3, 4], [0, 1, 2, 4], [0, 1, 4]];
        $natural = max(array_map(fn (array $row) => Cells::width($row[5]), [$headers, ...$rows]));
        $heading = Cells::width($headers[5]);
        $wanted = max($heading, min($natural, self::CLIENT_WIDTH));
        $room = function (array $columns) use ($headers, $rows, $width): int {
            $used = 0;

            foreach ($columns as $column) {
                $used += 2 + max(array_map(fn (array $row) => Cells::width(self::cell($row, $column, $columns, $row === $headers)), [$headers, ...$rows]));
            }

            return $width - $used;
        };

        foreach ($layouts as $columns) {
            if ($room($columns) >= $wanted) {
                return [$columns, $room($columns)];
            }
        }

        $last = $layouts[array_key_last($layouts)];

        return [$last, $room($last) >= $heading ? $room($last) : 0];
    }

    /**
     * Get a receipt's cell in a column: the amount with its currency beside it where the currency's column is given
     * up (the heading stays the amount's).
     *
     * @param list<string> $row
     * @param int $column
     * @param list<int> $columns
     * @param bool $isHeader
     *
     * @return string
     */
    protected static function cell(array $row, int $column, array $columns, bool $isHeader): string
    {
        return $column === 1 && !$isHeader && !in_array(2, $columns, true) ? $row[1] . ' ' . $row[2] : $row[$column];
    }

    /**
     * Join the words of a text by no-break spaces, so running text isn't wrapped inside it (a quarter's name, a span
     * of dates).
     *
     * @param string $text
     *
     * @return string
     */
    protected static function unbroken(string $text): string
    {
        return str_replace(' ', "\u{00A0}", $text);
    }
}
