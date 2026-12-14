<?php

namespace PryTax\Console\Terminal;

use PryTax\Helpers\Decimal;

/**
 * Class SelectionPanel.
 *
 * The overview's side panel, which describes the selection (the cursor's quarter or a range): a column chart of the
 * income by quarter (or by year), the selected bars in the accent; the selection's income and taxes; its change
 * against the same span a year earlier and against the span just before (the percent alone where the amount doesn't
 * fit beside it), only where the overview has every quarter of that span and the selection has no quarter in progress
 * (never a part against a whole); the cursor's year's use of the income cap (a bar, the percent, what is left); what
 * was received per currency; and the deadlines ahead (or overdue) of the selected quarters, a declaration's only while it
 * isn't filed (submitted, accepted or corrected, as the app's alerts tell). Where the panel is taller
 * than the window, the chart gets lower (to two rows), then what was received, the cap, the chart and the comparisons
 * are left out, and at last the deadlines are cut, with a line saying how many more there are. The sums only add up
 * the overview's figures.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class SelectionPanel
{
    /**
     * The fewest rows of bars, to which the chart gets lower where the panel doesn't fit its height.
     *
     * @var int
     */
    public const int CHART_MIN_HEIGHT = 2;

    /**
     * The declarations' statuses, which leave their deadline out: filed (the app's alerts tell them so).
     *
     * @var list<string>
     */
    public const array FILED = ['submitted', 'accepted', 'corrected'];

    /**
     * The most deadlines listed; a line says how many more there are.
     *
     * @var int
     */
    public const int MOST_DEADLINES = 4;

    /**
     * The text of the ФОП.
     *
     * @var TerminalText
     */
    protected TerminalText $text;

    /**
     * The overview's quarters, newest first.
     *
     * @var list<array<string, mixed>>
     */
    protected array $quarters;

    /**
     * SelectionPanel constructor.
     *
     * @param array<string, mixed> $overview
     * @param list<int> $selected The selected quarters' indexes in `OverviewScreen::quarters()`.
     * @param int $cursor
     * @param string $chart `quarters` or `years`.
     * @param Style $style
     */
    public function __construct(
        protected array $overview,
        protected array $selected,
        protected int $cursor,
        protected string $chart,
        protected Style $style
    ) {
        $this->text = TerminalText::of($overview['profile']);
        $this->quarters = OverviewScreen::quarters($overview);
    }

    /**
     * Get the lines of the panel, fitted to the height: the chart lower, then sections left out, never part of a
     * list without a line saying so.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    public function lines(int $width, int $height): array
    {
        $chosen = array_values(array_filter(array_map(fn (int $index) => $this->quarters[$index] ?? null, $this->selected)));

        if ($chosen === []) {
            return [];
        }

        $chosen = array_reverse($chosen);
        $title = [$this->style->bold($this->title($chosen))];
        $chart = fn (int $rows) => [
            $this->style->dim(trans($this->chart === 'years' ? 'terminal.app.panel.chart_years' : 'terminal.app.panel.chart_quarters')),
            ...$this->chart($chosen, $width, $rows),
        ];
        $sums = $this->sums($chosen, $width);
        $changes = $this->changes($chosen, $width);
        $cap = $this->cap($width);
        $received = $this->received($chosen, $width);
        [$dueLabel, $dueItems] = $this->deadlines($chosen, $width);
        $preferred = $height >= 34 ? 7 : ($height >= 26 ? 5 : 3);

        // Where the whole panel doesn't fit, the chart gets lower first, then whole sections are left out: what was
        // received, the cap, the chart, the comparisons; at last the deadlines are cut, saying how many are left out
        $layouts = [
            ...array_map(fn (int $rows) => [$rows, true, true, true], range($preferred, min($preferred, self::CHART_MIN_HEIGHT))),
            [self::CHART_MIN_HEIGHT, false, true, true],
            [self::CHART_MIN_HEIGHT, false, false, true],
            [null, false, false, true],
            [null, false, false, false],
        ];

        foreach ($layouts as $index => [$rows, $withReceived, $withCap, $withChanges]) {
            $sections = [
                $title,
                $rows === null ? [] : $chart($rows),
                [...$sums, ...($withChanges ? $changes : [])],
                $withCap ? $cap : [],
                $withReceived ? $received : [],
            ];
            $used = count($this->joined($sections));
            $last = $index === array_key_last($layouts);
            $due = $this->fitted($dueLabel, $dueItems, $last ? $height - $used - 1 : PHP_INT_MAX);
            $lines = $this->joined([...$sections, $due]);

            if ($last || count($lines) <= $height) {
                break;
            }
        }

        return array_map(fn (string $line) => $this->style->truncate($line, $width), array_slice($lines, 0, $height));
    }

    /**
     * Get the sections' lines, a blank line between each two, leaving out the empty ones.
     *
     * @param list<list<string>> $sections
     *
     * @return list<string>
     */
    protected function joined(array $sections): array
    {
        $lines = [];

        foreach (array_filter($sections) as $section) {
            array_push($lines, ...($lines === [] ? $section : ['', ...$section]));
        }

        return $lines;
    }

    /**
     * Get the deadlines' lines in at most `rows` lines: the label and the deadlines which fit (at most four), and a
     * line saying how many more there are where any is left out; none where not even one fits with it.
     *
     * @param string $label
     * @param list<list<string>> $items Each deadline's lines.
     * @param int $rows
     *
     * @return list<string>
     */
    protected function fitted(string $label, array $items, int $rows): array
    {
        $lines = [$label];

        foreach ($items as $index => $item) {
            $more = count($items) - $index - 1;
            $limit = $rows - ($more > 0 ? 1 : 0);

            if ($index >= self::MOST_DEADLINES || count($lines) + count($item) > $limit) {
                if ($index === 0) {
                    return [];
                }

                $lines[] = $this->style->dim(trans('terminal.app.panel.more_due', ['count' => count($items) - $index]));

                return count($lines) <= $rows ? $lines : [];
            }

            array_push($lines, ...$item);
        }

        return count($lines) <= $rows ? $lines : [];
    }

    /**
     * Get the selection's title: its quarter, or its first and last.
     *
     * @param list<array<string, mixed>> $chosen Oldest first.
     *
     * @return string
     */
    protected function title(array $chosen): string
    {
        $first = $chosen[0];
        $last = $chosen[array_key_last($chosen)];
        $title = $this->text->quarter($first['quarter'], $first['year']);

        return count($chosen) === 1 ? $title : $title . ' – ' . $this->text->quarter($last['quarter'], $last['year']);
    }

    /**
     * Get the chart's lines: a bar per quarter (oldest first, labelled with the quarter and its year) or per year.
     *
     * @param list<array<string, mixed>> $chosen
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    protected function chart(array $chosen, int $width, int $height): array
    {
        $keys = array_map(fn (array $quarter) => $quarter['year'] * 4 + $quarter['quarter'], $chosen);

        if ($this->chart === 'years') {
            $years = array_unique(array_column($chosen, 'year'));
            $bars = array_map(fn (array $year) => [
                'value' => $year['income'],
                'label' => substr((string) $year['year'], -2),
                'group' => null,
                'selected' => in_array($year['year'], $years, true),
            ], array_reverse($this->overview['years']));

            return Chart::lines($bars, $width, $height, $this->style, 3);
        }

        $bars = array_map(fn (array $quarter) => [
            'value' => $quarter['income'],
            'label' => (string) $quarter['quarter'],
            'group' => (string) $quarter['year'],
            'selected' => in_array($quarter['year'] * 4 + $quarter['quarter'], $keys, true),
        ], array_reverse($this->quarters));

        return Chart::lines($bars, $width, $height, $this->style);
    }

    /**
     * Get the selection's income and taxes.
     *
     * @param list<array<string, mixed>> $chosen
     * @param int $width
     *
     * @return list<string>
     */
    protected function sums(array $chosen, int $width): array
    {
        $lines = [$this->pair(trans('terminal.app.panel.income'), $this->text->money(Decimal::money(Decimal::sum(array_column($chosen, 'income')))), $width)];

        foreach (OverviewData::TAXES as $type) {
            $owed = array_values(array_filter(array_map(fn (array $quarter) => $quarter['taxes'][$type->value]['owed'] ?? null, $chosen), fn (?string $owed) => $owed !== null));
            $lines[] = $this->pair(trans("terminal.columns.$type->value"), $this->text->money($owed === [] ? null : Decimal::money(Decimal::sum($owed))), $width);
        }

        return $lines;
    }

    /**
     * Get the selection's change of income against the same span a year earlier and the span just before, where
     * the overview has every quarter of it and the selection none in progress.
     *
     * @param list<array<string, mixed>> $chosen
     * @param int $width
     *
     * @return list<string>
     */
    protected function changes(array $chosen, int $width): array
    {
        if (array_any($chosen, fn (array $quarter) => $quarter['is_current'])) {
            return [];
        }

        $byKey = [];

        foreach ($this->quarters as $quarter) {
            $byKey[$quarter['year'] * 4 + $quarter['quarter'] - 1] = $quarter;
        }

        $first = $chosen[0]['year'] * 4 + $chosen[0]['quarter'] - 1;
        $count = count($chosen);
        $income = Decimal::sum(array_column($chosen, 'income'));
        $lines = [];

        foreach (['year_ago' => $first - 4, 'before' => $first - $count] as $label => $start) {
            $span = array_map(fn (int $key) => $byKey[$key] ?? null, range($start, $start + $count - 1));

            if (in_array(null, $span, true)) {
                continue;
            }

            $previous = Decimal::sum(array_column($span, 'income'));
            $difference = $income->minus($previous);
            $sign = $difference->isPositive() ? '+' : '';
            $values = [$sign . $this->text->money(Decimal::money($difference))];

            if (!$previous->isZero()) {
                $percent = Decimal::percent($difference, $previous);
                $percent = trans('terminal.app.panel.percent', ['percent' => $sign . str_replace('-', "\u{2212}", $percent)]);
                $values = [$percent . ' · ' . $values[0], $percent];
            }

            $role = $difference->isNegative() ? 'danger' : ($difference->isPositive() ? 'success' : null);
            $label = trans("terminal.app.panel.$label");
            $paint = fn (string $value) => $role === null ? $value : $this->style->color($value, $role);
            $fitting = array_find($values, fn (string $value) => Cells::width($label) + 1 + Cells::width($value) <= $width);

            // The change beside its label, without the amount where only the percent fits; else under its label
            if ($fitting !== null) {
                $lines[] = $this->pair($label, $paint($fitting), $width);
            } else {
                array_push($lines, $label, Cells::pad($paint($values[0]), $width, true, $this->style->glyphs->ellipsis));
            }
        }

        return $lines;
    }

    /**
     * Get the cursor's year's use of the income cap: a bar, the percent and what is left.
     *
     * @param int $width
     *
     * @return list<string>
     */
    protected function cap(int $width): array
    {
        $cursor = $this->quarters[$this->cursor] ?? null;
        $year = collect($this->overview['years'])->firstWhere('year', $cursor['year'] ?? null);

        if ($year === null) {
            return [];
        }

        $percent = (float) $year['cap']['percent'];
        $label = trans('terminal.app.panel.cap', ['year' => $year['year']]);
        $suffix = ' ' . trans('terminal.app.panel.percent', ['percent' => $year['cap']['percent']]);
        $barWidth = max(4, $width - Cells::width($suffix));
        $filled = (int) min($barWidth, round($barWidth * min(100.0, max(0.0, $percent)) / 100));
        $role = $percent >= 100 ? 'danger' : ($percent >= 80 ? 'warning' : 'accent');

        return [
            $this->style->dim($label),
            $this->style->color(str_repeat($this->style->glyphs->filled, $filled), $role)
                . $this->style->dim(str_repeat($this->style->glyphs->empty, $barWidth - $filled))
                . $suffix,
            $this->style->dim(trans('terminal.app.panel.cap_left', ['left' => $this->text->money($year['cap']['left'])])),
        ];
    }

    /**
     * Get what the selection received per currency.
     *
     * @param list<array<string, mixed>> $chosen
     * @param int $width
     *
     * @return list<string>
     */
    protected function received(array $chosen, int $width): array
    {
        $amounts = ReceivedAmounts::total(array_column($chosen, 'received'));
        $lines = [$this->style->dim(trans('terminal.app.panel.received'))];

        if ($amounts === []) {
            return [...$lines, trans('terminal.dash')];
        }

        foreach ($amounts as $amount) {
            $lines[] = $this->pair($amount['currency'], $this->text->money($amount['amount']), $width);
        }

        return $lines;
    }

    /**
     * Get the label of the deadlines and the selected quarters' deadlines from today on (a filed declaration's left
     * out), and the overdue ones, soonest first, each as its lines (wrapped under its label where the panel is narrow).
     *
     * @param list<array<string, mixed>> $chosen
     * @param int $width
     *
     * @return array{0: string, 1: list<list<string>>}
     */
    protected function deadlines(array $chosen, int $width): array
    {
        $today = (string) $this->overview['today'];
        $oneYear = count(array_unique(array_column($chosen, 'year'))) === 1;
        $items = [];

        foreach ($chosen as $quarter) {
            // Within one year (the title's) a quarter is named without it, which leaves the line room
            $name = str_replace(' ', "\u{00A0}", $this->text->quarter($quarter['quarter'], $oneYear ? null : $quarter['year']));

            if ($quarter['status'] === QuarterStatus::Overdue) {
                $items[] = [$quarter['due_at'], trans('terminal.app.panel.overdue', ['quarter' => $name]), 'danger'];
            }

            foreach (['declaration' => 'due_declaration', 'taxes' => 'due_taxes', 'esv' => 'due_esv'] as $key => $label) {
                if ($quarter['due'][$key] >= $today && !($key === 'declaration' && in_array($quarter['declaration'] ?? 'none', self::FILED, true))) {
                    $items[] = [$quarter['due'][$key], trans("terminal.app.panel.$label", ['quarter' => $name]), null];
                }
            }
        }

        usort($items, fn (array $first, array $second) => $first[0] <=> $second[0]);
        $label = $this->style->dim(trans('terminal.app.panel.due'));

        if ($items === []) {
            return [$label, [[trans('terminal.app.panel.nothing_due')]]];
        }

        // Where a deadline doesn't fit, it goes on under its label, past the date
        return [$label, array_map(function (array $item) use ($width) {
            [$date, $label, $role] = $item;
            $date = $this->text->date($date);

            return $this->style->flow([[$date . "\u{00A0}"], [' ' . $label, $role]], $width, Cells::width($date) + 2);
        }, $items)];
    }

    /**
     * Get a line of a label on the left and a value on the right.
     *
     * @param string $label
     * @param string $value
     * @param int $width
     *
     * @return string
     */
    protected function pair(string $label, string $value, int $width): string
    {
        return Cells::spread($label, $value, $width, $this->style->glyphs->ellipsis);
    }
}
