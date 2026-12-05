<?php

namespace PryTax\Console\Terminal;

/**
 * Class OverviewScreen.
 *
 * The body of the overview, the screen the app opens on: a table of a row per year (its totals, as a heading, and its
 * use of the income cap) and under it a row per quarter, newest first: the period, the income, ЄП, ВЗ, ЄСВ and the
 * status (a coloured dot and its words, shortened in a narrow column; under the narrowest, ЄСВ and then ВЗ are left
 * out, so the status stays readable); the cursor's row marked (`›`), the rows of a
 * range on the selection's background; the table scrolled to keep the cursor in view. Beside it, when the terminal
 * is wide enough, the selection's panel (`SelectionPanel`).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class OverviewScreen
{
    /**
     * The fewest columns, at which the panel is drawn beside the table.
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
     * The amounts' columns (indexes of a row's cells) shown, by preference: all, then without ЄСВ, then without ВЗ.
     *
     * @var list<list<int>>
     */
    public const array COLUMN_SETS = [[0, 1, 2, 3, 4], [0, 1, 2, 3], [0, 1, 2]];

    /**
     * The first table row shown, after the body is drawn.
     *
     * @var int
     */
    public int $offset;

    /**
     * Whether the panel is drawn beside the table, after the body is drawn.
     *
     * @var bool
     */
    public bool $hasPanel = false;

    /**
     * The text of the ФОП.
     *
     * @var TerminalText
     */
    protected TerminalText $text;

    /**
     * OverviewScreen constructor.
     *
     * @param array<string, mixed> $overview The overview (`OverviewData`).
     * @param int $cursor The cursor's quarter: its index in `quarters()`.
     * @param int|null $anchor The other end of a range, or null.
     * @param string $chart The panel's chart: `quarters` or `years`.
     * @param int $offset The first table row shown before.
     * @param Style $style
     */
    public function __construct(
        protected array $overview,
        protected int $cursor,
        protected ?int $anchor,
        protected string $chart,
        int $offset,
        protected Style $style
    ) {
        $this->offset = $offset;
        $this->text = TerminalText::of($overview['profile']);
    }

    /**
     * Get the quarters of the overview in the table's order, newest first.
     *
     * @param array<string, mixed> $overview
     *
     * @return list<array<string, mixed>>
     */
    public static function quarters(array $overview): array
    {
        return array_merge(...array_map(fn (array $year) => $year['quarters'], $overview['years'] ?: [['quarters' => []]]));
    }

    /**
     * Get the selected quarters' indexes in `quarters()`: the cursor's, or the range from it to the anchor.
     *
     * @param int $cursor
     * @param int|null $anchor
     *
     * @return list<int>
     */
    public static function selection(int $cursor, ?int $anchor): array
    {
        return range(min($cursor, $anchor ?? $cursor), max($cursor, $anchor ?? $cursor));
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
        $columns = $this->columns($rows);
        $natural = $this->tableWidth($columns, $columns['status_long'], 2);
        $narrowest = $this->tableWidth($columns, $columns['status_short'], 2);
        $panel = 0;

        if ($width >= self::PANEL_FROM && $width - 3 - self::PANEL_WIDTH[0] >= $narrowest) {
            $panel = max(self::PANEL_WIDTH[0], min(self::PANEL_WIDTH[1], $width - 3 - $natural));
        }

        $this->hasPanel = $panel > 0;
        $tableWidth = $panel > 0 ? min($natural, $width - 3 - $panel) : $width;
        $table = $this->table($rows, $columns, $tableWidth, $height);

        if ($panel === 0) {
            return $table;
        }

        $side = new SelectionPanel($this->overview, self::selection($this->cursor, $this->anchor), $this->cursor, $this->chart, $this->style);
        $panelLines = $side->lines($panel, $height);
        $separator = $this->style->dim($this->style->glyphs->separator);
        $lines = [];

        for ($index = 0; $index < $height; $index++) {
            $lines[] = Cells::pad($table[$index] ?? '', $tableWidth) . ' ' . $separator . ' ' . ($panelLines[$index] ?? '');
        }

        return $lines;
    }

    /**
     * Get the table's rows: a year's row, then its quarters', each with its cells.
     *
     * @return list<array{type: string, quarter: int|null, cells: list<string>, status: string|null, long: string, short: string}>
     */
    protected function rows(): array
    {
        $rows = [];
        $index = 0;

        foreach ($this->overview['years'] as $year) {
            $cap = trans('terminal.cap', ['percent' => $year['cap']['percent']]);
            $rows[] = [
                'type' => 'year',
                'quarter' => null,
                'cells' => [
                    (string) $year['year'],
                    $this->text->money($year['income']),
                    ...array_map(fn (?string $owed) => $this->text->money($owed), array_values($year['taxes'])),
                ],
                'status' => null,
                'long' => $cap,
                'short' => $cap,
            ];

            foreach ($year['quarters'] as $quarter) {
                $rows[] = [
                    'type' => 'quarter',
                    'quarter' => $index++,
                    'cells' => [
                        '  ' . $this->text->quarter($quarter['quarter']),
                        $this->text->money($quarter['income']),
                        ...array_map(fn (?array $tax) => $this->text->money($tax['owed'] ?? null), array_values($quarter['taxes'])),
                    ],
                    'status' => $quarter['status'],
                    'long' => $this->text->status($quarter['status'], $quarter['due_at']),
                    'short' => $this->text->shortStatus($quarter['status'], $quarter['due_at']),
                ];
            }
        }

        return $rows;
    }

    /**
     * Get the columns' widths: of the period and the amounts, from their cells and headers, and of the status, long
     * and short (with its dot).
     *
     * @param list<array{cells: list<string>, long: string, short: string}> $rows
     *
     * @return array{cells: list<int>, status_long: int, status_short: int}
     */
    protected function columns(array $rows): array
    {
        $headers = $this->headers();
        $widths = array_map(fn (string $header) => Cells::width($header), array_slice($headers, 0, 5));
        $long = Cells::width($headers[5]);
        $short = $long;

        foreach ($rows as $row) {
            foreach ($row['cells'] as $index => $cell) {
                $widths[$index] = max($widths[$index], Cells::width($cell));
            }

            $long = max($long, Cells::width($row['long']) + 2);
            $short = max($short, Cells::width($row['short']) + 2);
        }

        return ['cells' => $widths, 'status_long' => $long, 'status_short' => min($short, $long)];
    }

    /**
     * Get the width of the table: the marker, the columns (those shown, or all) and the gaps between them.
     *
     * @param array{cells: list<int>} $columns
     * @param int $status
     * @param int $gap
     * @param list<int>|null $shown
     *
     * @return int
     */
    protected function tableWidth(array $columns, int $status, int $gap, ?array $shown = null): int
    {
        $cells = $shown === null ? $columns['cells'] : array_intersect_key($columns['cells'], array_flip($shown));

        return 2 + array_sum($cells) + $gap * count($cells) + $status;
    }

    /**
     * Get the columns shown in the width and the gap between them: all where the short status fits beside them, else
     * without ЄСВ, else without ВЗ too (two spaces apart, as the amounts' groups are one); the narrowest with one.
     *
     * @param array{cells: list<int>, status_short: int} $columns
     * @param int $width
     *
     * @return array{0: list<int>, 1: int}
     */
    protected function layout(array $columns, int $width): array
    {
        foreach (self::COLUMN_SETS as $shown) {
            if ($this->tableWidth($columns, $columns['status_short'], 2, $shown) <= $width) {
                return [$shown, 2];
            }
        }

        return [self::COLUMN_SETS[array_key_last(self::COLUMN_SETS)], 1];
    }

    /**
     * Get the table's lines: its header, then the rows in view, the table scrolled to keep the cursor's row (and its
     * year's, when it is the year's first quarter) in view.
     *
     * @param list<array{type: string, quarter: int|null, cells: list<string>, status: string|null, long: string, short: string}> $rows
     * @param array{cells: list<int>, status_long: int, status_short: int} $columns
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function table(array $rows, array $columns, int $width, int $height): array
    {
        [$shown, $gap] = $this->layout($columns, $width);
        $statusWidth = max(1, $width - $this->tableWidth($columns, 0, $gap, $shown));
        $useLong = $statusWidth >= $columns['status_long'];
        $selected = self::selection($this->cursor, $this->anchor);
        $visible = max(1, $height - 1);
        $this->offset = $this->scroll($rows, $visible);
        $lines = [$this->style->dim($this->line(['', ...$this->headers()], $columns, $shown, $gap, $statusWidth))];

        foreach (array_slice($rows, $this->offset, $visible) as $row) {
            $isCursor = $row['quarter'] === $this->cursor;
            $isSelected = $row['quarter'] !== null && in_array($row['quarter'], $selected, true);
            $marker = match (true) {
                $isCursor => $this->style->accent($this->style->glyphs->cursor),
                $isSelected => $this->style->color($this->style->glyphs->range, 'accent'),
                default => ' ',
            };
            $status = $row['status'] === null
                ? $this->style->dim($row['long'])
                : $this->style->dot($row['status']) . ' ' . $this->style->truncate($useLong ? $row['long'] : $row['short'], $statusWidth - 2);
            $cells = $row['cells'];

            if ($row['type'] === 'year') {
                $cells[0] = $this->style->bold($cells[0]);
            }

            $line = $this->line([$marker, ...$cells, $status], $columns, $shown, $gap, $statusWidth);
            $lines[] = $isSelected ? $this->style->selected(Cells::pad($line, $width)) : $line;
        }

        return $lines;
    }

    /**
     * Get a line of the table from its cells: the marker, the period, the amounts shown aligned right, the status.
     *
     * @param list<string> $cells The marker, the period, the income, ЄП, ВЗ, ЄСВ and the status.
     * @param array{cells: list<int>} $columns
     * @param list<int> $shown
     * @param int $gap
     * @param int $statusWidth
     *
     * @return string
     */
    protected function line(array $cells, array $columns, array $shown, int $gap, int $statusWidth): string
    {
        $spaces = str_repeat(' ', $gap);
        $line = Cells::pad($cells[0], 1) . ' ' . $this->style->pad($cells[1], $columns['cells'][0]);

        foreach (array_slice($shown, 1) as $index) {
            $line .= $spaces . $this->style->pad($cells[$index + 1], $columns['cells'][$index], true);
        }

        return $line . $spaces . $this->style->pad($cells[6], $statusWidth);
    }

    /**
     * Get the table's headers: period, income, ЄП, ВЗ, ЄСВ, status.
     *
     * @return list<string>
     */
    protected function headers(): array
    {
        return array_map(fn (string $column) => trans("terminal.columns.$column"), ['period', 'income', 'single_tax', 'military_levy', 'social_contribution', 'status']);
    }

    /**
     * Get the first row to show, so that the cursor's row is in view, moving the view as little as it can.
     *
     * @param list<array{type: string, quarter: int|null}> $rows
     * @param int $visible
     *
     * @return int
     */
    protected function scroll(array $rows, int $visible): int
    {
        $row = 0;

        foreach ($rows as $index => $candidate) {
            if ($candidate['quarter'] === $this->cursor) {
                $row = $index;
            }
        }

        $top = $row > 0 && $rows[$row - 1]['type'] === 'year' ? $row - 1 : $row;
        $offset = min($this->offset, $top);
        $offset = max($offset, $row - $visible + 1);

        return max(0, min($offset, count($rows) - $visible));
    }
}
