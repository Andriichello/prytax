<?php

namespace PryTax\Console\Terminal;

/**
 * Class InvoicePanel.
 *
 * The list's side panel, which describes the selected invoice: its number and status, its client, its items (each
 * description wrapped, under it the quantity, price and amount), its total, what was received against it and what is
 * left to pay while it is open, and its PDF's file name (broken, never cut, where it is longer than the panel). Where
 * the panel is taller than the window, the items are cut with a line saying how many more there are, then left out,
 * then the file name and the client; the number and the totals stay.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class InvoicePanel
{
    /**
     * The text of the ФОП's invoices.
     *
     * @var InvoiceText
     */
    protected InvoiceText $text;

    /**
     * InvoicePanel constructor.
     *
     * @param array<string, mixed> $invoice An invoice of `InvoicesData`.
     * @param array<string, mixed> $profile The ФОП, as its data describes it.
     * @param Style $style
     */
    public function __construct(protected array $invoice, array $profile, protected Style $style)
    {
        $this->text = InvoiceText::of($profile);
    }

    /**
     * Get the lines of the panel, fitted to the height.
     *
     * @param int $width
     * @param int $height
     *
     * @return list<string>
     */
    public function lines(int $width, int $height): array
    {
        $invoice = $this->invoice;
        $title = $this->style->flow([
            [$this->text->fullNumber($invoice), 'bold'],
            [' · '],
            [$this->style->glyphs->dot, InvoiceText::role($invoice) ?? 'dim'],
            [' ' . $this->text->status($invoice)],
        ], $width);
        $client = [$this->style->truncate($invoice['client']['name'], $width)];
        $totals = $this->totals($width);
        $file = $invoice['file_name'] === null ? [] : [
            $this->style->dim(trans('terminal.invoices.fields.file')),
            ...InvoiceText::fileLines($invoice['file_name'], $width),
        ];
        $items = array_map(fn (array $item) => $this->item($item, $width), $invoice['items']);
        $label = $this->style->dim(trans('terminal.invoices.items'));

        // Where it doesn't fit, the items are cut (saying how many more), then left out; then the file, the client
        foreach ([[true, true, true], [false, true, true], [false, false, true], [false, false, false]] as [$withItems, $withFile, $withClient]) {
            $fixed = $this->joined([$title, $withClient ? $client : [], $totals, $withFile ? $file : []]);
            $listed = $withItems ? $this->fitted($label, $items, $height - count($fixed) - 1) : [];

            if ($withItems && $listed === []) {
                continue;
            }

            $lines = $this->joined([$title, $withClient ? $client : [], $listed, $totals, $withFile ? $file : []]);

            if (count($lines) <= $height) {
                break;
            }
        }

        return array_map(fn (string $line) => $this->style->truncate($line, $width), array_slice($lines, 0, $height));
    }

    /**
     * Get the totals: the total, what was received, and what is left while it is open.
     *
     * @param int $width
     *
     * @return list<string>
     */
    protected function totals(int $width): array
    {
        $currency = $this->invoice['currency'];
        $lines = [
            ...$this->pair(trans('terminal.invoices.total'), $this->style->bold($this->text->money($this->invoice['total'], $currency)), $width),
            ...$this->pair(trans('terminal.invoices.received'), $this->text->money($this->invoice['received'], $currency), $width),
        ];

        if ($this->invoice['outstanding'] !== null) {
            array_push($lines, ...$this->pair(trans('terminal.invoices.outstanding'), $this->text->money($this->invoice['outstanding'], $currency), $width));
        }

        return $lines;
    }

    /**
     * Get an item's lines: its description wrapped, then its quantity and price beside its amount.
     *
     * @param array{description: string, quantity: string, unit: string, unit_price: string, amount: string} $item
     * @param int $width
     *
     * @return list<string>
     */
    protected function item(array $item, int $width): array
    {
        return [
            ...$this->style->flow([[$item['description']]], $width),
            ...$this->pair('  ' . $this->style->dim($this->text->quantity($item)), $this->text->text->money($item['amount']), $width),
        ];
    }

    /**
     * Get the label and the items, which fit in at most `rows` lines, with a line saying how many more there are where
     * any is left out; none where not even one fits with it.
     *
     * @param string $label
     * @param list<list<string>> $items
     * @param int $rows
     *
     * @return list<string>
     */
    protected function fitted(string $label, array $items, int $rows): array
    {
        if ($items === []) {
            return $rows >= 2 ? [$label, $this->style->dim(trans('terminal.invoices.no_items'))] : [];
        }

        $lines = [$label];

        foreach ($items as $index => $item) {
            $more = count($items) - $index - 1;

            if (count($lines) + count($item) + ($more > 0 ? 1 : 0) > $rows) {
                if ($index === 0) {
                    return [];
                }

                return [...$lines, $this->style->dim(trans('terminal.invoices.more_items', ['count' => count($items) - $index]))];
            }

            array_push($lines, ...$item);
        }

        return $lines;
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
