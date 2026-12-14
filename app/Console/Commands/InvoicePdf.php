<?php

namespace PryTax\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\InvoicesData;
use PryTax\Console\Terminal\NewInvoice;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalFiles;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class InvoicePdf.
 *
 * An invoice's PDF saved for the person (R5), as the invoice's page downloads it (`GET
 * profiles/{profile}/invoices/{id}/pdf`, through the app's own API, in-process): a read, so it works without changes
 * allowed. The invoice is named by its number (any case) or id, as `prytax:terminal --open=invoice:…` names it; a
 * draft is refused, saying to freeze it first. The file keeps the invoice's own name (the contract's template), never
 * over another file (`name (2).pdf`): run by the launcher (`./start invoice pdf …`), into the run's outbox, which the
 * launcher moves into the folder it was started from; otherwise into the folder it runs in (or
 * `storage/app/terminal/saved/`), the full path said on stderr. `--output` names a folder or a new file instead, `-`
 * writes the bytes to stdout and nothing else there.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:invoice:pdf
    {invoice : The invoice: its number (any case) or id}
    {--output= : A folder, or a file that doesn\'t exist yet, to write it to; - for stdout}
    {--user= : The e-mail of the user to act as; the terminal\'s acting user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}')]
#[Description('Save an invoice\'s PDF under its own file name, into the folder ./start was run from; --output=- for stdout')]
class InvoicePdf extends TerminalCommand
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do.
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', Invoice::class => 'viewAny'];

    /**
     * Save the PDF.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function readAs(TerminalSession $session): int
    {
        $named = trim((string) $this->argument('invoice'));
        $profile = $session->profile($this->option('profile'));
        $invoice = $session->read($profile, fn (Profile $model) => InvoicesData::find(app(InvoicesData::class)->make($model), $named))
            ?? throw new TerminalException(trans('terminal.errors.no_invoice', ['invoice' => $named]));

        if ($invoice['status'] === 'draft') {
            throw new TerminalException(trans('terminal.pdf.draft'));
        }

        $answer = $session->invoicePdf((int) $profile->id, (int) $invoice['id']);

        if (!$answer->ok() || $answer->file === null) {
            throw new TerminalException(NewInvoice::refusalOf($answer));
        }

        $output = $this->option('output');

        if ($output === '-') {
            $this->output->getOutput()->write($answer->file['bytes'], false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $this->saveFile(TerminalFiles::nameOf($answer->file['name'], $invoice['file_name'] ?? "{$invoice['number']}.pdf"), $answer->file['bytes'], $output);

        return self::SUCCESS;
    }
}
