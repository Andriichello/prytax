<?php

namespace PryTax\Console\Terminal;

/**
 * Class InvoicesScreen.
 *
 * The body of the list of invoices (tab `2`): a line of the filters (усі / неоплачені / чернетки, each with its count,
 * the one shown marked, and which invoice the cursor is on of how many), the columns' headings, and a row per year
 * (its count) with its invoices under it, newest first: number, client, period, total with its currency, the status
 * (a coloured dot and its words, «прострочено з …» for an unpaid one past its due date) and the due date; the cursor's
 * row marked (`›`) on the selection's background; scrolled to keep the cursor in view. Where the width is short, the
 * due date is given up first, then the period, then the long status; a number is never cut, only the client's name,
 * in a column at least as wide as its heading (or left out). Beside it, when wide enough, the selected invoice's panel
 * (`InvoicePanel`). Each filter, when empty, says so.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class InvoicesScreen
{
    /**
     * The fewest columns, at which the panel is drawn beside the list.
     *
     * @var int
     */
    public const int PANEL_FROM = 100;

    /**
     * The panel's narrowest and widest.
     *
     * @var array{0: int, 1: int}
     */
    public const array PANEL_WIDTH = [32, 48];

    /**
     * The narrowest the client's column is made before a column is given up for it (never narrower than its heading).
     *
     * @var int
     */
    public const int CLIENT_WIDTH = 12;

    /**
     * The layouts, by preference: the columns shown beside the number and the client, and whether the status is long.
     *
     * @var list<array{0: list<string>, 1: bool}>
     */
    public const array LAYOUTS = [
        [['period', 'total', 'status', 'due'], true],
        [['period', 'total', 'status'], true],
        [['total', 'status'], true],
        [['total', 'status'], false],
    ];

    /**
     * The first row shown, after the body is drawn.
     *
     * @var int
     */
    public int $offset;

    /**
     * Whether the panel is drawn beside the list, after the body is drawn.
     *
     * @var bool
     */
    public bool $hasPanel = false;

    /**
     * The text of the ФОП's invoices.
     *
     * @var InvoiceText
     */
    protected InvoiceText $text;

    /**
     * The invoices the filter shows, newest first.
     *
     * @var list<array<string, mixed>>
     */
    protected array $shown;

    /**
     * InvoicesScreen constructor.
     *
     * @param array<string, mixed> $data The invoices (`InvoicesData`).
     * @param string $filter `all`, `unpaid` or `drafts`.
     * @param int $cursor The cursor's index in the invoices the filter shows.
     * @param int $offset The first row shown before.
     * @param Style $style
     */
    public function __construct(
        protected array $data,
        protected string $filter,
        protected int $cursor,
        int $offset,
        protected Style $style
    ) {
        $this->offset = $offset;
        $this->text = InvoiceText::of($data['profile']);
        $this->shown = InvoicesData::shown($data, $filter);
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
        $rows = $this->rows();
        $widths = $this->widths($rows);
        $panel = 0;

        if ($rows !== [] && $width >= self::PANEL_FROM) {
            $wanted = fn (int $tableWidth) => $this->room($widths, self::LAYOUTS[1], $tableWidth) >= $this->wantedClient($widths);
            $natural = $this->tableWidth($widths, self::LAYOUTS[0], $this->naturalClient($widths));

            if ($wanted($width - 3 - self::PANEL_WIDTH[0])) {
                $panel = max(self::PANEL_WIDTH[0], min(self::PANEL_WIDTH[1], $width - 3 - $natural));
            }
        }

        $this->hasPanel = $panel > 0;
        $tableWidth = $panel > 0 ? $width - 3 - $panel : $width;
        $table = [$this->filters($tableWidth), ...$this->table($rows, $widths, $tableWidth, $height - 1)];

        if ($panel === 0) {
            return array_map(fn (string $line) => $this->style->truncate($line, $width), $table);
        }

        $panelLines = (new InvoicePanel($this->shown[$this->cursor], $this->data['profile'], $this->style))->lines($panel, $height);
        $separator = $this->style->dim($this->style->glyphs->separator);
        $lines = [];

        for ($index = 0; $index < $height; $index++) {
            $lines[] = Cells::pad($table[$index] ?? '', $tableWidth) . ' ' . $separator . ' ' . ($panelLines[$index] ?? '');
        }

        return $lines;
    }

    /**
     * Get the line of the filters: each with its count, the one shown marked (bold, on the selection's background);
     * on the right, which invoice the cursor is on of how many.
     *
     * @param int $width
     *
     * @return string
     */
    protected function filters(int $width): string
    {
        $parts = [];

        foreach (array_keys(InvoicesData::FILTERS) as $filter) {
            $label = trans("terminal.invoices.filters.$filter") . ' ' . $this->data['counts'][$filter];
            $parts[] = $filter === $this->filter ? $this->style->selected($this->style->bold(" $label ")) : $this->style->dim(" $label ");
        }

        $filters = implode(' ', $parts);
        $position = $this->shown === [] ? '' : $this->style->dim(($this->cursor + 1) . ' / ' . count($this->shown));

        return Cells::width($filters) + 1 + Cells::width($position) <= $width ? Cells::spread($filters, $position, $width) : $filters;
    }

    /**
     * Get the rows: a year's, then its invoices', each with its cells.
     *
     * @return list<array{type: string, index: int|null, invoice: array<string, mixed>|null, cells: array<string, string>}>
     */
    protected function rows(): array
    {
        $rows = [];
        $year = null;
        $counts = array_count_values(array_map(fn (array $invoice) => substr($invoice['issued_at'], 0, 4), $this->shown));
        // A preview two drafts show alike would read as one number twice: those drafts show none
        $shared = InvoiceText::sharedPreviews($this->shown);

        foreach ($this->shown as $index => $invoice) {
            $issued = substr($invoice['issued_at'], 0, 4);

            if ($issued !== $year) {
                $year = $issued;
                $rows[] = ['type' => 'year', 'index' => null, 'invoice' => null, 'cells' => [
                    'year' => $issued,
                    'count' => trans('terminal.invoices.count', ['count' => $counts[$issued]]),
                ]];
            }

            $rows[] = ['type' => 'invoice', 'index' => $index, 'invoice' => $invoice, 'cells' => [
                'number' => $this->text->number($invoice, $shared),
                'client' => $invoice['client']['name'],
                'period' => $this->text->period($invoice),
                'amount' => $this->text->text->money($invoice['total']),
                'currency' => $invoice['currency'],
                'long' => $this->text->status($invoice),
                'short' => $this->text->status($invoice, true),
                'due' => $this->text->text->date($invoice['due_at']),
            ]];
        }

        return $rows;
    }

    /**
     * Get the columns' widths from their cells and headings: the number, the client (natural), the period, the
     * amount and the currency, the status long and short (with its dot), the due date.
     *
     * @param list<array{type: string, cells: array<string, string>}> $rows
     *
     * @return array<string, int>
     */
    protected function widths(array $rows): array
    {
        $heading = fn (string $column) => Cells::width(trans("terminal.invoices.columns.$column"));
        $widths = [
            'number' => $heading('number'),
            'client' => $heading('client'),
            'period' => $heading('period'),
            'amount' => 0,
            'currency' => 0,
            'long' => $heading('status'),
            'short' => $heading('status'),
            'due' => $heading('due'),
        ];

        foreach ($rows as $row) {
            if ($row['type'] !== 'invoice') {
                continue;
            }

            foreach (['number', 'client', 'period', 'amount', 'currency', 'due'] as $column) {
                $widths[$column] = max($widths[$column], Cells::width($row['cells'][$column]));
            }

            $widths['long'] = max($widths['long'], Cells::width($row['cells']['long']) + 2);
            $widths['short'] = max($widths['short'], Cells::width($row['cells']['short']) + 2);
        }

        $widths['total'] = max($heading('total'), $widths['amount'] + 1 + $widths['currency']);

        return $widths;
    }

    /**
     * Get the width of a column of the layout.
     *
     * @param array<string, int> $widths
     * @param string $column
     * @param bool $long
     *
     * @return int
     */
    protected function columnWidth(array $widths, string $column, bool $long): int
    {
        return $column === 'status' ? $widths[$long ? 'long' : 'short'] : $widths[$column];
    }

    /**
     * Get the room left for the client's name in the layout, in the width.
     *
     * @param array<string, int> $widths
     * @param array{0: list<string>, 1: bool} $layout
     * @param int $width
     *
     * @return int
     */
    protected function room(array $widths, array $layout, int $width): int
    {
        return $width - $this->tableWidth($widths, $layout, 0) - 2;
    }

    /**
     * Get the width of the table in the layout, with the client's column as wide as given (and its gap, when any).
     *
     * @param array<string, int> $widths
     * @param array{0: list<string>, 1: bool} $layout
     * @param int $client
     *
     * @return int
     */
    protected function tableWidth(array $widths, array $layout, int $client): int
    {
        [$columns, $long] = $layout;
        $width = 2 + $widths['number'] + ($client > 0 ? 2 + $client : 0);

        foreach ($columns as $column) {
            $width += 2 + $this->columnWidth($widths, $column, $long);
        }

        return $width;
    }

    /**
     * Get the client's natural width: its widest name (or heading).
     *
     * @param array<string, int> $widths
     *
     * @return int
     */
    protected function naturalClient(array $widths): int
    {
        return $widths['client'];
    }

    /**
     * Get the width the client's column is given before a column is given up: its natural width up to
     * `CLIENT_WIDTH`, never narrower than its heading.
     *
     * @param array<string, int> $widths
     *
     * @return int
     */
    protected function wantedClient(array $widths): int
    {
        return max(Cells::width(trans('terminal.invoices.columns.client')), min($widths['client'], self::CLIENT_WIDTH));
    }

    /**
     * Choose the layout, which fits, and the client's width (0 when it's left out): the first whose room gives the
     * client its wanted width; else the last, the client as wide as the room where it holds its heading.
     *
     * @param array<string, int> $widths
     * @param int $width
     *
     * @return array{0: array{0: list<string>, 1: bool}, 1: int}
     */
    protected function layout(array $widths, int $width): array
    {
        foreach (self::LAYOUTS as $layout) {
            $room = $this->room($widths, $layout, $width);

            if ($room >= $this->wantedClient($widths)) {
                return [$layout, min($room, $widths['client'])];
            }
        }

        $last = self::LAYOUTS[array_key_last(self::LAYOUTS)];
        $room = $this->room($widths, $last, $width);

        return [$last, $room >= Cells::width(trans('terminal.invoices.columns.client')) ? $room : 0];
    }

    /**
     * Get the table's lines: its headings, then the rows in view (or the filter's empty state), scrolled to keep the
     * cursor's row (and its year's, when it is the year's first invoice) in view.
     *
     * @param list<array{type: string, index: int|null, invoice: array<string, mixed>|null, cells: array<string, string>}> $rows
     * @param array<string, int> $widths
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function table(array $rows, array $widths, int $width, int $height): array
    {
        if ($rows === []) {
            return ['', ...$this->style->flow([[trans("terminal.invoices.empty.$this->filter"), 'dim']], $width)];
        }

        [$layout, $client] = $this->layout($widths, $width);
        [$columns, $long] = $layout;
        $headings = ['number' => '', 'client' => '', 'period' => '', 'total' => '', 'status' => '', 'due' => ''];

        foreach (array_keys($headings) as $column) {
            $headings[$column] = trans("terminal.invoices.columns.$column");
        }

        $visible = max(1, $height - 1);
        $this->offset = $this->scroll($rows, $visible);
        $lines = [$this->style->dim($this->line(' ', $headings, $widths, $columns, $long, $client, true))];

        foreach (array_slice($rows, $this->offset, $visible) as $row) {
            if ($row['type'] === 'year') {
                $lines[] = '  ' . $this->style->bold($row['cells']['year']) . $this->style->dim(' · ' . $row['cells']['count']);

                continue;
            }

            $invoice = $row['invoice'];
            $isCursor = $row['index'] === $this->cursor;
            $cells = $row['cells'];
            $status = InvoiceText::dot($invoice, $this->style) . ' ' . ($long ? $cells['long'] : $cells['short']);
            $number = $invoice['is_preview'] ? $this->style->dim($cells['number']) : $cells['number'];
            $line = $this->line($isCursor ? $this->style->accent($this->style->glyphs->cursor) : ' ', [
                'number' => $number,
                'client' => $cells['client'],
                'period' => $cells['period'],
                'total' => Cells::pad($cells['amount'], $widths['amount'], true) . ' ' . Cells::pad($cells['currency'], $widths['currency']),
                'status' => $status,
                'due' => $cells['due'],
            ], $widths, $columns, $long, $client, false);

            $lines[] = $isCursor ? $this->style->selected(Cells::pad($line, $width)) : $line;
        }

        return $lines;
    }

    /**
     * Get a line of the table: the marker, the number, the client (cut to its width: a name), and the layout's
     * columns.
     *
     * @param string $marker
     * @param array<string, string> $cells
     * @param array<string, int> $widths
     * @param list<string> $columns
     * @param bool $long
     * @param int $client
     * @param bool $isHeader
     *
     * @return string
     */
    protected function line(string $marker, array $cells, array $widths, array $columns, bool $long, int $client, bool $isHeader): string
    {
        $line = Cells::pad($marker, 1) . ' ' . Cells::pad($cells['number'], $widths['number']);

        if ($client > 0) {
            $line .= '  ' . $this->style->pad($cells['client'], $client);
        }

        foreach ($columns as $column) {
            $line .= '  ' . Cells::pad($cells[$column], $this->columnWidth($widths, $column, $long), $column === 'total' && $isHeader);
        }

        return rtrim($line);
    }

    /**
     * Get the first row to show, so that the cursor's row is in view, moving the view as little as it can.
     *
     * @param list<array{type: string, index: int|null}> $rows
     * @param int $visible
     *
     * @return int
     */
    protected function scroll(array $rows, int $visible): int
    {
        $row = 0;

        foreach ($rows as $index => $candidate) {
            if ($candidate['index'] === $this->cursor) {
                $row = $index;
            }
        }

        $top = $row > 0 && $rows[$row - 1]['type'] === 'year' ? $row - 1 : $row;
        $offset = min($this->offset, $top);
        $offset = max($offset, $row - $visible + 1);

        return max(0, min($offset, count($rows) - $visible));
    }
}
