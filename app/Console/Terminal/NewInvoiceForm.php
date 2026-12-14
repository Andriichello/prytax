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
 * The form of a new invoice (R4, design §4, fix plan 1 session 1b), asked with Laravel Prompts on the normal screen, by
 * the full-screen app's `n` and by `prytax:invoice:new` on a terminal: the client (a search in a long list, a select in
 * a short one, skipped when there is one; one the terminal can't invoice refused as soon as it is chosen), its contract
 * (skipped when there is one; refused when the client has work types and it has nothing to repeat), the way where both
 * are possible (as the last one first, then one line; a last one the terminal can't repeat refused at once, before
 * the month), the month (as the last one, the month after the last one's period, never later than today's; else the
 * one before today's; from the contract's start to its end and twelve months ahead at most, refused in place
 * otherwise); then, as the last one, which invoice it repeats with its lines and a question per line (its hours, or
 * its amount with the last one filled in; only `0` leaves it out, an empty field is refused in place), or, as one
 * line, the hours at the contract's rate for the month or the amount where it gives none; then the summary
 * (`NewInvoice::summary()`: every line, the total, the number the freeze would give, the due date, the account, the
 * client's invoices that already cover the month) and the
 * question: for the lines create / change the descriptions (each asked filled with the present one, then the summary
 * again) / cancel, for one line yes or no. What the options give is not asked. A 422 of the API puts its messages under
 * the fields they belong to (a line's under its line; the rest above the summary) and asks the form again with what
 * was typed; any other answer is the caller's. Every text fits the width: labels are short, the summary, the lines and
 * long messages are wrapped.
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
     * What the plan of the lines of the last one was made of, for the descriptions changed: the client, contract,
     * month, defaults, the last invoice, its lines and the values kept.
     *
     * @var array{0: array<string, mixed>, 1: array<string, mixed>, 2: CarbonImmutable, 3: array<string, mixed>, 4: array<string, mixed>, 5: list<array<string, mixed>>, 6: array<int, string|null>}|array{}
     */
    protected array $context = [];

    /**
     * NewInvoiceForm constructor.
     *
     * @param NewInvoice $invoices
     * @param array{client?: array{id: int, name: string}, contract?: array{id: int, name: string}, month?: CarbonImmutable, way?: string, hours?: list<string>, amount?: list<string>, descriptions?: list<string>} $given What the options give, not asked unless the API refuses it: `way` (`NewInvoice::AS_LAST`, by `--as-last`); the values of `--hours` and `--amount` (one line's one value, or, as the last one, a value for each line of the kind in the lines' order, `0` leaving it out); `--description`'s for the lines in their order (empty keeps a line's own).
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

            while (true) {
                note(implode(PHP_EOL, $this->summaryLines($plan)));

                if (!$this->confirms) {
                    break;
                }

                $choice = $plan['way'] === NewInvoice::AS_LAST ? $this->choose() : ($this->confirm() ? 'create' : 'cancel');

                if ($choice === 'cancel') {
                    throw new FormCancelled;
                }

                if ($choice === 'create') {
                    break;
                }

                // The descriptions changed, then the summary again
                $typed['descriptions'] = $this->askDescriptions($plan);
                $plan = $this->replan($plan, $typed['descriptions']);
            }

            $answer = $this->invoices->create($plan);

            if ($answer->status !== 422) {
                return [$plan, $answer];
            }

            [$errors, $general] = [[], []];

            foreach ($answer->errors() as $key => $messages) {
                $field = NewInvoice::fieldOf((string) $key, $plan);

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
        $this->invoices->assertContract($client, $contract);
        $way = $this->askWay($client, $contract, $typed['way'] ?? null);
        $template = $way === NewInvoice::AS_LAST ? (array) $this->invoices->template($contract) : null;

        // A last invoice the terminal can't repeat is refused now, before the month and the lines are asked
        if ($template !== null) {
            $this->invoices->assertRepeatable($template);
        }

        if (isset($this->given['month']) && !isset($errors['month'])) {
            $month = $this->given['month'];
            $this->invoices->assertMonth($contract, $month);
            $monthTyped = $month->format('Y-m');
        } else {
            $monthTyped = $this->text(
                trans('terminal.new_invoice.month', ['format' => trans('terminal.new_invoice.month_format')]),
                $typed['month'] ?? $this->monthText($this->given['month'] ?? NewInvoice::defaultMonth(template: $template)),
                fn (string $value) => NewInvoice::monthOf($value) === null
                    ? trans('terminal.new_invoice.bad_month', ['format' => trans('terminal.new_invoice.month_format')])
                    : $this->invoices->monthError($contract, NewInvoice::monthOf($value)),
                $errors['month'] ?? null,
            );
            $month = NewInvoice::monthOf($monthTyped);
        }

        $base = ['client' => $client['id'], 'contract' => $contract['id'], 'way' => $way, 'month' => $monthTyped];

        if ($way === NewInvoice::AS_LAST) {
            return $this->askLines($client, $contract, $month, $typed, $errors, $base);
        }

        if (($this->given['descriptions'] ?? []) !== []) {
            throw new TerminalException(trans('terminal.errors.description_one_line'));
        }

        $defaults = $this->invoices->defaults($client, $contract, $month);
        $hourly = ($defaults['hourly_rate'] ?? null) !== null;
        [$given, $kind] = NewInvoice::oneValue($this->given['hours'] ?? [], $this->given['amount'] ?? []);

        if ($kind !== null && $kind !== ($hourly ? 'hours' : 'amount')) {
            throw new TerminalException(trans($hourly ? 'terminal.errors.need_hours' : 'terminal.errors.need_amount'));
        }

        if ($given !== null && !isset($errors['quantity'])) {
            $quantity = $given;
        } else {
            $text = $this->invoices->text();
            $quantity = $this->text(
                $hourly
                    ? trans('terminal.new_invoice.hours', ['rate' => $text->money($defaults['hourly_rate'], (string) $defaults['currency'])])
                    : trans('terminal.new_invoice.amount', ['currency' => $defaults['currency']]),
                $typed['quantity'] ?? $given ?? '',
                fn (string $value) => NewInvoice::quantityOf($value) === null ? trans($hourly ? 'terminal.new_invoice.bad_hours' : 'terminal.new_invoice.bad_amount') : null,
                $errors['quantity'] ?? null,
            );
        }

        $plan = $this->invoices->plan($client, $contract, $month, $defaults, (string) NewInvoice::quantityOf($quantity));

        return [$plan, [...$base, 'quantity' => $quantity]];
    }

    /**
     * Ask the way, where both are possible (as the last one first; the one given, or chosen before, highlighted); else
     * the only one.
     *
     * @param array{id: int, name: string} $client
     * @param array{id: int, name: string} $contract
     * @param string|null $before
     *
     * @return string `NewInvoice::AS_LAST` or `NewInvoice::ONE_LINE`.
     * @throws FormCancelled
     * @throws TerminalException When the way given isn't possible.
     */
    protected function askWay(array $client, array $contract, ?string $before): string
    {
        $ways = $this->invoices->ways($client, $contract);
        $given = $this->given['way'] ?? null;

        if ($given !== null) {
            return in_array($given, $ways, true) ? $given : throw new TerminalException(trans('terminal.errors.no_template'));
        }

        // Values given without --as-last are one line's, where one line can be made
        if (count($ways) === 1 || (($this->given['hours'] ?? []) !== [] || ($this->given['amount'] ?? []) !== []) && in_array(NewInvoice::ONE_LINE, $ways, true)) {
            return count($ways) === 1 ? $ways[0] : NewInvoice::ONE_LINE;
        }

        $template = (array) $this->invoices->template($contract);
        $options = [
            NewInvoice::AS_LAST => trans('terminal.new_invoice.way_as_last', ['number' => $template['number'] ?? "#{$template['id']}"]),
            NewInvoice::ONE_LINE => trans('terminal.new_invoice.way_one_line'),
        ];

        return (string) $this->select(trans('terminal.new_invoice.way'), $options, $before, null);
    }

    /**
     * Ask the lines of the last invoice: which invoice it repeats and its lines (each numbered, with its project, work
     * type and description, wrapped), then each line's hours (nothing filled in) or amount (the last one filled in),
     * unless the options give them; `0` leaves a line out (an empty field is refused in place, so a stray Enter never
     * drops a line), and at least one is kept: `0` is refused in place where every other line is left out. Get the plan
     * and what was typed.
     *
     * @param array{id: int, name: string} $client
     * @param array{id: int, name: string} $contract
     * @param CarbonImmutable $month
     * @param array<string, mixed> $typed What was typed before.
     * @param array<string, string> $errors The API's messages by field.
     * @param array<string, mixed> $base What was typed of the fields before the lines.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     * @throws FormCancelled
     * @throws TerminalException
     */
    protected function askLines(array $client, array $contract, CarbonImmutable $month, array $typed, array $errors, array $base): array
    {
        $template = (array) $this->invoices->template($contract);
        $defaults = $this->invoices->defaults($client, $contract, $month, NewInvoice::AS_LAST);
        $lines = $this->invoices->lines($template, $defaults, $month);
        $text = $this->invoices->text();
        $given = $this->invoices->valuesOf($template, $lines, $this->given['hours'] ?? [], $this->given['amount'] ?? []);
        $descriptions = $typed['descriptions'] ?? $this->invoices->descriptionsOf($template, $lines, $this->given['descriptions'] ?? []);
        $values = $typed['values'] ?? [];

        note(implode(PHP_EOL, $this->templateLines($template, $lines, $text)));

        $kept = [];

        foreach ($lines as $position => $line) {
            $field = 'line.' . $line['index'];

            if ($given !== null && !isset($errors[$field])) {
                $values[$line['index']] = (string) ($given[$line['index']] ?? '');
            } else {
                $hours = $line['kind'] === 'hours';
                // Left out, every other line would be too: `0` is refused in place, as an empty field is
                $alone = $this->othersLeftOut($lines, $position, $kept, $given, $errors);
                $values[$line['index']] = (string) (new FormText(
                    trans($hours ? 'terminal.new_invoice.line_hours' : 'terminal.new_invoice.line_amount', [
                        'line' => $line['index'] + 1,
                        'rate' => $hours ? $text->money($line['unit_price'], (string) $defaults['currency']) : '',
                        'currency' => $defaults['currency'],
                    ]),
                    $values[$line['index']] ?? ($hours ? '' : (string) $line['last']),
                    fn (string $value) => match (true) {
                        trim($value) === '' => trans($hours ? 'terminal.new_invoice.empty_hours' : 'terminal.new_invoice.empty_amount'),
                        NewInvoice::lineValueOf($value) === false => trans($hours ? 'terminal.new_invoice.bad_hours' : 'terminal.new_invoice.bad_amount'),
                        $alone && NewInvoice::lineValueOf($value) === null => trans('terminal.new_invoice.no_lines'),
                        default => null,
                    },
                    $this->fitted($errors[$field] ?? null),
                    trans('terminal.new_invoice.line_skip'),
                    required: false,
                ))->prompt();
            }

            $kept[$line['index']] = NewInvoice::lineValueOf($values[$line['index']]) ?: null;
        }

        if (array_filter($kept) === []) {
            throw new TerminalException(trans('terminal.errors.no_lines'));
        }

        $this->context = [$client, $contract, $month, $defaults, $template, $lines, $kept];
        $plan = $this->invoices->linesPlan($client, $contract, $month, $defaults, $template, $lines, $kept, $descriptions);

        return [$plan, [...$base, 'values' => $values, 'descriptions' => $descriptions]];
    }

    /**
     * Whether every line but the one at the position is left out: those before it as typed, those after it as the
     * options give them (a line still to be asked may be kept).
     *
     * @param list<array{index: int}> $lines
     * @param int $position
     * @param array<int, string|null> $kept The values of the lines before it, by the line's index.
     * @param array<int, string>|null $given The options' values, by the line's index.
     * @param array<string, string> $errors The API's messages by field.
     *
     * @return bool
     */
    protected function othersLeftOut(array $lines, int $position, array $kept, ?array $given, array $errors): bool
    {
        foreach (array_slice($lines, $position + 1) as $line) {
            if ($given === null || isset($errors['line.' . $line['index']]) || NewInvoice::lineValueOf((string) ($given[$line['index']] ?? '')) !== null) {
                return false;
            }
        }

        return array_filter($kept) === [];
    }

    /**
     * Ask whether to create the draft of the lines, change their descriptions, or cancel.
     *
     * @return string `create`, `describe` or `cancel`.
     * @throws FormCancelled
     */
    protected function choose(): string
    {
        return (string) $this->select(trans($this->freezes ? 'terminal.new_invoice.confirm_freeze' : 'terminal.new_invoice.confirm'), [
            'create' => trans('terminal.new_invoice.create'),
            'describe' => trans('terminal.new_invoice.describe'),
            'cancel' => trans('terminal.new_invoice.cancel'),
        ], 'create', null);
    }

    /**
     * Ask each kept line's description, filled with the present one.
     *
     * @param array<string, mixed> $plan
     *
     * @return array<int, string> The descriptions, by the line's index.
     * @throws FormCancelled
     */
    protected function askDescriptions(array $plan): array
    {
        $descriptions = [];

        foreach ($plan['lines'] as $line) {
            $descriptions[$line['index']] = $line['description'];

            if ($line['quantity'] === null) {
                continue;
            }

            $descriptions[$line['index']] = (string) (new FormText(
                trans('terminal.new_invoice.description', ['line' => $line['index'] + 1]),
                $line['description'],
                fn (string $value) => mb_strlen(trim($value)) > 2000 ? trans('terminal.new_invoice.bad_description') : null,
            ))->prompt();
        }

        return $descriptions;
    }

    /**
     * Get the plan of the lines again, with the descriptions changed.
     *
     * @param array<string, mixed> $plan
     * @param array<int, string> $descriptions
     *
     * @return array<string, mixed>
     */
    protected function replan(array $plan, array $descriptions): array
    {
        [$client, $contract, $month, $defaults, $template, $lines, $kept] = $this->context;

        return $this->invoices->linesPlan($client, $contract, $month, $defaults, $template, $lines, $kept, $descriptions);
    }

    /**
     * Get the lines that say which invoice is repeated and its lines: each numbered, its project and work type and
     * how it is counted, its description under it; wrapped to the width, nothing cut.
     *
     * @param array<string, mixed> $template
     * @param list<array<string, mixed>> $lines
     * @param InvoiceText $text
     *
     * @return list<string>
     */
    protected function templateLines(array $template, array $lines, InvoiceText $text): array
    {
        $width = FormPrompts::cols() - 2;
        $out = NewInvoice::wrapText(trans('terminal.new_invoice.as_last_title', ['invoice' => NewInvoice::templateName($template, $text)]), $width);

        foreach ($lines as $line) {
            $head = implode(' · ', array_filter([NewInvoice::headOf($line), $line['kind'] === 'hours' ? trans('terminal.invoices.units.hour') : trans('terminal.new_invoice.fixed')]));
            array_push($out, ...NewInvoice::wrapText(($line['index'] + 1) . ". $head", $width));

            foreach (NewInvoice::wrapText($line['description'], $width - 3) as $part) {
                $out[] = "   $part";
            }
        }

        return $out;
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
     * Get the summary's lines: each label, padded, and its value wrapped beside it to the terminal's width, less the
     * margin Prompts writes it with.
     *
     * @param array<string, mixed> $plan
     *
     * @return list<string>
     */
    protected function summaryLines(array $plan): array
    {
        return NewInvoice::summaryLines($this->invoices->summary($plan), FormPrompts::cols() - 2);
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
