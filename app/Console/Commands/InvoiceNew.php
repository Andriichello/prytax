<?php

namespace PryTax\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\ApiAnswer;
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
 * A ФОП's monthly invoice in one command (R4, design §5, fix plan 1 session 1b), made in one of two ways
 * (`NewInvoice`): **as the last one** (`--as-last`, and the default when it is the only way: a client with work
 * types), the lines of the client's last invoice under the contract, each hour line's hours by `--hours` and each
 * fixed line's amount by `--amount`, repeated one per line of the kind in the lines' order (`--hours=0` leaves a line
 * out), and `--description` repeated one per line of any kind in the lines' order (optional; empty keeps a line's
 * own); or **one line** (the default otherwise), the hours at the contract's rate for the month (one `--hours`), or
 * the amount where it gives none (one `--amount`). Everything else as the web app's form starts it, created as a
 * draft through the app's own API, and frozen with `--freeze`. The client and contract
 * are named by id or part of a name (the only one by default), the month by `--period` (as the last one, the month
 * after the last one's period, never later than this month; else the one before this month, by default). On a terminal it asks what its options don't give (the way, where both are possible and no value is
 * given), shows the summary (every line, the total, the number the freeze would give, the due date, the account, the client's
 * invoices that already cover the month) and
 * asks before writing (`--yes` doesn't); without one (piped, `--no-interaction`, `--json`) it needs every value the
 * way needs (each line's) and `--yes`, and writes nothing without it; the summary it prints numbers the lines and says
 * which option gave each one's value (`--hours #2`).
 * `--json` prints the API's answer (its `data`) on one line. A refusal exits 1 with the API's message on stderr; so
 * does a write while the integration doesn't allow changes, and, before anything is read, a role that may not create
 * invoices. A client the terminal can't invoice is refused as soon as it is named (or is the only one), a last invoice
 * it can't repeat before anything else, and a month before the contract's start, beginning after its end or more than
 * twelve months ahead is refused. `--pdf` (with `--freeze`) saves the frozen invoice's PDF
 * as `prytax:invoice:pdf` does: into the folder `./start` was run from, under the invoice's own file name.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:invoice:new
    {--client= : The client: its id or part of its name; the only one by default}
    {--contract= : The client\'s contract: its id or part of its name; the only one by default}
    {--period= : The month, such as 2026-11; by default the month after the last invoice\'s period when repeating it (never later than this month), else the one before this month}
    {--as-last : Repeat the lines of the client\'s last invoice under the contract; the default when it is the only way}
    {--hours=* : The hours: one line\'s (an hourly contract), or with --as-last one per hour line in the lines\' order (--hours=80 --hours=6.5; 0 leaves a line out)}
    {--amount=* : The amount: one line\'s (a contract without a rate), or with --as-last one per fixed line in the lines\' order}
    {--description=* : With --as-last: one per line in the lines\' order (hour and fixed lines alike, as the summary numbers them); empty keeps a line\'s own}
    {--freeze : Freeze the draft too: it gets its number and its PDF}
    {--pdf : Save the frozen invoice\'s PDF too, as prytax:invoice:pdf does; needs --freeze}
    {--yes : Write without asking; needed without a terminal}
    {--user= : The e-mail of the user to act as; the terminal\'s acting user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}
    {--json : The API\'s answer (its data) as JSON, on one line}')]
#[Description('Create a ФОП\'s monthly invoice: the lines of the client\'s last one (--as-last), or one line of a contract\'s hours or an amount; frozen with --freeze')]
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
     * The values of `--hours`, `--amount` and `--description`, in their order.
     *
     * @var array{hours: list<string>, amount: list<string>, descriptions: list<string>}
     */
    protected array $values = ['hours' => [], 'amount' => [], 'descriptions' => []];

    /**
     * The plan sent without a terminal, which tells a 422's line its option.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $plan = null;

    /**
     * Refuse a month, hours or an amount, which isn't one (a line's `0` or nothing leaves it out).
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        [$this->month, $this->plan] = [null, null];
        $this->values = ['hours' => [], 'amount' => [], 'descriptions' => array_map(fn ($value) => (string) $value, (array) $this->option('description'))];

        if ($this->option('pdf') && !$this->option('freeze')) {
            throw new TerminalException(trans('terminal.pdf.needs_freeze'));
        }
        $period = trim((string) $this->option('period'));

        if ($period !== '') {
            $this->month = NewInvoice::monthOf($period) ?? throw new TerminalException(trans('terminal.errors.month', ['month' => $period]));
        }

        foreach (['hours', 'amount'] as $kind) {
            foreach ((array) $this->option($kind) as $value) {
                $value = trim((string) $value);
                $this->values[$kind][] = NewInvoice::lineValueOf($value) === false ? throw new TerminalException(trans('terminal.errors.quantity', ['value' => $value])) : $value;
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

        if ($this->option('as-last')) {
            $given['way'] = NewInvoice::AS_LAST;
        }

        return [...$given, ...$this->values];
    }

    /**
     * Get the plan of the draft without a terminal: every value the contract needs given, or the only client and
     * contract; the month by default as the form fills it in (`NewInvoice::defaultMonth()`).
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
        $new->assertContract($client, $contract);
        $ways = $new->ways($client, $contract);
        $way = match (true) {
            ($given['way'] ?? null) === NewInvoice::AS_LAST => in_array(NewInvoice::AS_LAST, $ways, true) ? NewInvoice::AS_LAST : throw new TerminalException(trans('terminal.errors.no_template')),
            count($ways) === 1 => $ways[0],
            default => NewInvoice::ONE_LINE,
        };
        $template = $way === NewInvoice::AS_LAST ? (array) $new->template($contract) : null;

        // A last invoice the terminal can't repeat is refused before anything else
        if ($template !== null) {
            $new->assertRepeatable($template);
        }

        $month = $given['month'] ?? NewInvoice::defaultMonth(template: $template);
        $new->assertMonth($contract, $month);

        if ($template !== null) {
            $defaults = $new->defaults($client, $contract, $month, NewInvoice::AS_LAST);
            $lines = $new->lines($template, $defaults, $month);
            $values = $new->valuesOf($template, $lines, $given['hours'], $given['amount'])
                ?? throw new TerminalException(trans('terminal.errors.line_values', ['number' => $template['number'] ?? "#{$template['id']}", 'hours' => count(array_keys(array_column($lines, 'kind'), 'hours')), 'amounts' => count(array_keys(array_column($lines, 'kind'), 'amount'))]));
            $kept = array_map(fn (string $value) => NewInvoice::lineValueOf($value) ?: null, $values);

            if (array_filter($kept) === []) {
                throw new TerminalException(trans('terminal.errors.no_lines'));
            }

            return $this->plan = $new->linesPlan($client, $contract, $month, $defaults, $template, $lines, $kept, $new->descriptionsOf($template, $lines, $given['descriptions']));
        }

        if ($given['descriptions'] !== []) {
            throw new TerminalException(trans('terminal.errors.description_one_line'));
        }

        $defaults = $new->defaults($client, $contract, $month);
        $hourly = ($defaults['hourly_rate'] ?? null) !== null;
        [$quantity, $kind] = NewInvoice::oneValue($given['hours'], $given['amount']);

        if ($kind !== ($hourly ? 'hours' : 'amount')) {
            throw new TerminalException(trans($hourly ? 'terminal.errors.need_hours' : 'terminal.errors.need_amount'));
        }

        return $this->plan = $new->plan($client, $contract, $month, $defaults, $quantity);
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
        $this->printLines([
            $this->headerOf(OverviewData::profileOf($new->profile), trans('terminal.new_invoice.heading')),
            '',
            ...NewInvoice::summaryLines($new->summary($plan, options: true), indent: '  '),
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
            $field = NewInvoice::fieldOf((string) $key, $this->plan);
            $option = match (true) {
                $field === 'quantity' => '--' . (($this->plan['hourly'] ?? true) ? 'hours' : 'amount'),
                str_starts_with((string) $field, 'line.') => $this->optionOfLine((int) substr((string) $field, 5)),
                default => self::OPTIONS[$field] ?? (string) $key,
            };

            foreach ($messages as $message) {
                $lines[] = "$option: $message";
            }
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Get the option that gave a line of the last one its value, as the summary names it (`--hours #2`).
     *
     * @param int $index The line's index among the last invoice's lines.
     *
     * @return string
     */
    protected function optionOfLine(int $index): string
    {
        $lines = (array) ($this->plan['lines'] ?? []);
        $line = array_find($lines, fn (array $line) => $line['index'] === $index);

        if ($line === null) {
            return '--hours';
        }

        $nth = count(array_filter($lines, fn (array $other) => $other['kind'] === $line['kind'] && $other['index'] <= $index));

        return "--{$line['kind']} #$nth";
    }
}
