<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use Laravel\Prompts\ConfirmPrompt;
use Laravel\Prompts\SearchPrompt;

use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

/**
 * Class NewInvoiceForm.
 *
 * The form of a new invoice (R4, design §4), asked with Laravel Prompts on the normal screen, by the full-screen app's
 * `n` and by `prytax:invoice:new` on a terminal: the client (a search in a long list, a select in a short one, skipped
 * when there is one; one the terminal can't invoice refused as soon as it is chosen), its contract (skipped when there
 * is one), the month (the one before today's; from the contract's start to twelve months ahead, refused in place
 * otherwise), then the hours at the contract's rate for the month, or the amount where it gives none; then the summary (`NewInvoice::summary()`:
 * the number the freeze would give, the total, the due date, the account) and the question. What the options give is
 * not asked. A 422 of the API puts its messages under the fields they belong to (the rest above the summary) and asks
 * the form again with what was typed; any other answer is the caller's. Every text fits the width: labels are short,
 * the summary and long messages are wrapped.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class NewInvoiceForm
{
    /**
     * More clients than this are searched rather than listed.
     *
     * @var int
     */
    public const int LISTED = 8;

    /**
     * NewInvoiceForm constructor.
     *
     * @param NewInvoice $invoices
     * @param array{client?: array{id: int, name: string}, contract?: array{id: int, name: string}, month?: CarbonImmutable, quantity?: string, kind?: string} $given What the options give (`kind`: `hours` or `amount`), not asked unless the API refuses it.
     * @param bool $confirms Whether the summary is followed by the question (not with `--yes`).
     * @param bool $freezes Whether the draft is frozen after (`--freeze`), which the question says.
     */
    public function __construct(protected NewInvoice $invoices, protected array $given = [], protected bool $confirms = true, protected bool $freezes = false) {}

    /**
     * Ask the form until the API takes the draft or refuses it otherwise than with a 422, and get the plan and the
     * answer.
     *
     * @return array{0: array<string, mixed>, 1: ApiAnswer}
     * @throws FormCancelled When it is left, or the question is answered no.
     * @throws TerminalException When the invoice can't be made in the terminal, or changes aren't allowed.
     * @throws SessionEnded
     */
    public function run(): array
    {
        note(trans('terminal.new_invoice.title', ['profile' => $this->invoices->profile->short_name]));
        $typed = [];
        $errors = [];
        $general = [];

        while (true) {
            [$plan, $typed] = $this->ask($typed, $errors);

            foreach ($general as $message) {
                warning($this->wrapped($message));
            }

            note($this->wrapped(implode(PHP_EOL, $this->summaryLines($plan))));

            if ($this->confirms && !$this->confirm()) {
                throw new FormCancelled;
            }

            $answer = $this->invoices->create($plan);

            if ($answer->status !== 422) {
                return [$plan, $answer];
            }

            [$errors, $general] = [[], []];

            foreach ($answer->errors() as $key => $messages) {
                $field = NewInvoice::fieldOf((string) $key);

                if ($field === null) {
                    array_push($general, ...$messages);
                } else {
                    $errors[$field] ??= (string) $messages[0];
                }
            }

            if ($errors === [] && $general === []) {
                $general[] = NewInvoice::refusalOf($answer);
            }
        }
    }

    /**
     * Ask the fields, which aren't given (and those the API refused), and get the plan and what was typed.
     *
     * @param array{client?: int, contract?: int, month?: string, quantity?: string} $typed What was typed before.
     * @param array<string, string> $errors The API's messages by field.
     *
     * @return array{0: array<string, mixed>, 1: array{client: int, contract: int, month: string, quantity: string}}
     * @throws FormCancelled
     * @throws TerminalException
     */
    protected function ask(array $typed, array $errors): array
    {
        $client = $this->askClient($typed['client'] ?? null, $errors['client'] ?? null);
        $contract = $this->askContract($client, $typed['contract'] ?? null, $errors['contract'] ?? null);

        if (isset($this->given['month']) && !isset($errors['month'])) {
            $month = $this->given['month'];
            $this->invoices->assertMonth($contract, $month);
            $monthTyped = $month->format('Y-m');
        } else {
            $monthTyped = $this->text(
                trans('terminal.new_invoice.month', ['format' => trans('terminal.new_invoice.month_format')]),
                $typed['month'] ?? $this->monthText($this->given['month'] ?? NewInvoice::defaultMonth()),
                fn (string $value) => NewInvoice::monthOf($value) === null
                    ? trans('terminal.new_invoice.bad_month', ['format' => trans('terminal.new_invoice.month_format')])
                    : $this->invoices->monthError($contract, NewInvoice::monthOf($value)),
                $errors['month'] ?? null,
            );
            $month = NewInvoice::monthOf($monthTyped);
        }

        $defaults = $this->invoices->defaults($client, $contract, $month);
        $hourly = ($defaults['hourly_rate'] ?? null) !== null;
        $kind = $this->given['kind'] ?? null;

        if ($kind !== null && $kind !== ($hourly ? 'hours' : 'amount')) {
            throw new TerminalException(trans($hourly ? 'terminal.errors.need_hours' : 'terminal.errors.need_amount'));
        }

        if (isset($this->given['quantity']) && !isset($errors['quantity'])) {
            $quantity = $this->given['quantity'];
        } else {
            $text = $this->invoices->text();
            $quantity = $this->text(
                $hourly
                    ? trans('terminal.new_invoice.hours', ['rate' => $text->money($defaults['hourly_rate'], (string) $defaults['currency'])])
                    : trans('terminal.new_invoice.amount', ['currency' => $defaults['currency']]),
                $typed['quantity'] ?? $this->given['quantity'] ?? '',
                fn (string $value) => NewInvoice::quantityOf($value) === null ? trans($hourly ? 'terminal.new_invoice.bad_hours' : 'terminal.new_invoice.bad_amount') : null,
                $errors['quantity'] ?? null,
            );
        }

        $plan = $this->invoices->plan($client, $contract, $month, $defaults, (string) NewInvoice::quantityOf($quantity));

        return [$plan, ['client' => $client['id'], 'contract' => $contract['id'], 'month' => $monthTyped, 'quantity' => $quantity]];
    }

    /**
     * Ask the client: the one given, or the only one, unless refused; else a search in a long list, a select in a
     * short one (and when it is asked again, with the one chosen before). One the terminal can't make an invoice of
     * (charge types of its own, no active contract) is refused at once, before anything else is asked.
     *
     * @param int|null $before
     * @param string|null $error
     *
     * @return array{id: int, name: string}
     * @throws FormCancelled
     * @throws TerminalException
     */
    protected function askClient(?int $before, ?string $error): array
    {
        $client = $this->chooseClient($before, $error);
        $this->invoices->assertInvoiceable($client);

        return $client;
    }

    /**
     * Choose the client, as `askClient()` asks it.
     *
     * @param int|null $before
     * @param string|null $error
     *
     * @return array{id: int, name: string}
     * @throws FormCancelled
     * @throws TerminalException
     */
    protected function chooseClient(?int $before, ?string $error): array
    {
        $clients = $this->invoices->clients();

        if ($clients === []) {
            throw new TerminalException(trans('terminal.new_invoice.no_clients'));
        }

        if ($error === null && isset($this->given['client'])) {
            return $this->given['client'];
        }

        if ($error === null && count($clients) === 1) {
            return $clients[0];
        }

        $options = array_column($clients, 'name', 'id');
        $label = trans('terminal.new_invoice.client');
        $before ??= $this->given['client']['id'] ?? null;

        if ($before !== null || count($clients) <= self::LISTED) {
            $id = $this->select($label, $options, $before, $error);
        } else {
            $search = new SearchPrompt(
                $label,
                fn (string $typed) => array_filter($options, fn (string $name) => $typed === '' || str_contains(mb_strtolower($name), mb_strtolower(trim($typed)))),
                trans('terminal.new_invoice.client_search'),
                self::LISTED,
                required: trans('terminal.form.required'),
            );
            $search->cancelMessage = trans('terminal.form.cancelled');
            $id = $search->prompt();
        }

        return array_find($clients, fn (array $client) => $client['id'] === (int) $id) ?? $clients[0];
    }

    /**
     * Ask the client's contract: the one given (of this client), or the only one, unless refused; else a select.
     *
     * @param array{id: int, name: string} $client
     * @param int|null $before
     * @param string|null $error
     *
     * @return array{id: int, name: string}
     * @throws FormCancelled
     * @throws TerminalException When the client has no active contract.
     */
    protected function askContract(array $client, ?int $before, ?string $error): array
    {
        $contracts = $this->invoices->contracts($client['id']);
        $given = $this->given['contract'] ?? null;

        if ($contracts === []) {
            return $this->invoices->contract($client, null);
        }

        if ($error === null && $given !== null && in_array($given['id'], array_column($contracts, 'id'), true)) {
            return $given;
        }

        if ($error === null && count($contracts) === 1) {
            return $contracts[0];
        }

        $options = array_map(fn (array $contract) => $contract['name'] . ($contract['number'] === null ? '' : " · {$contract['number']}"), array_column($contracts, null, 'id'));
        $id = $this->select(trans('terminal.new_invoice.contract'), $options, $before ?? $given['id'] ?? null, $error);

        return array_find($contracts, fn (array $contract) => $contract['id'] === (int) $id) ?? $contracts[0];
    }

    /**
     * Ask a text field.
     *
     * @param string $label
     * @param string $default
     * @param callable(string): ?string $validate
     * @param string|null $error The API's message to show under it.
     *
     * @return string
     * @throws FormCancelled
     */
    protected function text(string $label, string $default, callable $validate, ?string $error): string
    {
        return (string) (new FormText($label, $default, $validate(...), $this->fitted($error)))->prompt();
    }

    /**
     * Ask a choice.
     *
     * @param string $label
     * @param array<int|string, string> $options
     * @param int|string|null $default
     * @param string|null $error The API's message to show under it.
     *
     * @return int|string
     * @throws FormCancelled
     */
    protected function select(string $label, array $options, int|string|null $default, ?string $error): int|string
    {
        return (new FormSelect($label, $options, $default, $this->fitted($error)))->prompt();
    }

    /**
     * Ask whether to create the draft.
     *
     * @return bool
     * @throws FormCancelled
     */
    protected function confirm(): bool
    {
        $prompt = new ConfirmPrompt(trans($this->freezes ? 'terminal.new_invoice.confirm_freeze' : 'terminal.new_invoice.confirm'), true, trans('terminal.new_invoice.create'), trans('terminal.new_invoice.back'));
        $prompt->cancelMessage = trans('terminal.form.cancelled');

        return (bool) $prompt->prompt();
    }

    /**
     * Get the API's message to show under a field, where it fits there; a longer one is said, wrapped, above the
     * field instead.
     *
     * @param string|null $error
     *
     * @return string|null
     */
    protected function fitted(?string $error): ?string
    {
        if ($error === null || Cells::width($error) <= FormPrompts::cols() - 6) {
            return $error;
        }

        warning($this->wrapped($error));

        return null;
    }

    /**
     * Get the summary's lines: each label, padded, and its value.
     *
     * @param array<string, mixed> $plan
     *
     * @return list<string>
     */
    protected function summaryLines(array $plan): array
    {
        $summary = $this->invoices->summary($plan);
        $width = max(array_map(fn (array $row) => Cells::width($row[0]), $summary));

        return array_map(fn (array $row) => Cells::pad($row[0], $width) . '  ' . $row[1], $summary);
    }

    /**
     * Wrap the text by words to the width of the terminal, less the margin Prompts writes it with.
     *
     * @param string $text
     *
     * @return string
     */
    protected function wrapped(string $text): string
    {
        $lines = [];

        foreach (explode(PHP_EOL, $text) as $line) {
            array_push($lines, ...Frame::wrap($line, FormPrompts::cols() - 2));
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Write a month as the screens do (`11.2026`, `2026-11`).
     *
     * @param CarbonImmutable $month
     *
     * @return string
     */
    protected function monthText(CarbonImmutable $month): string
    {
        return trans('terminal.invoices.month', ['month' => $month->format('m'), 'year' => $month->format('Y')]);
    }
}
