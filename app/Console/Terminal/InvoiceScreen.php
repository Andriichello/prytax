<?php

namespace PryTax\Console\Terminal;

use PryTax\Helpers\Decimal;

/**
 * Class InvoiceScreen.
 *
 * The body of an invoice (`Enter` on the list): a line of its number and status (and since when it is overdue); its
 * fields (client, contract, period, date, due date, the dates it was sent, paid or cancelled, the account it is paid
 * to, its PDF's file name); its items (each description wrapped, under it the quantity, price and amount); its totals
 * (the items' sum and the adjustment where there is one, the total, what was received, what is left while it is
 * open); and the receipts against it (and their refunds). Where it is taller than the window, the whole body scrolls
 * as one, its last line saying it goes on below. Nothing is cut but the client's name: the running text wraps, the
 * receipts give up the NBU rate where they don't fit, and a long file name is broken. The items' amounts and the
 * totals stand in one column, their numbers ending at the body's right edge (an item's amount, which has no currency,
 * is followed by the room of one); the body is at most `WIDTH` wide, so a wide window doesn't stretch it.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class InvoiceScreen
{
    /**
     * The widest the body is drawn, in cells: on a wider window it keeps this width instead of stretching.
     *
     * @var int
     */
    public const int WIDTH = 72;

    /**
     * The first line shown, after the body is drawn (kept in range).
     *
     * @var int
     */
    public int $offset;

    /**
     * The lines a page scrolls, after the body is drawn.
     *
     * @var int
     */
    public int $page = 1;

    /**
     * Whether the body is taller than the window, so it scrolls, after the body is drawn.
     *
     * @var bool
     */
    public bool $scrolls = false;

    /**
     * The text of the ФОП's invoices.
     *
     * @var InvoiceText
     */
    protected InvoiceText $text;

    /**
     * InvoiceScreen constructor.
     *
     * @param array<string, mixed> $invoice The invoice (`InvoiceData`).
     * @param int $offset The first line shown before.
     * @param Style $style
     */
    public function __construct(protected array $invoice, int $offset, protected Style $style)
    {
        $this->offset = $offset;
        $this->text = InvoiceText::of($invoice['profile']);
    }

    /**
     * Get the lines of the body: all of it where it fits; else the lines from the offset (kept in range) above a line
     * saying whether it goes on below the window.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    public function lines(int $width, int $height): array
    {
        $width = min($width, self::WIDTH);
        $body = [
            ...$this->heading($width),
            '',
            ...$this->fields($width),
            '',
            ...$this->items($width),
            '',
            ...$this->totals($width),
            '',
            ...$this->receipts($width),
        ];

        $this->scrolls = count($body) > $height;

        if (!$this->scrolls) {
            $this->offset = 0;
            $this->page = max(1, $height);

            return $this->fit($body, $width);
        }

        $this->page = max(1, $height - 1);
        $this->offset = max(0, min($this->offset, count($body) - $this->page));
        $below = $this->offset + $this->page < count($body);

        return $this->fit([
            ...array_slice($body, $this->offset, $this->page),
            $below ? $this->style->bold(trans('terminal.invoices.more_below')) : '',
        ], $width);
    }

    /**
     * Cut the lines to the width (only what is already narrower: the client's name has been shortened before).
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
     * Get the heading: the number, the status, and since when it is overdue.
     *
     * @param int $width
     *
     * @return list<string>
     */
    protected function heading(int $width): array
    {
        $invoice = $this->invoice;
        $parts = [
            [$this->text->fullNumber($invoice), 'bold'],
            [' · '],
            [$this->style->glyphs->dot, InvoiceText::role($invoice) ?? 'dim'],
            [' ' . trans("terminal.invoices.status.{$invoice['status']}")],
        ];

        if ($invoice['overdue_since'] !== null) {
            $parts[] = [' · '];
            $parts[] = [$this->text->status($invoice), 'danger'];
        }

        return $this->style->flow($parts, $width);
    }

    /**
     * Get the fields, a label and its value each, the values in a column (wrapped under it), or under their labels
     * where the column would be too narrow.
     *
     * @param int $width
     *
     * @return list<string>
     */
    protected function fields(int $width): array
    {
        $invoice = $this->invoice;
        $date = fn (?string $date) => $this->text->text->date($date);
        $fields = array_filter([
            'client' => $invoice['client']['name'],
            'contract' => $invoice['contract']['name'] ?? null,
            'period' => $this->text->period($invoice),
            'issued' => $date($invoice['issued_at']),
            'due' => $date($invoice['due_at']),
            'sent' => $invoice['sent_at'] === null ? null : $date($invoice['sent_at']),
            'paid' => $invoice['paid_at'] === null ? null : $date($invoice['paid_at']),
            'cancelled' => $invoice['cancelled_at'] === null ? null : $date($invoice['cancelled_at']),
            'account' => $invoice['account']['name'] ?? null,
            'file' => $invoice['file_name'],
        ], fn (?string $value) => $value !== null && $value !== '');

        $labels = array_map(fn (string $field) => trans("terminal.invoices.fields.$field"), array_combine(array_keys($fields), array_keys($fields)));
        $labelWidth = max(array_map(Cells::width(...), $labels));
        $column = $width - $labelWidth - 2;
        $beside = $column >= 24;
        $lines = [];

        foreach ($fields as $field => $value) {
            $valueWidth = $beside ? $column : $width - 2;
            $values = match ($field) {
                // A name may be shortened; a file name is broken, never cut; the rest wraps at words
                'client' => [$this->style->truncate($value, $valueWidth)],
                'file' => InvoiceText::fileLines($value, $valueWidth),
                default => $this->style->flow([[$value]], $valueWidth, 0),
            };
            $label = $this->style->dim(Cells::pad($labels[$field], $labelWidth));

            if (!$beside) {
                array_push($lines, $this->style->dim($labels[$field]), ...array_map(fn (string $line) => '  ' . $line, $values));

                continue;
            }

            foreach ($values as $index => $line) {
                $lines[] = ($index === 0 ? $label : str_repeat(' ', $labelWidth)) . '  ' . $line;
            }
        }

        return $lines;
    }

    /**
     * Get the items: the title, then each item's description (numbered, wrapped) and its quantity and price beside its
     * amount.
     *
     * @param int $width
     *
     * @return list<string>
     */
    protected function items(int $width): array
    {
        $lines = [$this->style->bold(trans('terminal.invoices.items'))];

        if ($this->invoice['items'] === []) {
            return [...$lines, $this->style->dim(trans('terminal.invoices.no_items'))];
        }

        $amountWidth = max(array_map(fn (array $item) => Cells::width($this->text->text->money($item['amount'])), $this->invoice['items']));
        // The room of the totals' currency after the amount, so that the numbers stand in the totals' column
        $currency = str_repeat(' ', Cells::width(' ' . $this->invoice['currency']));

        foreach ($this->invoice['items'] as $index => $item) {
            $number = ($index + 1) . '. ';
            $indent = Cells::width($number);
            $description = $this->style->flow([[$item['description']]], max(1, $width - $indent), 0);

            foreach ($description as $line => $text) {
                $lines[] = ($line === 0 ? $number : str_repeat(' ', $indent)) . $text;
            }

            $amount = Cells::pad($this->text->text->money($item['amount']), $amountWidth, true) . $currency;
            array_push($lines, ...$this->pair(str_repeat(' ', $indent) . $this->style->dim($this->text->quantity($item)), $amount, $width));
        }

        return $lines;
    }

    /**
     * Get the totals: the items' sum and the adjustment where there is one, the total, what was received, what is
     * left while it is open; their amounts aligned right at the body's edge, in the items' amounts' column.
     *
     * @param int $width
     *
     * @return list<string>
     */
    protected function totals(int $width): array
    {
        $invoice = $this->invoice;
        $currency = $invoice['currency'];
        $block = $width;
        $rows = [];

        if (!Decimal::of($invoice['adjustment_amount'])->isZero()) {
            $rows[] = [trans('terminal.invoices.subtotal'), $this->text->money($invoice['subtotal'], $currency)];
            $rows[] = [$invoice['adjustment_label'] ?: trans('terminal.invoices.adjustment'), $this->text->money($invoice['adjustment_amount'], $currency)];
        }

        $rows[] = [trans('terminal.invoices.total'), $this->style->bold($this->text->money($invoice['total'], $currency))];
        $rows[] = [trans('terminal.invoices.received'), $this->text->money($invoice['received'], $currency)];

        if ($invoice['outstanding'] !== null) {
            $rows[] = [trans('terminal.invoices.outstanding'), $this->text->money($invoice['outstanding'], $currency)];
        }

        $lines = [];

        foreach ($rows as [$label, $value]) {
            array_push($lines, ...$this->pair($label, $value, $block));
        }

        return $lines;
    }

    /**
     * Get the receipts: the title, the headings and a line per receipt (a refund marked), oldest first; without the
     * NBU rate where it doesn't fit.
     *
     * @param int $width
     *
     * @return list<string>
     */
    protected function receipts(int $width): array
    {
        $title = $this->style->bold(trans('terminal.invoices.receipts'));

        if ($this->invoice['receipts'] === []) {
            return [$title, $this->style->dim(trans('terminal.invoices.no_receipts'))];
        }

        $headers = array_map(fn (string $column) => trans("terminal.invoices.receipt_columns.$column"), ['date', 'amount', 'rate', 'uah']);
        $rows = array_map(fn (array $receipt) => [
            $this->text->text->date($receipt['date']),
            $this->text->money($receipt['amount'], $receipt['currency']),
            $receipt['nbu_rate'],
            $this->text->text->money($receipt['uah_amount']) . ($receipt['kind'] === 'refund' ? ' (' . trans('terminal.invoices.refund') . ')' : ''),
        ], $this->invoice['receipts']);
        $widths = [];

        foreach ([$headers, ...$rows] as $row) {
            foreach ($row as $index => $cell) {
                $widths[$index] = max($widths[$index] ?? 0, Cells::width($cell));
            }
        }

        $columns = array_sum($widths) + 6 <= $width ? [0, 1, 2, 3] : [0, 1, 3];
        $line = fn (array $row) => implode('  ', array_map(fn (int $index) => Cells::pad($row[$index], $widths[$index], $index > 0), $columns));

        return [$title, $this->style->dim($line($headers)), ...array_map($line, $rows)];
    }

    /**
     * Get a label on the left and a value on the right, on one line where both fit, else the value under the label,
     * aligned right: neither is cut.
     *
     * @param string $label
     * @param string $value
     * @param int $width
     *
     * @return list<string>
     */
    protected function pair(string $label, string $value, int $width): array
    {
        if (Cells::width($label) + 1 + Cells::width($value) <= $width) {
            return [Cells::spread($label, $value, $width)];
        }

        return [$label, Cells::pad($value, $width, true)];
    }
}
