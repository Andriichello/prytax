<?php

namespace PryTax\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\ApiAnswer;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\FormCancelled;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\InvoiceText;
use PryTax\Console\Terminal\NewInvoice;
use PryTax\Console\Terminal\NewInvoiceForm;
use PryTax\Console\Terminal\OverviewData;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalFiles;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class InvoiceNew.
 *
 * A ФОП's monthly invoice in one command (R4, design §5): one line from a contract, the hours at its rate for the
 * month (`--hours`), or the amount where it gives none (`--amount`), everything else as the web app's form starts it
 * (`NewInvoice`), created as a draft through the app's own API, and frozen with `--freeze`. The client and contract
 * are named by id or part of a name (the only one by default), the month by `--period` (the one before this month by
 * default). On a terminal it asks what its options don't give, shows the summary (the number the freeze would give,
 * the total, the due date, the account) and asks before writing (`--yes` doesn't); without one (piped,
 * `--no-interaction`, `--json`) it needs every value the contract needs and `--yes`, and writes nothing without it.
 * `--json` prints the API's answer (its `data`) on one line. A refusal exits 1 with the API's message on stderr; so
 * does a write while the integration doesn't allow changes, and, before anything is read, a role that may not create
 * invoices. A client the terminal can't invoice is refused as soon as it is named (or is the only one), and a month
 * before the contract's start or more than twelve months ahead is refused. `--pdf` (with `--freeze`) saves the frozen invoice's PDF
 * as `prytax:invoice:pdf` does: into the folder `./start` was run from, under the invoice's own file name.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:invoice:new
    {--client= : The client: its id or part of its name; the only one by default}
    {--contract= : The client\'s contract: its id or part of its name; the only one by default}
    {--period= : The month, such as 2026-11; the one before this month by default}
    {--hours= : The hours, for an hourly contract, such as 86.5}
    {--amount= : The amount, for a contract without a rate, such as 1200}
    {--freeze : Freeze the draft too: it gets its number and its PDF}
    {--pdf : Save the frozen invoice\'s PDF too, as prytax:invoice:pdf does; needs --freeze}
    {--yes : Write without asking; needed without a terminal}
    {--user= : The e-mail of the user to act as; the terminal\'s acting user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}
    {--json : The API\'s answer (its data) as JSON, on one line}')]
#[Description('Create a ФОП\'s monthly invoice from a contract: the hours at its rate, or an amount; frozen with --freeze')]
class InvoiceNew extends TerminalCommand
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do (the write is the API's to allow).
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', Invoice::class => 'viewAny'];

    /**
     * The options for the fields of a 422's messages.
     *
     * @var array<string, string>
     */
    protected const array OPTIONS = ['client' => '--client', 'contract' => '--contract', 'month' => '--period'];

    /**
     * The month of `--period`, or null.
     *
     * @var CarbonImmutable|null
     */
    protected ?CarbonImmutable $month = null;

    /**
     * The quantity of `--hours` or `--amount`, and which of them gave it, or nulls.
     *
     * @var array{0: string|null, 1: string|null}
     */
    protected array $quantity = [null, null];

    /**
     * Refuse a month, hours or an amount, which isn't one, and both hours and an amount.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        [$this->month, $this->quantity] = [null, [null, null]];

        if ($this->option('pdf') && !$this->option('freeze')) {
            throw new TerminalException(trans('terminal.pdf.needs_freeze'));
        }
        $period = trim((string) $this->option('period'));

        if ($period !== '') {
            $this->month = NewInvoice::monthOf($period) ?? throw new TerminalException(trans('terminal.errors.month', ['month' => $period]));
        }

        $hours = trim((string) $this->option('hours'));
        $amount = trim((string) $this->option('amount'));

        if ($hours !== '' && $amount !== '') {
            throw new TerminalException(trans('terminal.errors.hours_and_amount'));
        }

        foreach (['hours' => $hours, 'amount' => $amount] as $kind => $value) {
            if ($value !== '') {
                $this->quantity = [NewInvoice::quantityOf($value) ?? throw new TerminalException(trans('terminal.errors.quantity', ['value' => $value])), $kind];
            }
        }
    }

    /**
     * Create the invoice.
     *
     * @param TerminalSession $session
     *
     * @return int
     * @throws TerminalException
     */
    protected function readAs(TerminalSession $session): int
    {
        if (!$session->allowsWrites()) {
            throw new TerminalException(trans('terminal.errors.read_only'));
        }

        $session->mayWrite('create', Invoice::class, 'create_invoice');
        $new = new NewInvoice($session, $session->profile($this->option('profile')));
        $given = $this->given($new);

        if ($this->isOnTerminal()) {
            try {
                [, $answer] = FormPrompts::run(fn () => (new NewInvoiceForm($new, $given, !$this->option('yes'), (bool) $this->option('freeze')))->run());
            } catch (FormCancelled) {
                $this->output->getErrorStyle()->writeln(trans('terminal.form.not_written'), OutputInterface::OUTPUT_RAW);

                return self::FAILURE;
            }
        } else {
            $plan = $this->planOf($new, $given);

            if (!$this->option('json')) {
                $this->printSummary($new, $plan);
            }

            if (!$this->option('yes')) {
                throw new TerminalException(trans('terminal.errors.needs_yes'));
            }

            $answer = $new->create($plan);
        }

        if (!$answer->ok()) {
            throw new TerminalException($this->refusalOf($answer));
        }

        return $this->created($new, (array) $answer->data());
    }

    /**
     * Say the draft created, freeze it when asked, and print the last answer's data with `--json`.
     *
     * @param NewInvoice $new
     * @param array<string, mixed> $draft
     *
     * @return int
     * @throws TerminalException
     */
    protected function created(NewInvoice $new, array $draft): int
    {
        $number = InvoiceText::draftNumber($draft['number_preview'] ?? null);

        if (!$this->option('json')) {
            $this->printLines([trans('terminal.new_invoice.created', ['number' => $number, 'id' => $draft['id']])]);
        }

        if (!$this->option('freeze')) {
            if ($this->option('json')) {
                $this->printJson($draft);
            }

            return self::SUCCESS;
        }

        $frozen = $new->freeze((int) $draft['id']);

        if (!$frozen->ok()) {
            if ($this->option('json')) {
                $this->printJson($draft);
            }

            throw new TerminalException(trans('terminal.new_invoice.not_frozen', ['number' => $number, 'id' => $draft['id'], 'message' => $this->refusalOf($frozen)]));
        }

        if ($this->option('json')) {
            $this->printJson((array) $frozen->data());
        } else {
            $this->printLines([trans('terminal.new_invoice.frozen', ['number' => $frozen->data()['number'] ?? $number])]);
        }

        if ($this->option('pdf')) {
            $this->savePdf($new, (array) $frozen->data());
        }

        return self::SUCCESS;
    }

    /**
     * Save the frozen invoice's PDF, as `prytax:invoice:pdf` does; a refusal says the invoice is frozen all the same.
     *
     * @param NewInvoice $new
     * @param array<string, mixed> $frozen
     *
     * @return void
     * @throws TerminalException
     */
    protected function savePdf(NewInvoice $new, array $frozen): void
    {
        $number = (string) ($frozen['number'] ?? $frozen['id']);

        try {
            $answer = $new->pdf((int) $frozen['id']);

            if (!$answer->ok() || $answer->file === null) {
                throw new TerminalException(NewInvoice::refusalOf($answer));
            }

            $this->saveFile(TerminalFiles::nameOf($answer->file['name'], "$number.pdf"), $answer->file['bytes']);
        } catch (TerminalException $exception) {
            throw new TerminalException(trans('terminal.pdf.not_saved_after', ['number' => $number, 'message' => $exception->getMessage()]));
        }
    }

    /**
     * Get what the options give: the client, its contract, the month, the quantity and which option gave it.
     *
     * @param NewInvoice $new
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    protected function given(NewInvoice $new): array
    {
        $given = [];
        $client = trim((string) $this->option('client'));
        $contract = trim((string) $this->option('contract'));

        if ($client !== '') {
            $given['client'] = $new->client($client);
            $new->assertInvoiceable($given['client']);

            if ($contract !== '') {
                $given['contract'] = $new->contract($given['client'], $contract);
            }
        }

        if ($this->month !== null) {
            $given['month'] = $this->month;
        }

        if ($this->quantity[0] !== null) {
            [$given['quantity'], $given['kind']] = $this->quantity;
        }

        return $given;
    }

    /**
     * Get the plan of the draft without a terminal: every value the contract needs given, or the only client and
     * contract; the month before this one by default.
     *
     * @param NewInvoice $new
     * @param array<string, mixed> $given
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    protected function planOf(NewInvoice $new, array $given): array
    {
        $clients = $new->clients();
        $client = $given['client'] ?? match (count($clients)) {
            0 => throw new TerminalException(trans('terminal.new_invoice.no_clients')),
            1 => $clients[0],
            default => throw new TerminalException(trans('terminal.errors.name_client', ['clients' => implode(', ', array_map(fn (array $client) => "#{$client['id']} {$client['name']}", $clients))])),
        };
        $new->assertInvoiceable($client);
        $contract = $given['contract'] ?? $new->contract($client, null);
        $month = $given['month'] ?? NewInvoice::defaultMonth();
        $new->assertMonth($contract, $month);
        $defaults = $new->defaults($client, $contract, $month);
        $hourly = ($defaults['hourly_rate'] ?? null) !== null;

        if (($given['kind'] ?? null) !== ($hourly ? 'hours' : 'amount')) {
            throw new TerminalException(trans($hourly ? 'terminal.errors.need_hours' : 'terminal.errors.need_amount'));
        }

        return $new->plan($client, $contract, $month, $defaults, $given['quantity']);
    }

    /**
     * Print the plan's summary under the ФОП's header.
     *
     * @param NewInvoice $new
     * @param array<string, mixed> $plan
     *
     * @return void
     */
    protected function printSummary(NewInvoice $new, array $plan): void
    {
        $summary = $new->summary($plan);
        $width = max(array_map(fn (array $row) => Cells::width($row[0]), $summary));

        $this->printLines([
            $this->headerOf(OverviewData::profileOf($new->profile), trans('terminal.new_invoice.heading')),
            '',
            ...array_map(fn (array $row) => '  ' . Cells::pad($row[0], $width) . '  ' . $row[1], $summary),
            '',
        ]);
    }

    /**
     * Get a refusal's message: a 422's messages each after the option it is of, else the API's message.
     *
     * @param ApiAnswer $answer
     *
     * @return string
     */
    protected function refusalOf(ApiAnswer $answer): string
    {
        if ($answer->status !== 422 || $answer->errors() === []) {
            return NewInvoice::refusalOf($answer);
        }

        $lines = [];

        foreach ($answer->errors() as $key => $messages) {
            $field = NewInvoice::fieldOf((string) $key);
            $option = $field === 'quantity' ? '--' . ($this->quantity[1] ?? 'hours') : (self::OPTIONS[$field] ?? (string) $key);

            foreach ($messages as $message) {
                $lines[] = "$option: $message";
            }
        }

        return implode(PHP_EOL, $lines);
    }
}
