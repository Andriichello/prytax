<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;

/**
 * Class InvoiceText.
 *
 * How the terminal writes an invoice (`InvoicesData`, `InvoiceData`), in the current language: its number (or «без
 * номера», also for a draft whose preview another draft shows too), its status in words («чернетка», «готовий», «надіслано», «сплачено», «скасовано», or «прострочено з …»
 * while it is unpaid past its due date) and the colour of its dot, its period (a whole month as `10.2026`, else its
 * dates), an item's quantity and price, and an amount with its currency.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class InvoiceText
{
    /**
     * The colour of each status's dot (none for a draft and a cancelled invoice, whose dot is dim).
     *
     * @var array<string, string>
     */
    public const array STATUS_ROLES = [
        'ready' => 'accent',
        'sent' => 'warning',
        'paid' => 'success',
        'overdue' => 'danger',
    ];

    /**
     * InvoiceText constructor.
     *
     * @param TerminalText $text
     */
    public function __construct(public readonly TerminalText $text) {}

    /**
     * Get the text of a ФОП's invoices, as their data describes the ФОП.
     *
     * @param array{money_format?: string|null} $profile
     *
     * @return self
     */
    public static function of(array $profile): self
    {
        return new self(TerminalText::of($profile));
    }

    /**
     * Write the invoice's number, or «без номера»; also for a draft whose preview another draft of the list shows too
     * (the next number is one, whichever draft is frozen first takes it).
     *
     * @param array{number: string|null, is_preview?: bool} $invoice
     * @param list<string> $shared The preview numbers that more than one draft shows (`sharedPreviews()`).
     *
     * @return string
     */
    public function number(array $invoice, array $shared = []): string
    {
        if (($invoice['is_preview'] ?? false) && in_array($invoice['number'], $shared, true)) {
            return trans('terminal.invoices.no_number');
        }

        return $invoice['number'] ?? trans('terminal.invoices.no_number');
    }

    /**
     * Get the preview numbers that more than one of the invoices shows.
     *
     * @param list<array{number: string|null, is_preview: bool}> $invoices
     *
     * @return list<string>
     */
    public static function sharedPreviews(array $invoices): array
    {
        $previews = array_filter(array_map(fn (array $invoice) => $invoice['is_preview'] ? $invoice['number'] : null, $invoices), 'is_string');

        return array_map('strval', array_keys(array_filter(array_count_values($previews), fn (int $count) => $count > 1)));
    }

    /**
     * Write the invoice's number for a title or a message: a draft's preview written out, «чернетка, наступний номер
     * BL-2026-11-30-14» ("a draft, next number …"), or «чернетка» where there is no number to preview; else its
     * number. A table shows `number()` instead, beside the status.
     *
     * @param array{number: string|null, is_preview: bool} $invoice
     *
     * @return string
     */
    public function fullNumber(array $invoice): string
    {
        return $invoice['is_preview'] ? self::draftNumber($invoice['number']) : $this->number($invoice);
    }

    /**
     * Write a draft's preview number for a title or a message: «чернетка, наступний номер BL-2026-11-30-14», or
     * «чернетка» without one.
     *
     * @param string|null $number
     *
     * @return string
     */
    public static function draftNumber(?string $number): string
    {
        return $number === null || $number === '' ? trans('terminal.invoices.draft') : trans('terminal.invoices.next', ['number' => $number]);
    }

    /**
     * Write the invoice's status in words: «прострочено з 20.11.2026» (or, short, «прострочено») while it is overdue.
     *
     * @param array{status: string, overdue_since: string|null} $invoice
     * @param bool $short
     *
     * @return string
     */
    public function status(array $invoice, bool $short = false): string
    {
        if ($invoice['overdue_since'] !== null) {
            return $short
                ? trans('terminal.invoices.overdue_short')
                : trans('terminal.invoices.overdue', ['date' => $this->text->date($invoice['overdue_since'])]);
        }

        return trans("terminal.invoices.status.{$invoice['status']}");
    }

    /**
     * Get the colour of the invoice's dot, or null for a dim one.
     *
     * @param array{status: string, overdue_since: string|null} $invoice
     *
     * @return string|null
     */
    public static function role(array $invoice): ?string
    {
        return self::STATUS_ROLES[$invoice['overdue_since'] !== null ? 'overdue' : $invoice['status']] ?? null;
    }

    /**
     * Get the invoice's dot in its colour (dim without one).
     *
     * @param array{status: string, overdue_since: string|null} $invoice
     * @param Style $style
     *
     * @return string
     */
    public static function dot(array $invoice, Style $style): string
    {
        $role = self::role($invoice);

        return $role === null ? $style->dim($style->glyphs->dot) : $style->color($style->glyphs->dot, $role);
    }

    /**
     * Write the invoice's period: a whole month as `10.2026` (`2026-10`), else its first and last day.
     *
     * @param array{period_start: string, period_end: string} $invoice
     *
     * @return string
     */
    public function period(array $invoice): string
    {
        $start = CarbonImmutable::parse($invoice['period_start']);
        $end = CarbonImmutable::parse($invoice['period_end']);

        if ($start->day === 1 && $end->isSameMonth($start) && $end->day === $end->daysInMonth) {
            return trans('terminal.invoices.month', ['month' => $start->format('m'), 'year' => $start->format('Y')]);
        }

        return trans('terminal.invoices.span', ['from' => $this->text->date($invoice['period_start']), 'to' => $this->text->date($invoice['period_end'])]);
    }

    /**
     * Write an amount with its currency, such as `3 892.50 USD`, or a dash for none.
     *
     * @param string|null $amount
     * @param string $currency
     *
     * @return string
     */
    public function money(?string $amount, string $currency): string
    {
        return $amount === null ? trans('terminal.dash') : $this->text->money($amount) . ' ' . $currency;
    }

    /**
     * Write an item's quantity and price, such as `86.5 год × 45.00`.
     *
     * @param array{quantity: string, unit: string, unit_price: string} $item
     *
     * @return string
     */
    public function quantity(array $item): string
    {
        $quantity = str_contains($item['quantity'], '.') ? rtrim(rtrim($item['quantity'], '0'), '.') : $item['quantity'];
        $unit = trans("terminal.invoices.units.{$item['unit']}");

        return trim($quantity . ' ' . (str_starts_with($unit, 'terminal.') ? '' : $unit)) . ' × ' . $this->text->money($item['unit_price']);
    }

    /**
     * Break a file name into lines of at most the width, after a `_`, `-`, `.` or space where it can, else within a
     * word: every character is shown, none is cut.
     *
     * @param string $name
     * @param int $width
     *
     * @return list<string>
     */
    public static function fileLines(string $name, int $width): array
    {
        $width = max(1, $width);
        $lines = [];

        while (mb_strwidth($name) > $width) {
            $head = mb_strimwidth($name, 0, $width);
            $break = max(array_map(fn (string $mark) => (int) mb_strrpos($head, $mark), ['_', '-', '.', ' ']));
            $length = $break > 0 ? $break + 1 : mb_strlen($head);
            $lines[] = rtrim(mb_substr($name, 0, $length));
            $name = ltrim(mb_substr($name, $length));
        }

        return [...$lines, $name];
    }
}
