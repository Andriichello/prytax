<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use Laravel\Prompts\ConfirmPrompt;
use Laravel\Prompts\SearchPrompt;

use function Laravel\Prompts\note;
use function Laravel\Prompts\warning;

/**
 * Class NewReceiptForm.
 *
 * The form of a receipt (R4, design §4 "A receipt"), asked with Laravel Prompts on the normal screen, by the
 * full-screen app's `p` (of the invoice open) and `+` (without an invoice), and by `prytax:receipt:add` on a terminal:
 * without an invoice the client (a search in a long list, a select in a short one, skipped when there is one), its
 * contract (skipped when there is one) and the month (the one before today's); then the date (today), the amount (what
 * is left of the invoice) and the account (the invoice's receiving account, or the first of the contract's currency;
 * skipped when one fits). Then the API's preview: refused (no NBU rate for the date yet, a date ahead, a declared
 * quarter), its message goes under the field it is of and the form is asked again with what was typed, nothing asked;
 * else its summary (`NewReceipt::summary()`: the NBU rate, the UAH amount, ЄП, ВЗ) and the question. A 422 of the
 * save is put under its fields the same way. What the options give is not asked unless the API refuses it.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class NewReceiptForm
{
    /**
     * NewReceiptForm constructor.
     *
     * @param NewReceipt $receipts
     * @param array{invoice?: array<string, mixed>, client?: array{id: int, name: string}, contract?: array{id: int, name: string}, month?: CarbonImmutable, date?: string, amount?: string, account?: array{id: int, name: string, currency: string}} $given
     *                                                                                                                                                                                                                                                        What the options give (the invoice as `NewReceipt::invoice()` gives it), not asked unless the API refuses it.
     * @param bool $confirms Whether the summary is followed by the question (not with `--yes`).
     */
    public function __construct(protected NewReceipt $receipts, protected array $given = [], protected bool $confirms = true) {}

    /**
     * Ask the form until the API takes the receipt or refuses it otherwise than with a 422, and get the plan and the
     * answer.
     *
     * @return array{0: array<string, mixed>, 1: ApiAnswer}
     * @throws FormCancelled When it is left, or the question is answered no.
     * @throws TerminalException When the receipt can't be recorded in the terminal, or changes aren't allowed.
     * @throws SessionEnded
     */
    public function run(): array
    {
        $invoice = $this->given['invoice'] ?? null;
        note($this->wrapped(trans($invoice === null ? 'terminal.receipt.title_without' : 'terminal.receipt.title', [
            'profile' => $this->receipts->profile->short_name,
            'number' => $invoice === null ? '' : $this->receipts->text()->fullNumber($invoice),
        ])));
        $typed = [];
        $errors = [];
        $general = [];

        while (true) {
            [$plan, $typed] = $this->ask($typed, $errors, $general);
            [$errors, $general] = [[], []];
            $preview = $this->receipts->preview($plan);

            if ($preview->status === 422) {
                [$errors, $general] = $this->errorsOf($preview);

                continue;
            }

            if (!$preview->ok()) {
                throw new TerminalException(NewInvoice::refusalOf($preview));
            }

            $locked = $this->receipts->lockedBy((array) $preview->data());

            if ($locked !== null) {
                $errors['date'] = $locked;

                continue;
            }

            note($this->wrapped(implode(PHP_EOL, $this->summaryLines($plan, (array) $preview->data()))));

            if ($this->confirms && !$this->confirm()) {
                throw new FormCancelled;
            }

            $answer = $this->receipts->record($plan);

            if ($answer->status !== 422) {
                return [$plan, $answer];
            }

            [$errors, $general] = $this->errorsOf($answer);
        }
    }

    /**
     * Ask the fields, which aren't given (and those the API refused), and get the plan and what was typed.
     *
     * @param array{client?: int, contract?: int, month?: string, date?: string, amount?: string, account?: int} $typed What was typed before.
     * @param array<string, string> $errors The API's messages by field.
     * @param list<string> $general The API's messages of no field.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     * @throws FormCancelled
     * @throws TerminalException
     */
    protected function ask(array $typed, array $errors, array $general): array
    {
        foreach ($general as $message) {
            warning($this->wrapped($message));
        }

        $invoice = $this->given['invoice'] ?? null;
        $of = [];

        if ($invoice !== null) {
            $of['invoice'] = $invoice;
            $currency = (string) $invoice['currency'];
            $preferred = $invoice['account']['id'] ?? null;
        } else {
            $client = $this->askClient($typed['client'] ?? null, $errors['client'] ?? null);
            $contract = $this->askContract($client, $typed['contract'] ?? null, $errors['contract'] ?? null);
            $month = $this->askMonth($typed['month'] ?? null, $errors['month'] ?? null);
            $of = ['client' => $client, 'contract' => $contract, 'month' => $month];
            $typed = [...$typed, 'client' => $client['id'], 'contract' => $contract['id'], 'month' => $month->format('Y-m')];
            $currency = $this->receipts->contractCurrency($contract['id']);
            $preferred = null;
        }

        $date = $this->askDate($typed['date'] ?? null, $errors['date'] ?? null);
        $amount = $this->askAmount($currency, $typed['amount'] ?? null, $errors['amount'] ?? null);
        $account = $this->askAccount($currency, $typed['account'] ?? $preferred, $errors['account'] ?? null);

        return [
            $this->receipts->plan($of, $currency, (string) NewReceipt::dateOf($date), (string) NewInvoice::quantityOf($amount), $account),
            [...$typed, 'date' => $date, 'amount' => $amount, 'account' => $account['id']],
        ];
    }

    /**
     * Ask the client of a receipt without an invoice: the one given, or the only one, unless refused; else a search in
     * a long list, a select in a short one.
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
        $clients = $this->receipts->invoices->clients();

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

        if ($before !== null || count($clients) <= NewInvoiceForm::LISTED) {
            $id = $this->select($label, $options, $before, $error);
        } else {
            $search = new SearchPrompt(
                $label,
                fn (string $typed) => array_filter($options, fn (string $name) => $typed === '' || str_contains(mb_strtolower($name), mb_strtolower(trim($typed)))),
                trans('terminal.new_invoice.client_search'),
                NewInvoiceForm::LISTED,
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
        $contracts = $this->receipts->invoices->contracts($client['id']);
        $given = $this->given['contract'] ?? null;

        if ($contracts === []) {
            throw new TerminalException(trans('terminal.receipt.no_contract'));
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
     * Ask the month the receipt without an invoice is for: the one given, unless refused; else the one before today's.
     *
     * @param string|null $before What was typed before (`Y-m`).
     * @param string|null $error
     *
     * @return CarbonImmutable The month's first day.
     * @throws FormCancelled
     */
    protected function askMonth(?string $before, ?string $error): CarbonImmutable
    {
        if ($error === null && isset($this->given['month'])) {
            return $this->given['month'];
        }

        $format = trans('terminal.new_invoice.month_format');
        $month = $before === null ? ($this->given['month'] ?? NewInvoice::defaultMonth()) : CarbonImmutable::parse("$before-01");
        $typed = $this->text(
            trans('terminal.receipt.month', ['format' => $format]),
            trans('terminal.invoices.month', ['month' => $month->format('m'), 'year' => $month->format('Y')]),
            fn (string $value) => NewInvoice::monthOf($value) === null ? trans('terminal.new_invoice.bad_month', ['format' => $format]) : null,
            $error,
        );

        return NewInvoice::monthOf($typed);
    }

    /**
     * Ask the date the money arrived: the one given, unless refused; else today's, as the screens write a date. A
     * date after today is refused in place.
     *
     * @param string|null $before What was typed before.
     * @param string|null $error
     *
     * @return string As typed.
     * @throws FormCancelled
     */
    protected function askDate(?string $before, ?string $error): string
    {
        if ($error === null && isset($this->given['date'])) {
            return $this->given['date'];
        }

        $format = trans('terminal.date_hint');

        return $this->text(
            trans('terminal.receipt.date', ['format' => $format]),
            $before ?? (isset($this->given['date']) ? $this->receipts->text()->text->date($this->given['date']) : CarbonImmutable::today()->format(trans('terminal.date_format'))),
            fn (string $value) => NewReceipt::dateOf($value) === null
                ? trans('terminal.app.ask.bad_date', ['format' => $format]) . " $value"
                : NewReceipt::futureError((string) NewReceipt::dateOf($value)),
            $error,
        );
    }

    /**
     * Ask the amount received, in the receipt's currency: the one given, unless refused; else what is left of the
     * invoice (nothing without one).
     *
     * @param string $currency
     * @param string|null $before What was typed before.
     * @param string|null $error
     *
     * @return string As typed.
     * @throws FormCancelled
     */
    protected function askAmount(string $currency, ?string $before, ?string $error): string
    {
        if ($error === null && isset($this->given['amount'])) {
            return $this->given['amount'];
        }

        return $this->text(
            trans('terminal.receipt.amount', ['currency' => $currency]),
            $before ?? $this->given['amount'] ?? (string) ($this->given['invoice']['outstanding'] ?? ''),
            fn (string $value) => NewInvoice::quantityOf($value) === null ? trans('terminal.new_invoice.bad_amount') : null,
            $error,
        );
    }

    /**
     * Ask the account the money landed on: the one given, or the only one of the currency, unless refused; else a
     * select of those of the currency, the invoice's receiving account (or the first) chosen.
     *
     * @param string $currency
     * @param int|null $before The one chosen before, or the invoice's receiving account.
     * @param string|null $error
     *
     * @return array{id: int, name: string, currency: string}
     * @throws FormCancelled
     * @throws TerminalException When the ФОП has no account of the currency.
     */
    protected function askAccount(string $currency, ?int $before, ?string $error): array
    {
        $accounts = $this->receipts->accounts($currency);

        if ($accounts === []) {
            throw new TerminalException(trans('terminal.receipt.no_accounts', ['currency' => $currency]));
        }

        $given = $this->given['account'] ?? null;

        if ($error === null && $given !== null && in_array($given['id'], array_column($accounts, 'id'), true)) {
            return $given;
        }

        if ($error === null && count($accounts) === 1) {
            return $accounts[0];
        }

        $chosen = in_array($before ?? $given['id'] ?? null, array_column($accounts, 'id'), true) ? ($before ?? $given['id']) : $accounts[0]['id'];
        $id = $this->select(trans('terminal.receipt.account'), array_column($accounts, 'name', 'id'), $chosen, $error);

        return array_find($accounts, fn (array $account) => $account['id'] === (int) $id) ?? $accounts[0];
    }

    /**
     * Get a 422's messages: by the form's field, and those of no field (the whole answer's, where none is a field's).
     *
     * @param ApiAnswer $answer
     *
     * @return array{0: array<string, string>, 1: list<string>}
     */
    protected function errorsOf(ApiAnswer $answer): array
    {
        $errors = [];
        $general = [];

        foreach ($answer->errors() as $key => $messages) {
            $field = NewReceipt::fieldOf((string) $key);

            if ($field === null || ($field === 'client' || $field === 'contract' || $field === 'month') && isset($this->given['invoice'])) {
                array_push($general, ...$messages);
            } else {
                $errors[$field] ??= (string) $messages[0];
            }
        }

        if ($errors === [] && $general === []) {
            $general[] = NewInvoice::refusalOf($answer);
        }

        return [$errors, $general];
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
     * Ask whether to record the receipt.
     *
     * @return bool
     * @throws FormCancelled
     */
    protected function confirm(): bool
    {
        $prompt = new ConfirmPrompt(trans('terminal.receipt.confirm'), true, trans('terminal.receipt.record'), trans('terminal.new_invoice.back'));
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
     * @param array<string, mixed> $preview
     *
     * @return list<string>
     */
    protected function summaryLines(array $plan, array $preview): array
    {
        $summary = $this->receipts->summary($plan, $preview);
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
}
