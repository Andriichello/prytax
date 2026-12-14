<?php

namespace PryTax\Console\Terminal;

/**
 * Interface TerminalWriter.
 *
 * What the full-screen app writes through (R3): whether changes are allowed (as of the integration's last read), a
 * write through the app's own API, in-process, as the session's user, a ФОП's new invoice and new receipt, and its
 * quarters' taxes paid and declarations filed.
 * `SessionSource` writes through the session; a source without it leaves the app read-only.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
interface TerminalWriter
{
    /**
     * Determine whether the integration allowed changes when it was last read.
     *
     * @return bool
     */
    public function allowsWrites(): bool;

    /**
     * Write through the API, and get its answer (a refusal too).
     *
     * @param string $method `POST`, `PUT`, `PATCH` or `DELETE`.
     * @param string $path Under `/api/`, such as `profiles/1/invoices/7/freeze`.
     * @param array<string, mixed>|null $body
     *
     * @return ApiAnswer
     * @throws SessionEnded When the integration is turned off meanwhile.
     * @throws TerminalException When changes aren't allowed (any more).
     */
    public function write(string $method, string $path, ?array $body = null): ApiAnswer;

    /**
     * Get the new invoice of a ФОП.
     *
     * @param int $profile The ФОП's id.
     *
     * @return NewInvoice
     * @throws TerminalException
     */
    public function newInvoice(int $profile): NewInvoice;

    /**
     * Get the new receipt of a ФОП.
     *
     * @param int $profile The ФОП's id.
     *
     * @return NewReceipt
     * @throws TerminalException
     */
    public function newReceipt(int $profile): NewReceipt;

    /**
     * Get the writes of a ФОП's quarters: tax lines paid or undone, declarations filed.
     *
     * @param int $profile The ФОП's id.
     *
     * @return QuarterTaxes
     * @throws TerminalException
     */
    public function taxes(int $profile): QuarterTaxes;
}
