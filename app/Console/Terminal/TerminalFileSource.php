<?php

namespace PryTax\Console\Terminal;

/**
 * Interface TerminalFileSource.
 *
 * What the full-screen app reads as a file for the person (R5): an invoice's PDF, through the app's own API, as the
 * invoice's page downloads it; a read, so changes needn't be allowed. `SessionSource` reads it through the session;
 * a source without it leaves `d` unanswered.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
interface TerminalFileSource
{
    /**
     * Get an invoice's PDF: the API's answer, a file's name, type and bytes when it is one (else a refusal).
     *
     * @param int $profile The ФОП's id.
     * @param int $invoice The invoice's id.
     *
     * @return ApiAnswer
     * @throws SessionEnded When the integration is turned off meanwhile.
     * @throws TerminalException
     */
    public function invoicePdf(int $profile, int $invoice): ApiAnswer;
}
