<?php

namespace PryTax\Console\Terminal;

/**
 * Class PlainInvoices.
 *
 * The invoices (`InvoicesData`) as plain text, which `prytax:invoices` prints: a row per year and under it a row per
 * invoice, newest first: number, client, period, date, total, currency, status in words, due date, received and what
 * is left to pay (a dash where nothing is owed); or a line saying there are none.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class PlainInvoices
{
    /**
     * Get the lines of the table (the header line is the command's).
     *
     * @param array{profile: array<string, mixed>, years: list<array{year: int, invoices: list<array<string, mixed>>}>} $data
     *
     * @return list<string>
     */
    public static function lines(array $data): array
    {
        if ($data['years'] === []) {
            return [trans('terminal.invoices.none')];
        }

        $text = InvoiceText::of($data['profile']);
        $rows = [];
        $shared = InvoiceText::sharedPreviews(array_merge(...array_map(fn (array $year) => $year['invoices'], $data['years'])));

        foreach ($data['years'] as $year) {
            $rows[] = [(string) $year['year']];

            foreach ($year['invoices'] as $invoice) {
                $rows[] = [
                    // A draft's preview number stands as it is, the status saying it is a draft; none where drafts share it
                    '  ' . $text->number($invoice, $shared),
                    $invoice['client']['name'],
                    $text->period($invoice),
                    $text->text->date($invoice['issued_at']),
                    $text->text->money($invoice['total']),
                    $invoice['currency'],
                    $text->status($invoice),
                    $text->text->date($invoice['due_at']),
                    $text->text->money($invoice['received']),
                    $text->text->money($invoice['outstanding']),
                ];
            }
        }

        $headers = array_map(
            fn (string $column) => trans("terminal.invoices.columns.$column"),
            ['number', 'client', 'period', 'issued', 'total', 'currency', 'status', 'due', 'received', 'outstanding'],
        );

        return PlainTable::lines($headers, $rows, [4, 8, 9]);
    }
}
