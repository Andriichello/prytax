<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use PryTax\Enums\ItemUnit;
use PryTax\Helpers\Decimal;
use PryTax\Models\Account;
use PryTax\Models\Client;
use PryTax\Models\Contract;
use PryTax\Models\Profile;
use PryTax\Models\Project;

/**
 * Class NewInvoice.
 *
 * The terminal's new invoice of a ФОП (design §4, decision 4): one line from a contract, a month's hours at the
 * contract's rate for the month, or an amount where the contract gives no rate; everything else as the web app's
 * «Новий інвойс» starts it, from `GET invoices/defaults` (the currency, the dates, the receiving account and its
 * payment sections, the line's description, the number the freeze would give). A contract, whose client has charge
 * types with rates of their own, a client without an active contract, or a contract that gives no description, is
 * refused with "make it in the web app". The draft is sent as the web app's form sends a one-line invoice, through
 * the app's own API (`POST invoices`, then `POST invoices/{id}/freeze` when asked). The clients and contracts are read
 * as the user sees them, in a rolled-back read, and named by id or part of a name, as `--profile` names a ФОП.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class NewInvoice
{
    /**
     * The ФОП's active clients, once read.
     *
     * @var list<array{id: int, name: string, abbreviation: string, legal_name: string|null}>|null
     */
    protected ?array $clients = null;

    /**
     * NewInvoice constructor.
     *
     * @param TerminalSession $session
     * @param Profile $profile
     */
    public function __construct(protected TerminalSession $session, public readonly Profile $profile) {}

    /**
     * Get how the ФОП's screens write the invoice's figures.
     *
     * @return InvoiceText
     */
    public function text(): InvoiceText
    {
        return InvoiceText::of(OverviewData::profileOf($this->profile));
    }

    /**
     * Get the ФОП's active clients, by name.
     *
     * @return list<array{id: int, name: string, abbreviation: string, legal_name: string|null}>
     */
    public function clients(): array
    {
        return $this->clients ??= $this->session->read($this->profile, fn () => Client::query()
            ->index(Auth::user())
            ->active()
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Client $client) => ['id' => (int) $client->id, 'name' => (string) $client->name, 'abbreviation' => (string) $client->abbreviation, 'legal_name' => $client->legal_name])
            ->all());
    }

    /**
     * Get the client's active contracts, by name.
     *
     * @param int $client
     *
     * @return list<array{id: int, name: string, number: string|null}>
     */
    public function contracts(int $client): array
    {
        return $this->session->read($this->profile, fn () => Contract::query()
            ->index(Auth::user())
            ->where('client_id', $client)
            ->active()
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Contract $contract) => ['id' => (int) $contract->id, 'name' => (string) $contract->name, 'number' => $contract->number])
            ->all());
    }

    /**
     * Get the client the name names: by id, by its name, abbreviation or legal name, or by part of it.
     *
     * @param string $name
     *
     * @return array{id: int, name: string, abbreviation: string, legal_name: string|null}
     * @throws TerminalException
     */
    public function client(string $name): array
    {
        $clients = $this->clients();

        if ($clients === []) {
            throw new TerminalException(trans('terminal.new_invoice.no_clients'));
        }

        return $this->named($name, $clients, fn (array $client) => [$client['name'], $client['abbreviation'], $client['legal_name']], 'client', fn (array $client) => "#{$client['id']} {$client['name']}");
    }

    /**
     * Get the client's contract the name names (by id, its name or number, or part of it), or, without a name, its
     * only one.
     *
     * @param array{id: int, name: string} $client
     * @param string|null $name
     *
     * @return array{id: int, name: string, number: string|null}
     * @throws TerminalException
     */
    public function contract(array $client, ?string $name): array
    {
        $contracts = $this->contracts($client['id']);
        $list = fn (array $contract) => "#{$contract['id']} {$contract['name']}" . ($contract['number'] === null ? '' : " ({$contract['number']})");

        if ($contracts === []) {
            throw $this->webOnly('no_contract');
        }

        if (trim((string) $name) === '') {
            return count($contracts) === 1
                ? $contracts[0]
                : throw new TerminalException(trans('terminal.errors.name_contract', ['contracts' => implode(', ', array_map($list, $contracts))]));
        }

        return $this->named((string) $name, $contracts, fn (array $contract) => [$contract['name'], $contract['number']], 'contract', $list);
    }

    /**
     * Get the month of a period typed as the screens write a month (`11.2026`, `2026-11`), or null.
     *
     * @param string $typed
     *
     * @return CarbonImmutable|null The month's first day.
     */
    public static function monthOf(string $typed): ?CarbonImmutable
    {
        $typed = trim($typed);

        [$year, $month] = match (true) {
            (bool) preg_match('/^(\d{4})-(\d{1,2})$/', $typed, $match) => [(int) $match[1], (int) $match[2]],
            (bool) preg_match('/^(\d{1,2})[.\/](\d{4})$/', $typed, $match) => [(int) $match[2], (int) $match[1]],
            default => [0, 0],
        };

        return $month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100 ? CarbonImmutable::create($year, $month) : null;
    }

    /**
     * Get the month a new invoice is for by default: the one before today's.
     *
     * @param CarbonImmutable|null $today
     *
     * @return CarbonImmutable
     */
    public static function defaultMonth(?CarbonImmutable $today = null): CarbonImmutable
    {
        return ($today ?? CarbonImmutable::today())->startOfMonth()->subMonthNoOverflow();
    }

    /**
     * Get a quantity of hours or an amount typed (a comma for the point, spaces between thousands), as the API takes
     * it, or null when it isn't a positive number with at most two decimals.
     *
     * @param string $typed
     *
     * @return string|null
     */
    public static function quantityOf(string $typed): ?string
    {
        $typed = str_replace([',', ' ', "\u{202F}", "\u{00A0}"], ['.', '', '', ''], trim($typed));

        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $typed) || !Decimal::of($typed)->isPositive()) {
            return null;
        }

        return $typed;
    }

    /**
     * Get what a new invoice of the client, contract and month starts with, as the web app's form asks for it
     * (`GET invoices/defaults`): currency, dates, receiving account and payment sections, the line's description, the
     * contract's hourly rate for the month, the number's preview. A contract the terminal can't make a one-line invoice
     * of is refused.
     *
     * @param array{id: int, name: string} $client
     * @param array{id: int, name: string} $contract
     * @param CarbonImmutable $month
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function defaults(array $client, array $contract, CarbonImmutable $month): array
    {
        $answer = $this->session->apiRead("profiles/{$this->profile->id}/invoices/defaults", [
            'client_id' => $client['id'],
            'contract_id' => $contract['id'],
            'period_start' => $month->startOfMonth()->toDateString(),
            'period_end' => $month->endOfMonth()->toDateString(),
        ]);

        if (!$answer->ok()) {
            throw new TerminalException(self::refusalOf($answer));
        }

        $defaults = (array) $answer->data();

        if (($defaults['charge_type_rates'] ?? []) !== []) {
            throw $this->webOnly('charge_types');
        }

        if (trim((string) ($defaults['description'] ?? '')) === '') {
            throw $this->webOnly('no_description');
        }

        return $defaults;
    }

    /**
     * Get the plan of a draft: what it is for, its figures, and the body the API is sent, as the web app's form sends
     * a one-line invoice (its document settings left to the client's): the hours at the contract's rate, or the amount
     * as one fixed line where it gives no rate; the client's only active project on the line, as the form puts it.
     *
     * @param array{id: int, name: string} $client
     * @param array{id: int, name: string} $contract
     * @param CarbonImmutable $month
     * @param array<string, mixed> $defaults
     * @param string $quantity The hours, or the amount (`quantityOf()`).
     *
     * @return array{
     *     client: array{id: int, name: string},
     *     contract: array{id: int, name: string},
     *     month: string,
     *     hourly: bool,
     *     quantity: string,
     *     unit_price: string,
     *     total: string,
     *     currency: string,
     *     number: string|null,
     *     due_at: string|null,
     *     account: string|null,
     *     body: array<string, mixed>,
     * }
     */
    public function plan(array $client, array $contract, CarbonImmutable $month, array $defaults, string $quantity): array
    {
        $hourly = $defaults['hourly_rate'] !== null;
        $price = $hourly ? Decimal::money($defaults['hourly_rate']) : Decimal::money($quantity);
        $quantity = $hourly ? Decimal::money($quantity) : '1.00';
        $sections = (array) ($defaults['payment_sections'] ?? []);
        $projects = $this->session->read($this->profile, fn () => Project::query()->index(Auth::user())->where('client_id', $client['id'])->active()->pluck('id')->all());
        $accountId = $defaults['receiving_account_id'] ?? null;
        $account = $accountId === null ? null : $this->session->read($this->profile, fn () => Account::query()->index(Auth::user())->find($accountId)?->name);

        return [
            'client' => ['id' => $client['id'], 'name' => $client['name']],
            'contract' => ['id' => $contract['id'], 'name' => $contract['name']],
            'month' => $month->format('Y-m'),
            'hourly' => $hourly,
            'quantity' => $quantity,
            'unit_price' => $price,
            'total' => Decimal::money(Decimal::times($quantity, $price)),
            'currency' => (string) $defaults['currency'],
            'number' => $defaults['number_preview'] ?? null,
            'due_at' => $defaults['due_at'] ?? null,
            'account' => $account === null ? null : (string) $account,
            'body' => [
                'source' => 'generated',
                'client_id' => $client['id'],
                'contract_id' => $contract['id'],
                'receiving_account_id' => $accountId,
                'period_start' => $month->startOfMonth()->toDateString(),
                'period_end' => $month->endOfMonth()->toDateString(),
                'issued_at' => $defaults['issued_at'] ?? null,
                'due_at' => $defaults['due_at'] ?? null,
                'currency' => $defaults['currency'],
                'adjustment_amount' => '0',
                'adjustment_label' => null,
                'notes' => null,
                'locale' => null,
                'payment_purpose_template' => null,
                'act_note_enabled' => null,
                'act_note' => null,
                'show_contract' => null,
                'style' => null,
                'payment_note_enabled' => null,
                'payment_note' => null,
                'other_note_enabled' => null,
                'other_note' => null,
                'payment_sections' => array_map(fn (array $section) => [
                    'requisite_set_id' => $section['requisite_set_id'],
                    'title' => trim((string) ($section['title'] ?? '')) ?: null,
                    'show_title' => count($sections) > 1 || (bool) ($section['show_title'] ?? false),
                ], array_values($sections)),
                'items' => [[
                    'project_id' => count($projects) === 1 ? $projects[0] : null,
                    'charge_type_id' => null,
                    'description' => $defaults['description'],
                    'unit' => $hourly ? ItemUnit::Hour->value : ItemUnit::Fixed->value,
                    'quantity' => $quantity,
                    'unit_price' => $price,
                ]],
            ],
        ];
    }

    /**
     * Get the plan's summary, a line each: the client and contract, the period, the line and the total, the number
     * the freeze would give, the due date, the receiving account.
     *
     * @param array<string, mixed> $plan
     *
     * @return list<array{0: string, 1: string}> Each label and value.
     */
    public function summary(array $plan): array
    {
        $text = $this->text();
        $month = CarbonImmutable::parse($plan['month'] . '-01');
        $period = $text->period(['period_start' => $month->toDateString(), 'period_end' => $month->endOfMonth()->toDateString()]);
        $line = $plan['hourly']
            ? $text->quantity(['quantity' => $plan['quantity'], 'unit' => 'hour', 'unit_price' => $plan['unit_price']])
            : $text->money($plan['unit_price'], $plan['currency']);
        $label = fn (string $field) => trans("terminal.new_invoice.summary.$field");

        return [
            [$label('client'), "{$plan['client']['name']} · {$plan['contract']['name']}"],
            [$label('period'), $period],
            [$label('line'), $line],
            [$label('total'), $text->money($plan['total'], $plan['currency'])],
            [$label('number'), $plan['number'] ?? trans('terminal.new_invoice.number_later')],
            [$label('due'), $text->text->date($plan['due_at'])],
            [$label('account'), $plan['account'] ?? trans('terminal.dash')],
        ];
    }

    /**
     * Create the draft of the plan through the API; get the answer (a refusal too), its data with the number the
     * freeze would give.
     *
     * @param array<string, mixed> $plan
     *
     * @return ApiAnswer
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function create(array $plan): ApiAnswer
    {
        return $this->session->apiWrite('POST', "profiles/{$this->profile->id}/invoices", $plan['body'], ['append' => 'number_preview']);
    }

    /**
     * Freeze the draft through the API: it gets its number and its PDF.
     *
     * @param int $invoice
     *
     * @return ApiAnswer
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function freeze(int $invoice): ApiAnswer
    {
        return $this->session->apiWrite('POST', "profiles/{$this->profile->id}/invoices/$invoice/freeze");
    }

    /**
     * Get the ФОП's invoice's PDF through the API (a read).
     *
     * @param int $invoice
     *
     * @return ApiAnswer
     * @throws TerminalException
     */
    public function pdf(int $invoice): ApiAnswer
    {
        return $this->session->invoicePdf((int) $this->profile->id, $invoice);
    }

    /**
     * Get the field of the form a 422's message belongs under: `client`, `contract`, `month`, `quantity`, or null for
     * the form as a whole.
     *
     * @param string $key The API's field, such as `items.0.quantity`.
     *
     * @return string|null
     */
    public static function fieldOf(string $key): ?string
    {
        return match (true) {
            $key === 'client_id' => 'client',
            $key === 'contract_id' => 'contract',
            in_array($key, ['period_start', 'period_end', 'issued_at'], true) => 'month',
            in_array($key, ['items.0.quantity', 'items.0.unit_price'], true) => 'quantity',
            default => null,
        };
    }

    /**
     * Get a refusal's message: the API's own, or its first field's, or its status.
     *
     * @param ApiAnswer $answer
     *
     * @return string
     */
    public static function refusalOf(ApiAnswer $answer): string
    {
        $errors = $answer->errors();
        $first = $errors === [] ? null : (array_values($errors)[0][0] ?? null);

        return match (true) {
            $answer->status === 422 && is_string($first) => $first,
            $answer->message() !== null => $answer->message(),
            is_string($first) => $first,
            default => "HTTP $answer->status",
        };
    }

    /**
     * Get the refusal of an invoice the terminal can't make, for the reason.
     *
     * @param string $reason `charge_types`, `no_contract` or `no_description`.
     *
     * @return TerminalException
     */
    protected function webOnly(string $reason): TerminalException
    {
        return new TerminalException(trans('terminal.new_invoice.web_only', ['reason' => trans("terminal.new_invoice.reasons.$reason")]));
    }

    /**
     * Find the record the name names, among the records: by id, by a name exactly (any case), else by part of a name.
     *
     * @template TRecord of array{id: int}
     *
     * @param string $name
     * @param list<TRecord> $records
     * @param callable(TRecord): list<string|null> $names
     * @param string $kind `client` or `contract`, for the messages.
     * @param callable(TRecord): string $listed How a record is listed in a message.
     *
     * @return TRecord
     * @throws TerminalException
     */
    protected function named(string $name, array $records, callable $names, string $kind, callable $listed): array
    {
        $name = trim($name);
        $list = fn (array $records) => implode(', ', array_map($listed, $records));
        $plural = "{$kind}s";

        if (ctype_digit($name)) {
            return array_find($records, fn (array $record) => $record['id'] === (int) $name)
                ?? throw new TerminalException(trans("terminal.errors.no_{$kind}_id", ['id' => $name, $plural => $list($records)]));
        }

        $needle = mb_strtolower($name);
        $lower = fn (array $record) => array_map('mb_strtolower', array_filter($names($record), fn (?string $known) => $known !== null && $known !== ''));
        $exact = array_values(array_filter($records, fn (array $record) => in_array($needle, $lower($record), true)));
        $matches = $exact !== [] ? $exact : array_values(array_filter($records, fn (array $record) => array_any($lower($record), fn (string $known) => str_contains($known, $needle))));

        return match (count($matches)) {
            1 => $matches[0],
            0 => throw new TerminalException(trans("terminal.errors.no_{$kind}_name", ['name' => $name, $plural => $list($records)])),
            default => throw new TerminalException(trans("terminal.errors.several_{$plural}", ['name' => $name, $plural => $list($matches)])),
        };
    }
}
