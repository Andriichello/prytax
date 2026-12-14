<?php

namespace PryTax\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use PryTax\Console\Terminal\ApiAnswer;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\FormCancelled;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\NewInvoice;
use PryTax\Console\Terminal\NewReceipt;
use PryTax\Console\Terminal\NewReceiptForm;
use PryTax\Console\Terminal\OverviewData;
use PryTax\Console\Terminal\TerminalCommand;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class ReceiptAdd.
 *
 * A ФОП's receipt in one command (R4, design §4 "A receipt"): of an invoice (`--invoice`, its number or id), or without
 * an invoice, of a client's contract for a month (`--client`, `--contract`, `--period`: the API's virtual invoice);
 * on `--date` (today by default), of `--amount` (what is left of the invoice by default), landing on `--account` (the
 * invoice's receiving account, or the only one of the receipt's currency, by default), recorded through the app's own
 * API as the web app's form records it (`NewReceipt`), and its invoice marked paid where it pays it. The client,
 * contract and account are named by id or part of a name. On a terminal it asks what its options don't give, shows the
 * API's preview (the NBU rate, the UAH amount, ЄП, ВЗ) and asks before writing (`--yes` doesn't); without one (piped,
 * `--no-interaction`, `--json`) it needs what has no default and `--yes`, prints the preview's summary (unless
 * `--json`) and writes nothing without `--yes`. A preview the API refuses (no NBU rate for the date yet, a date ahead,
 * a declared quarter) exits 1 with its message, nothing written. `--json` prints the API's answer (the receipt) on one
 * line. A refusal exits 1 with the API's message on stderr; so does a write while the integration doesn't allow
 * changes, and, before anything is read, a role that may not record receipts. A date after today is refused (the API
 * would take a day ahead).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Commands
 */
#[Signature('prytax:receipt:add
    {--invoice= : The invoice: its number (any case) or id}
    {--client= : Without an invoice: the client, its id or part of its name; the only one by default}
    {--contract= : Without an invoice: the client\'s contract, its id or part of its name; the only one by default}
    {--period= : Without an invoice: the month it is for, such as 2026-11; the one before this month by default}
    {--date= : The day the money arrived, such as 2026-12-05; today by default}
    {--amount= : The amount, in the receipt\'s currency, such as 1200.50; what is left of the invoice by default}
    {--account= : The account it landed on: its id or part of its name; the invoice\'s receiving account, or the only one, by default}
    {--yes : Write without asking; needed without a terminal}
    {--user= : The e-mail of the user to act as; the terminal\'s acting user by default}
    {--profile= : The ФОП: its id or part of its name; the only (or only active) one by default}
    {--locale= : The language, uk or en; the user\'s by default}
    {--json : The API\'s answer (its data) as JSON, on one line}')]
#[Description('Record a receipt of an invoice, or of a contract\'s month without one: the NBU rate, UAH, ЄП and ВЗ as the app computes them')]
class ReceiptAdd extends TerminalCommand
{
    /**
     * The abilities on the models, which the read needs, as the API's endpoints do (the write is the API's to allow).
     *
     * @var array<class-string, string>
     */
    protected array $abilities = [Profile::class => 'viewAny', Payment::class => 'viewAny'];

    /**
     * The options for the fields of a 422's messages.
     *
     * @var array<string, string>
     */
    protected const array OPTIONS = [
        'client' => '--client',
        'contract' => '--contract',
        'month' => '--period',
        'date' => '--date',
        'amount' => '--amount',
        'account' => '--account',
    ];

    /**
     * What the options give, once checked: the month, the date, the amount.
     *
     * @var array{month?: CarbonImmutable, date?: string, amount?: string}
     */
    protected array $checked = [];

    /**
     * Refuse an invoice named beside a client, contract or month, a month, date or amount, which isn't one, and a
     * date after today.
     *
     * @return void
     * @throws TerminalException
     */
    protected function validateOptions(): void
    {
        $this->checked = [];
        $option = fn (string $name) => trim((string) $this->option($name));

        if ($option('invoice') !== '' && ($option('client') !== '' || $option('contract') !== '' || $option('period') !== '')) {
            throw new TerminalException(trans('terminal.errors.invoice_or_contract'));
        }

        if ($option('period') !== '') {
            $this->checked['month'] = NewInvoice::monthOf($option('period')) ?? throw new TerminalException(trans('terminal.errors.month', ['month' => $option('period')]));
        }

        if ($option('date') !== '') {
            $this->checked['date'] = NewReceipt::dateOf($option('date')) ?? throw new TerminalException(trans('terminal.errors.date', ['date' => $option('date'), 'format' => trans('terminal.date_hint')]));
            NewReceipt::assertNotFuture($this->checked['date'], $option('date'));
        }

        if ($option('amount') !== '') {
            $this->checked['amount'] = NewInvoice::quantityOf($option('amount')) ?? throw new TerminalException(trans('terminal.errors.amount', ['value' => $option('amount')]));
        }
    }

    /**
     * Record the receipt.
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

        $session->mayWrite('create', Payment::class, 'receipt');
        $receipts = new NewReceipt($session, $session->profile($this->option('profile')));
        $given = $this->given($receipts);

        if ($this->isOnTerminal()) {
            try {
                [, $answer] = FormPrompts::run(fn () => (new NewReceiptForm($receipts, $given, !$this->option('yes')))->run());
            } catch (FormCancelled) {
                $this->output->getErrorStyle()->writeln(trans('terminal.form.not_written'), OutputInterface::OUTPUT_RAW);

                return self::FAILURE;
            }
        } else {
            $plan = $this->planOf($receipts, $given);
            $preview = $receipts->preview($plan);

            if (!$preview->ok()) {
                throw new TerminalException($this->refusalOf($preview));
            }

            $locked = $receipts->lockedBy((array) $preview->data());

            if ($locked !== null) {
                throw new TerminalException($locked);
            }

            if (!$this->option('json')) {
                $this->printSummary($receipts, $receipts->summary($plan, (array) $preview->data()));
            }

            if (!$this->option('yes')) {
                throw new TerminalException(trans('terminal.errors.needs_yes'));
            }

            $answer = $receipts->record($plan);
        }

        if (!$answer->ok()) {
            throw new TerminalException($this->refusalOf($answer));
        }

        return $this->recorded($receipts, $answer);
    }

    /**
     * Mark the invoice paid where the receipt pays it, say what was recorded (or print the receipt with `--json`); a
     * refused mark says the receipt is recorded all the same.
     *
     * @param NewReceipt $receipts
     * @param ApiAnswer $answer
     *
     * @return int
     * @throws TerminalException
     */
    protected function recorded(NewReceipt $receipts, ApiAnswer $answer): int
    {
        $receipt = (array) $answer->data();
        $coverage = $answer->body['meta']['invoice'] ?? null;
        $number = is_array($coverage) ? (string) ($coverage['number'] ?? $coverage['id']) : '';

        if ($this->option('json')) {
            $this->printJson($receipt);
        }

        try {
            $paid = $receipts->markPaid($answer);
            $refusal = $paid !== null && !$paid->ok() ? NewInvoice::refusalOf($paid) : null;
        } catch (TerminalException $exception) {
            [$paid, $refusal] = [null, $exception->getMessage()];
        }

        if ($refusal !== null) {
            throw new TerminalException($receipts->recorded($receipt, null) . ' ' . trans('terminal.receipt.not_marked', ['number' => $number, 'message' => $refusal]));
        }

        if (!$this->option('json')) {
            $this->printLines([$receipts->recorded($receipt, $paid === null ? null : $number)]);
        }

        return self::SUCCESS;
    }

    /**
     * Get what the options give: the invoice, or the client, its contract and the month; the date, the amount, the
     * account.
     *
     * @param NewReceipt $receipts
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    protected function given(NewReceipt $receipts): array
    {
        $given = $this->checked;
        $invoice = trim((string) $this->option('invoice'));
        $client = trim((string) $this->option('client'));
        $contract = trim((string) $this->option('contract'));
        $account = trim((string) $this->option('account'));

        if ($invoice !== '') {
            $given['invoice'] = $receipts->invoice($invoice);
        } elseif ($client !== '') {
            $given['client'] = $receipts->invoices->client($client);

            if ($contract !== '') {
                $given['contract'] = $receipts->invoices->contract($given['client'], $contract);
            }
        }

        if ($account !== '') {
            $given['account'] = $receipts->account($this->currencyOf($receipts, $given), $account);
        }

        return $given;
    }

    /**
     * Get the currency of the receipt the options give, so that `--account` is looked for among its accounts: the
     * invoice's, or the contract's (the only client's only one, where they aren't named).
     *
     * @param NewReceipt $receipts
     * @param array<string, mixed> $given
     *
     * @return string
     * @throws TerminalException When no contract is named, and the client or contract isn't the only one.
     */
    protected function currencyOf(NewReceipt $receipts, array $given): string
    {
        if (isset($given['invoice'])) {
            return (string) $given['invoice']['currency'];
        }

        $clients = $receipts->invoices->clients();
        $client = $given['client'] ?? (count($clients) === 1 ? $clients[0] : throw new TerminalException(trans('terminal.errors.account_needs')));

        try {
            $contract = $given['contract'] ?? $receipts->invoices->contract($client, null);
        } catch (TerminalException) {
            throw new TerminalException(trans('terminal.errors.account_needs'));
        }

        return $receipts->contractCurrency($contract['id']);
    }

    /**
     * Get the plan of the receipt without a terminal: the invoice, or the client and contract (the only ones by
     * default) and the month (the one before this month by default); the date (today), the amount (what is left of the
     * invoice; needed without one), the account (the invoice's receiving account, or the only one of the currency).
     *
     * @param NewReceipt $receipts
     * @param array<string, mixed> $given
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    protected function planOf(NewReceipt $receipts, array $given): array
    {
        if (isset($given['invoice'])) {
            $of = ['invoice' => $given['invoice']];
            $currency = (string) $given['invoice']['currency'];
            $amount = $given['amount'] ?? (string) $given['invoice']['outstanding'];
            $preferred = $given['invoice']['account']['id'] ?? null;
        } else {
            $clients = $receipts->invoices->clients();
            $client = $given['client'] ?? match (count($clients)) {
                0 => throw new TerminalException(trans('terminal.new_invoice.no_clients')),
                1 => $clients[0],
                default => throw new TerminalException(trans('terminal.errors.name_invoice_or_client', ['clients' => implode(', ', array_map(fn (array $client) => "#{$client['id']} {$client['name']}", $clients))])),
            };
            $contract = $given['contract'] ?? ($receipts->invoices->contracts($client['id']) === []
                ? throw new TerminalException(trans('terminal.receipt.no_contract'))
                : $receipts->invoices->contract($client, null));
            $of = ['client' => $client, 'contract' => $contract, 'month' => $given['month'] ?? NewInvoice::defaultMonth()];
            $currency = $receipts->contractCurrency($contract['id']);
            $amount = $given['amount'] ?? throw new TerminalException(trans('terminal.errors.need_receipt_amount'));
            $preferred = null;
        }

        $account = $given['account'] ?? $receipts->account($currency, null, $preferred);

        return $receipts->plan($of, $currency, $given['date'] ?? CarbonImmutable::today()->toDateString(), $amount, $account);
    }

    /**
     * Print the receipt's summary under the ФОП's header.
     *
     * @param NewReceipt $receipts
     * @param list<array{0: string, 1: string}> $summary
     *
     * @return void
     */
    protected function printSummary(NewReceipt $receipts, array $summary): void
    {
        $width = max(array_map(fn (array $row) => Cells::width($row[0]), $summary));

        $this->printLines([
            $this->headerOf(OverviewData::profileOf($receipts->profile), trans('terminal.receipt.heading')),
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
            $field = NewReceipt::fieldOf((string) $key);
            $option = $field !== null ? self::OPTIONS[$field] : ((string) $key === 'invoice_id' ? '--invoice' : (string) $key);

            foreach ($messages as $message) {
                $lines[] = "$option: $message";
            }
        }

        return implode(PHP_EOL, $lines);
    }
}
