<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use PryTax\Enums\InvoiceStatus;
use PryTax\Enums\ItemUnit;
use PryTax\Helpers\Decimal;
use PryTax\Models\Account;
use PryTax\Models\ChargeType;
use PryTax\Models\Client;
use PryTax\Models\Contract;
use PryTax\Models\Invoice;
use PryTax\Models\InvoiceItem;
use PryTax\Models\Profile;
use PryTax\Models\Project;

/**
 * Class NewInvoice.
 *
 * The terminal's new invoice of a ФОП, made in one of two ways (fix plan 1, session 1b). **As the last one**
 * (`AS_LAST`): the lines of the client's last invoice under the contract (`template()`) are repeated in their order,
 * each with its project, work type, unit and description; an hour line at the contract's rate for the new period for
 * its work type (`invoices/defaults`: `hourly_rate`, `charge_type_rates`), never the old price, a fixed line with the
 * amount typed (`lines()`, `linesPlan()`); a line left out (no hours) isn't sent. **One line** (`ONE_LINE`, design §4,
 * decision 4): a month's hours at the contract's rate, or an amount where it gives no rate, offered while the client
 * has no active work types. Everything else as the web app's «Новий інвойс» starts it, from `GET invoices/defaults`
 * (the currency, the dates, the receiving account and its payment sections, the number the freeze would give). What
 * the terminal can't repeat faithfully is refused with "make it in the web app", saying why: a client with work types
 * and nothing to repeat, or without an active contract (as soon as it is chosen, `assertInvoiceable()`,
 * `assertContract()`), a line whose work type or project is no longer active or whose work type has no rate for the
 * period, a line in pieces or a fixed one of another quantity than one, a contract now in another currency, an
 * adjustment on the last invoice. The month is one from the contract's start to twelve months ahead of today
 * (`monthError()`); one not ended yet is allowed, and the summary says so. The draft is sent as the web app's form
 * sends it, through the app's own API (`POST invoices`, then `POST invoices/{id}/freeze` when asked). The clients and
 * contracts are read as the user sees them, in a rolled-back read, and named by id or part of a name, as `--profile`
 * names a ФОП.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class NewInvoice
{
    /**
     * The way of the lines of the client's last invoice under the contract.
     *
     * @var string
     */
    public const string AS_LAST = 'as_last';

    /**
     * The way of one line from the contract.
     *
     * @var string
     */
    public const string ONE_LINE = 'one_line';

    /**
     * The ФОП's active clients, once read.
     *
     * @var list<array{id: int, name: string, abbreviation: string, legal_name: string|null}>|null
     */
    protected ?array $clients = null;

    /**
     * Whether each client has active work types (charge types), once read, by the client's id.
     *
     * @var array<int, bool>
     */
    protected array $chargeTypes = [];

    /**
     * The last invoice of each contract to repeat, or false for none, once read, by the contract's id.
     *
     * @var array<int, array<string, mixed>|false>
     */
    protected array $templates = [];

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
     * @return list<array{id: int, name: string, number: string|null, started_at: string|null, ends_at: string|null}>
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
            ->map(fn (Contract $contract) => ['id' => (int) $contract->id, 'name' => (string) $contract->name, 'number' => $contract->number, 'started_at' => $contract->started_at?->toDateString(), 'ends_at' => $contract->ends_at?->toDateString()])
            ->all());
    }

    /**
     * Refuse, as soon as it is chosen, a client the terminal can't make an invoice of: one without an active contract,
     * or one with active work types (whose lines the web app's form asks) and no earlier invoice to repeat under any of
     * its active contracts.
     *
     * @param array{id: int} $client
     *
     * @return void
     * @throws TerminalException
     */
    public function assertInvoiceable(array $client): void
    {
        $contracts = $this->contracts($client['id']);

        if ($contracts === []) {
            throw $this->webOnly('no_contract');
        }

        if ($this->hasChargeTypes($client['id']) && !array_any($contracts, fn (array $contract) => $this->template($contract) !== null)) {
            throw $this->webOnly('first_in_web');
        }
    }

    /**
     * Refuse, as soon as it is chosen, a contract of a client with work types that has no earlier invoice to repeat.
     *
     * @param array{id: int} $client
     * @param array{id: int} $contract
     *
     * @return void
     * @throws TerminalException
     */
    public function assertContract(array $client, array $contract): void
    {
        if ($this->ways($client, $contract) === []) {
            throw $this->webOnly('first_in_web');
        }
    }

    /**
     * Get the ways a new invoice of the client and contract can be made, in the order the form offers them: as the
     * last one, when the contract has an invoice to repeat; one line, while the client has no active work types.
     *
     * @param array{id: int} $client
     * @param array{id: int} $contract
     *
     * @return list<string>
     */
    public function ways(array $client, array $contract): array
    {
        return array_values(array_filter([
            $this->template($contract) === null ? null : self::AS_LAST,
            $this->hasChargeTypes($client['id']) ? null : self::ONE_LINE,
        ]));
    }

    /**
     * Determine if the client has active work types (charge types) of its own.
     *
     * @param int $client
     *
     * @return bool
     */
    public function hasChargeTypes(int $client): bool
    {
        return $this->chargeTypes[$client] ??= (bool) $this->session->read($this->profile, fn () => ChargeType::query()->where('client_id', $client)->where('is_active', true)->exists());
    }

    /**
     * Get the invoice a new one of the contract repeats, or null: the contract's latest invoice with lines (by period
     * end, then issue date, then id) that is neither a draft nor cancelled nor deleted, generated or uploaded, never a
     * virtual record (which has no lines of its own), as the user sees it; with its lines in their order, and whether
     * each line's project and work type are still the client's and active.
     *
     * @param array{id: int} $contract
     *
     * @return array{
     *     id: int,
     *     number: string|null,
     *     source: string,
     *     period_start: string,
     *     period_end: string,
     *     currency: string,
     *     adjustment_amount: string,
     *     adjustment_label: string|null,
     *     items: list<array{position: int, project_id: int|null, project_code: string|null, project_active: bool|null, charge_type_id: int|null, charge_type: string|null, charge_type_active: bool|null, description: string, unit: string, quantity: string, unit_price: string, amount: string}>,
     * }|null
     */
    public function template(array $contract): ?array
    {
        $template = $this->templates[$contract['id']] ??= $this->session->read($this->profile, function () use ($contract) {
            $invoice = Invoice::query()
                ->index(Auth::user())
                ->documents()
                ->where('contract_id', $contract['id'])
                ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value])
                ->whereHas('items')
                ->orderByDesc('period_end')
                ->orderByDesc('issued_at')
                ->orderByDesc('id')
                ->with('items')
                ->first();

            if ($invoice === null) {
                return false;
            }

            $projects = Project::query()->where('client_id', $invoice->client_id)->pluck('is_active', 'id');
            $chargeTypes = ChargeType::query()->where('client_id', $invoice->client_id)->pluck('is_active', 'id');

            return [
                'id' => (int) $invoice->id,
                'number' => $invoice->number,
                'source' => $invoice->source->value,
                'period_start' => $invoice->period_start->toDateString(),
                'period_end' => $invoice->period_end->toDateString(),
                'currency' => (string) $invoice->currency,
                'adjustment_amount' => Decimal::money($invoice->adjustment_amount),
                'adjustment_label' => $invoice->adjustment_label,
                'items' => $invoice->items->map(fn (InvoiceItem $item) => [
                    'position' => (int) $item->position,
                    'project_id' => $item->project_id,
                    'project_code' => $item->project_code,
                    'project_active' => $item->project_id === null ? null : (bool) ($projects[$item->project_id] ?? false),
                    'charge_type_id' => $item->charge_type_id,
                    'charge_type' => $item->charge_type,
                    'charge_type_active' => $item->charge_type_id === null ? null : (bool) ($chargeTypes[$item->charge_type_id] ?? false),
                    'description' => (string) $item->description,
                    'unit' => $item->unit->value,
                    'quantity' => Decimal::money($item->quantity),
                    'unit_price' => Decimal::money($item->unit_price),
                    'amount' => Decimal::money($item->amount),
                ])->values()->all(),
            ];
        });

        return $template === false ? null : $template;
    }

    /**
     * Get the months a new invoice of the contract may be for: from the month the contract starts (any, without a
     * start) to the month it ends (one that begins after its end date is refused), and never more than twelve months
     * ahead of today's.
     *
     * @param array{started_at?: string|null, ends_at?: string|null} $contract
     * @param CarbonImmutable|null $today
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable, 2: CarbonImmutable|null} The first month's first day,
     *                                                                                     the last a year ahead allows, and the last the contract's end allows (null without an end).
     */
    public static function monthsOf(array $contract, ?CarbonImmutable $today = null): array
    {
        $started = $contract['started_at'] ?? null;
        $ends = $contract['ends_at'] ?? null;

        return [
            $started === null ? null : CarbonImmutable::parse($started)->startOfMonth(),
            ($today ?? CarbonImmutable::today())->startOfMonth()->addMonthsNoOverflow(12),
            $ends === null ? null : CarbonImmutable::parse($ends)->startOfMonth(),
        ];
    }

    /**
     * Get why a month can't be a new invoice's of the contract, as the form says it under the field, or null: before
     * the contract starts, beginning after it ended, or more than twelve months ahead of today's.
     *
     * @param array{started_at?: string|null, ends_at?: string|null} $contract
     * @param CarbonImmutable $month
     *
     * @return string|null
     */
    public function monthError(array $contract, CarbonImmutable $month): ?string
    {
        [$first, $last, $ended] = self::monthsOf($contract);
        $month = $month->startOfMonth();

        return match (true) {
            $first !== null && $month->lt($first) => trans('terminal.new_invoice.before_contract', ['date' => $this->text()->text->date($contract['started_at']), 'month' => self::monthText($first)]),
            $ended !== null && $month->gt($ended) => trans('terminal.new_invoice.after_contract', ['date' => $this->text()->text->date($contract['ends_at']), 'month' => self::monthText($ended)]),
            $month->gt($last) => trans('terminal.new_invoice.too_far', ['month' => self::monthText($last)]),
            default => null,
        };
    }

    /**
     * Refuse a month given by an option (`--period`) that can't be a new invoice's of the contract, saying why: as
     * `monthError()` refuses it.
     *
     * @param array{started_at?: string|null, ends_at?: string|null} $contract
     * @param CarbonImmutable $month
     *
     * @return void
     * @throws TerminalException
     */
    public function assertMonth(array $contract, CarbonImmutable $month): void
    {
        [$first, $last, $ended] = self::monthsOf($contract);
        $month = $month->startOfMonth();

        if ($first !== null && $month->lt($first)) {
            throw new TerminalException(trans('terminal.errors.month_before_contract', ['month' => self::monthText($month), 'date' => $this->text()->text->date($contract['started_at'])]));
        }

        if ($ended !== null && $month->gt($ended)) {
            throw new TerminalException(trans('terminal.errors.month_after_contract', ['month' => self::monthText($month), 'date' => $this->text()->text->date($contract['ends_at'])]));
        }

        if ($month->gt($last)) {
            throw new TerminalException(trans('terminal.errors.month_too_far', ['month' => self::monthText($month), 'latest' => self::monthText($last)]));
        }
    }

    /**
     * Write a month as the screens do (`11.2026`, `2026-11`).
     *
     * @param CarbonImmutable $month
     *
     * @return string
     */
    public static function monthText(CarbonImmutable $month): string
    {
        return trans('terminal.invoices.month', ['month' => $month->format('m'), 'year' => $month->format('Y')]);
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
     * Get the month a new invoice is for by default: repeating the last one (its `template()` given), the month after
     * the one its period ends in, but never later than today's; else the one before today's.
     *
     * @param CarbonImmutable|null $today
     * @param array{period_end: string}|null $template The invoice repeated, when it is made as the last one.
     *
     * @return CarbonImmutable The month's first day.
     */
    public static function defaultMonth(?CarbonImmutable $today = null, ?array $template = null): CarbonImmutable
    {
        $current = ($today ?? CarbonImmutable::today())->startOfMonth();

        if ($template === null) {
            return $current->subMonthNoOverflow();
        }

        return CarbonImmutable::parse($template['period_end'])->startOfMonth()->addMonthNoOverflow()->min($current);
    }

    /**
     * Get the client's invoices under the contract whose period overlaps the month (drafts too; not cancelled, deleted
     * or virtual records), as the user sees them, by their period: each named by its number, a draft by the number its
     * freeze would give.
     *
     * @param array{id: int} $client
     * @param array{id: int} $contract
     * @param CarbonImmutable $month
     *
     * @return list<string>
     */
    public function overlapping(array $client, array $contract, CarbonImmutable $month): array
    {
        return $this->session->read($this->profile, fn () => Invoice::query()
            ->index(Auth::user())
            ->documents()
            ->where('client_id', $client['id'])
            ->where('contract_id', $contract['id'])
            ->where('status', '<>', InvoiceStatus::Cancelled->value)
            ->whereDate('period_start', '<=', $month->endOfMonth()->toDateString())
            ->whereDate('period_end', '>=', $month->startOfMonth()->toDateString())
            ->orderBy('period_start')
            ->orderBy('id')
            ->get()
            ->map(function (Invoice $invoice) {
                [$number, $isPreview] = InvoicesData::numberOf($invoice);
                $number ??= '#' . $invoice->id;

                return $isPreview ? trans('terminal.new_invoice.overlap_draft', ['number' => $number]) : $number;
            })
            ->all());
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
     * contract's hourly rate for the month and its work types' rates, the number's preview. For one line, a contract
     * the terminal can't make a one-line invoice of is refused; the lines of the last one are checked by `lines()`.
     *
     * @param array{id: int, name: string} $client
     * @param array{id: int, name: string} $contract
     * @param CarbonImmutable $month
     * @param string $way `ONE_LINE` or `AS_LAST`.
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function defaults(array $client, array $contract, CarbonImmutable $month, string $way = self::ONE_LINE): array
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

        if ($way === self::AS_LAST) {
            return $defaults;
        }

        if (($defaults['charge_type_rates'] ?? []) !== []) {
            throw $this->webOnly('charge_types');
        }

        if (trim((string) ($defaults['description'] ?? '')) === '') {
            throw $this->webOnly('no_description');
        }

        return $defaults;
    }

    /**
     * Get the plan of a draft of one line (`ONE_LINE`): what it is for, its figures, and the body the API is sent, as
     * the web app's form sends a one-line invoice (its document settings left to the client's): the hours at the contract's rate, or the amount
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
     *     way: string,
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
        $projects = $this->session->read($this->profile, fn () => Project::query()->index(Auth::user())->where('client_id', $client['id'])->active()->pluck('id')->all());

        return [
            ...$this->planOf($client, $contract, $month, $defaults, [[
                'project_id' => count($projects) === 1 ? $projects[0] : null,
                'charge_type_id' => null,
                'description' => $defaults['description'],
                'unit' => $hourly ? ItemUnit::Hour->value : ItemUnit::Fixed->value,
                'quantity' => $quantity,
                'unit_price' => $price,
            ]]),
            'way' => self::ONE_LINE,
            'hourly' => $hourly,
            'quantity' => $quantity,
            'unit_price' => $price,
        ];
    }

    /**
     * Get the lines of the last invoice as a new one of the month repeats them, in their order: each with its project,
     * work type, unit and description, and what is asked of it: an hour line its hours, at the contract's rate for the
     * new period for its work type (`charge_type_rates`, else `hourly_rate`), a fixed line its amount, the last one
     * filled in. A description that names the last invoice's month (`August 2026`, `серпень 2026`) names the new one.
     * What the terminal can't repeat faithfully is refused, saying why.
     *
     * @param array<string, mixed> $template As `template()` gives it.
     * @param array<string, mixed> $defaults As `defaults()` gives them.
     * @param CarbonImmutable $month
     *
     * @return list<array{index: int, kind: string, project_id: int|null, project: string|null, charge_type_id: int|null, charge_type: string|null, description: string, renamed: array{0: string, 1: string}|null, unit: string, unit_price: string|null, last: string|null}>
     * @throws TerminalException
     */
    public function lines(array $template, array $defaults, CarbonImmutable $month): array
    {
        $number = $template['number'] ?? '#' . $template['id'];
        $this->assertRepeatable($template);

        if ($template['currency'] !== $defaults['currency']) {
            throw $this->webOnly('currency', ['number' => $number, 'template' => $template['currency'], 'currency' => $defaults['currency']]);
        }

        $rates = array_column((array) ($defaults['charge_type_rates'] ?? []), 'hourly_rate', 'charge_type_id');
        $lines = [];

        foreach (array_values($template['items']) as $index => $item) {
            $line = ['line' => $index + 1];
            $hourly = $item['unit'] === ItemUnit::Hour->value;
            $rate = !$hourly ? null : ($item['charge_type_id'] === null ? ($defaults['hourly_rate'] ?? null) : ($rates[$item['charge_type_id']] ?? null));

            if ($hourly && $rate === null) {
                throw $this->webOnly('no_rate', [...$line, 'month' => self::monthText($month), 'type' => $item['charge_type'] ?? trans('terminal.new_invoice.no_type')]);
            }

            [$description, $renamed] = self::renamed($item['description'], $template, $month);
            $lines[] = [
                'index' => $index,
                'kind' => $hourly ? 'hours' : 'amount',
                'project_id' => $item['project_id'],
                'project' => $item['project_code'],
                'charge_type_id' => $item['charge_type_id'],
                'charge_type' => $item['charge_type'],
                'description' => $description,
                'renamed' => $renamed,
                'unit' => $item['unit'],
                'unit_price' => $rate === null ? null : Decimal::money($rate),
                'last' => $hourly ? null : $item['amount'],
            ];
        }

        return $lines;
    }

    /**
     * Refuse, as soon as the client and contract are chosen (before the month and the lines are asked), a last
     * invoice the terminal can't repeat faithfully whatever the month: an adjustment on it, a line whose project or
     * work type is no longer active or gone, a line in pieces, a fixed one of another quantity than one. What only the
     * month tells (a work type without a rate for it, the contract's currency then) is refused by `lines()`.
     *
     * @param array<string, mixed> $template As `template()` gives it.
     *
     * @return void
     * @throws TerminalException
     */
    public function assertRepeatable(array $template): void
    {
        $number = $template['number'] ?? '#' . $template['id'];

        if (Decimal::of($template['adjustment_amount'])->isZero() === false) {
            throw $this->webOnly('adjustment', ['number' => $number, 'amount' => $this->text()->money($template['adjustment_amount'], $template['currency']), 'label' => trim((string) $template['adjustment_label']) ?: trans('terminal.dash')]);
        }

        foreach (array_values($template['items']) as $index => $item) {
            $line = ['line' => $index + 1];

            if ($item['project_code'] !== null && $item['project_active'] !== true) {
                throw $this->webOnly($item['project_id'] === null ? 'project_gone' : 'project_inactive', [...$line, 'project' => $item['project_code']]);
            }

            if ($item['charge_type'] !== null && $item['charge_type_active'] !== true) {
                throw $this->webOnly($item['charge_type_id'] === null ? 'charge_type_gone' : 'charge_type_inactive', [...$line, 'type' => $item['charge_type']]);
            }

            if ($item['unit'] === ItemUnit::Item->value) {
                throw $this->webOnly('pieces', $line);
            }

            if ($item['unit'] !== ItemUnit::Hour->value && !Decimal::of($item['quantity'])->isEqualTo(1)) {
                throw $this->webOnly('fixed_quantity', [...$line, 'quantity' => $item['quantity']]);
            }
        }
    }

    /**
     * Get one line's value from the options (`--hours`, `--amount`) and which of them gave it, or nulls for none;
     * refused when more than one is given (one line takes one), or one that isn't a positive number.
     *
     * @param list<string> $hours
     * @param list<string> $amounts
     *
     * @return array{0: string|null, 1: string|null}
     * @throws TerminalException
     */
    public static function oneValue(array $hours, array $amounts): array
    {
        if (count($hours) + count($amounts) > 1) {
            throw new TerminalException(trans($hours !== [] && $amounts !== [] ? 'terminal.errors.hours_and_amount' : 'terminal.errors.one_value'));
        }

        foreach (['hours' => $hours, 'amount' => $amounts] as $kind => $values) {
            foreach ($values as $value) {
                return [self::quantityOf($value) ?? throw new TerminalException(trans('terminal.errors.quantity', ['value' => $value])), $kind];
            }
        }

        return [null, null];
    }

    /**
     * Get each line's value from the options as the last one takes them, by the line's index: the `--hours` given, one
     * per hour line in the lines' order, and the `--amount` given, one per fixed line likewise (`0` leaves a line out);
     * null when neither is given; refused unless each line of a kind has its value.
     *
     * @param array<string, mixed> $template
     * @param list<array{index: int, kind: string}> $lines
     * @param list<string> $hours
     * @param list<string> $amounts
     *
     * @return array<int, string>|null
     * @throws TerminalException
     */
    public function valuesOf(array $template, array $lines, array $hours, array $amounts): ?array
    {
        if ($hours === [] && $amounts === []) {
            return null;
        }

        $given = ['hours' => array_values($hours), 'amount' => array_values($amounts)];
        $counts = array_count_values(array_column($lines, 'kind')) + ['hours' => 0, 'amount' => 0];

        if (count($given['hours']) !== $counts['hours'] || count($given['amount']) !== $counts['amount']) {
            throw new TerminalException(trans('terminal.errors.line_values', ['number' => $template['number'] ?? "#{$template['id']}", 'hours' => $counts['hours'], 'amounts' => $counts['amount']]));
        }

        $values = [];

        foreach ($lines as $line) {
            $value = (string) array_shift($given[$line['kind']]);
            $values[$line['index']] = self::lineValueOf($value) === false ? throw new TerminalException(trans('terminal.errors.quantity', ['value' => $value])) : $value;
        }

        return $values;
    }

    /**
     * Get the descriptions from the options (`--description`), one per line in the lines' order, by the line's index;
     * an empty one keeps the line's own. Refused when more are given than there are lines.
     *
     * @param array<string, mixed> $template
     * @param list<array{index: int}> $lines
     * @param list<string> $descriptions
     *
     * @return array<int, string>
     * @throws TerminalException
     */
    public function descriptionsOf(array $template, array $lines, array $descriptions): array
    {
        if (count($descriptions) > count($lines)) {
            throw new TerminalException(trans('terminal.errors.descriptions', ['number' => $template['number'] ?? "#{$template['id']}", 'lines' => count($lines)]));
        }

        $given = [];

        foreach (array_values($descriptions) as $position => $description) {
            if (trim($description) !== '') {
                $given[$lines[$position]['index']] = trim($description);
            }
        }

        return $given;
    }

    /**
     * Get the plan of a draft with the lines of the last invoice: each line with the value given for it (its hours or
     * its amount, as the API takes it; null leaves it out) and its description (the one given, else its own), in their
     * order, as the web app's form sends lines with projects and work types.
     *
     * @param array{id: int, name: string} $client
     * @param array{id: int, name: string} $contract
     * @param CarbonImmutable $month
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $template As `template()` gives it.
     * @param list<array<string, mixed>> $lines As `lines()` gives them.
     * @param array<int, string|null> $values The hours or amount of each line, by its index; null leaves it out.
     * @param array<int, string> $descriptions The descriptions given, by the line's index.
     *
     * @return array<string, mixed>
     */
    public function linesPlan(array $client, array $contract, CarbonImmutable $month, array $defaults, array $template, array $lines, array $values, array $descriptions = []): array
    {
        $planned = [];
        $items = [];
        $kept = [];

        foreach ($lines as $line) {
            $value = $values[$line['index']] ?? null;
            $description = trim((string) ($descriptions[$line['index']] ?? '')) !== '' ? trim($descriptions[$line['index']]) : $line['description'];
            $quantity = $value === null ? null : ($line['kind'] === 'hours' ? Decimal::money($value) : '1.00');
            $price = $value === null ? null : ($line['kind'] === 'hours' ? $line['unit_price'] : Decimal::money($value));
            $planned[] = [
                ...$line,
                'description' => $description,
                'renamed' => $description === $line['description'] ? $line['renamed'] : null,
                'quantity' => $quantity,
                'unit_price' => $price ?? $line['unit_price'],
                'amount' => $value === null ? null : Decimal::money(Decimal::times($quantity, $price)),
            ];

            if ($value !== null) {
                $kept[] = $line['index'];
                $items[] = [
                    'project_id' => $line['project_id'],
                    'charge_type_id' => $line['charge_type_id'],
                    'description' => $description,
                    'unit' => $line['unit'],
                    'quantity' => $quantity,
                    'unit_price' => $price,
                ];
            }
        }

        return [
            ...$this->planOf($client, $contract, $month, $defaults, $items),
            'way' => self::AS_LAST,
            'template' => ['id' => $template['id'], 'number' => $template['number'], 'period_start' => $template['period_start'], 'period_end' => $template['period_end']],
            'lines' => $planned,
            'kept' => $kept,
        ];
    }

    /**
     * Get the description of a line with the last invoice's month, where it names it as `August 2026` or
     * `серпень 2026` (the last invoice within one month), named as the new month in the same language and case; and
     * what was renamed, or null.
     *
     * @param string $description
     * @param array{period_start: string, period_end: string} $template
     * @param CarbonImmutable $month
     *
     * @return array{0: string, 1: array{0: string, 1: string}|null}
     */
    public static function renamed(string $description, array $template, CarbonImmutable $month): array
    {
        $old = CarbonImmutable::parse($template['period_start']);

        if (!$old->isSameMonth(CarbonImmutable::parse($template['period_end'])) || $old->isSameMonth($month)) {
            return [$description, null];
        }

        $renamed = null;

        foreach (['en', 'uk'] as $locale) {
            $from = $old->locale($locale)->translatedFormat('F');
            $to = $month->locale($locale)->translatedFormat('F');
            $pattern = '/(?<!\pL)(' . preg_quote($from, '/') . ') ' . $old->year . '(?!\d)/iu';

            $description = (string) preg_replace_callback($pattern, function (array $match) use ($to, $month, &$renamed) {
                $name = mb_strtoupper(mb_substr($match[1], 0, 1)) === mb_substr($match[1], 0, 1) ? mb_strtoupper(mb_substr($to, 0, 1)) . mb_substr($to, 1) : $to;
                $renamed ??= [$match[0], "$name $month->year"];

                return "$name $month->year";
            }, $description);
        }

        return [$description, $renamed];
    }

    /**
     * Get what both ways' plans share: what the draft is for, its total, and the body the API is sent, as the web
     * app's form sends it (its document settings left to the client's), with the items given.
     *
     * @param array{id: int, name: string} $client
     * @param array{id: int, name: string} $contract
     * @param CarbonImmutable $month
     * @param array<string, mixed> $defaults
     * @param list<array{project_id: int|null, charge_type_id: int|null, description: string, unit: string, quantity: string, unit_price: string}> $items
     *
     * @return array<string, mixed>
     */
    protected function planOf(array $client, array $contract, CarbonImmutable $month, array $defaults, array $items): array
    {
        $sections = (array) ($defaults['payment_sections'] ?? []);
        $accountId = $defaults['receiving_account_id'] ?? null;
        $account = $accountId === null ? null : $this->session->read($this->profile, fn () => Account::query()->index(Auth::user())->find($accountId)?->name);

        return [
            'client' => ['id' => $client['id'], 'name' => $client['name']],
            'contract' => ['id' => $contract['id'], 'name' => $contract['name']],
            'month' => $month->format('Y-m'),
            'total' => Decimal::money(Decimal::sum(array_map(fn (array $item) => Decimal::money(Decimal::times($item['quantity'], $item['unit_price'])), $items))),
            'currency' => (string) $defaults['currency'],
            'number' => $defaults['number_preview'] ?? null,
            'due_at' => $defaults['due_at'] ?? null,
            'account' => $account === null ? null : (string) $account,
            'overlaps' => $this->overlapping($client, $contract, $month),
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
                'items' => $items,
            ],
        ];
    }

    /**
     * Get the plan's summary, a row each: the client and contract, the period; for one line the line, for the lines
     * of the last one which invoice they repeat and every line, numbered (its project and work type, its description,
     * quantity × price and amount, or that it is left out); the total, the number the freeze would give, the due date,
     * the receiving account; and notes: the client's invoices under the contract that already cover the month, a month
     * that hasn't ended yet, a description whose month was renamed, a due date already past. One line shows the description that will stand on
     * the invoice, its figures under it. A row with an empty label goes on the row before it.
     *
     * @param array<string, mixed> $plan
     * @param bool $options Whether each line says the option that gives its value (`--hours #2`), for the command.
     *
     * @return list<array{0: string, 1: string}> Each label and value.
     */
    public function summary(array $plan, bool $options = false): array
    {
        $text = $this->text();
        $month = CarbonImmutable::parse($plan['month'] . '-01');
        $period = $text->period(['period_start' => $month->toDateString(), 'period_end' => $month->endOfMonth()->toDateString()]);
        $label = fn (string $field, array $replace = []) => trans("terminal.new_invoice.summary.$field", $replace);
        $rows = [
            [$label('client'), "{$plan['client']['name']} · {$plan['contract']['name']}"],
            [$label('period'), $period],
        ];
        $notes = [];

        if (($plan['way'] ?? self::ONE_LINE) === self::ONE_LINE) {
            // The description that will stand on the invoice, then the line's figures under it
            $rows[] = [$label('line'), (string) ($plan['body']['items'][0]['description'] ?? '')];
            $rows[] = ['', $plan['hourly']
                ? $text->quantity(['quantity' => $plan['quantity'], 'unit' => 'hour', 'unit_price' => $plan['unit_price']]) . ' = ' . $text->money($plan['total'], $plan['currency'])
                : $text->money($plan['unit_price'], $plan['currency'])];
        } else {
            $rows[] = [$label('as_last'), self::templateName($plan['template'], $text)];
            $nth = ['hours' => 0, 'amount' => 0];
            $start = CarbonImmutable::parse($plan['template']['period_start']);
            $end = CarbonImmutable::parse($plan['template']['period_end']);

            // The new invoice is a month's: a description of another span (a quarter, part of a month) is to be checked
            if ($start->day !== 1 || !$end->isSameMonth($start) || $end->day !== $end->daysInMonth) {
                $notes[] = trans('terminal.new_invoice.not_a_month', ['period' => $text->period($plan['template'])]);
            }

            foreach ($plan['lines'] as $line) {
                $nth[$line['kind']]++;
                $head = self::headOf($line);
                $rows[] = [$label('line_n', ['n' => $line['index'] + 1]), $head ?? $line['description']];

                if ($head !== null) {
                    $rows[] = ['', $line['description']];
                }

                $figures = match (true) {
                    $line['quantity'] === null => trans('terminal.new_invoice.left_out'),
                    $line['kind'] === 'hours' => $text->quantity(['quantity' => $line['quantity'], 'unit' => 'hour', 'unit_price' => $line['unit_price']]) . ' = ' . $text->money($line['amount'], $plan['currency']),
                    default => $text->money($line['amount'], $plan['currency']),
                };
                $rows[] = ['', $figures . ($options ? ' ' . trans('terminal.new_invoice.option_of', ['option' => "--{$line['kind']}", 'n' => $nth[$line['kind']]]) : '')];

                if ($line['renamed'] !== null) {
                    $notes[] = trans('terminal.new_invoice.renamed', ['line' => $line['index'] + 1, 'from' => $line['renamed'][0], 'to' => $line['renamed'][1]]);
                }
            }
        }

        array_push($rows,
            [$label('total'), $text->money($plan['total'], $plan['currency'])],
            [$label('number'), $plan['number'] ?? trans('terminal.new_invoice.number_later')],
            [$label('due'), $text->text->date($plan['due_at'])],
            [$label('account'), $plan['account'] ?? trans('terminal.dash')],
        );

        // A due date already past (an old month, its dates the contract's) is allowed, and said
        if (($plan['due_at'] ?? null) !== null && CarbonImmutable::parse($plan['due_at'])->lt(CarbonImmutable::today())) {
            $notes[] = trans('terminal.new_invoice.due_past', ['date' => $text->text->date($plan['due_at'])]);
        }

        // A month that hasn't ended yet is allowed, and said
        if ($month->endOfMonth()->startOfDay()->gte(CarbonImmutable::today())) {
            array_unshift($notes, trans('terminal.new_invoice.not_ended', ['date' => $text->text->date($month->endOfMonth()->toDateString())]));
        }

        // A month the client already has an invoice for under the contract is allowed, and said first
        if (($plan['overlaps'] ?? []) !== []) {
            array_unshift($notes, trans('terminal.new_invoice.overlap', ['month' => self::monthText($month), 'invoices' => implode(', ', $plan['overlaps'])]));
        }

        foreach ($notes as $index => $note) {
            $rows[] = [$index === 0 ? $label('note') : '', $note];
        }

        return $rows;
    }

    /**
     * Get the summary's lines: each label padded, and its value wrapped by words to the width beside the labels, the
     * following lines under the value; nothing cut. Without a width, nothing is wrapped.
     *
     * @param list<array{0: string, 1: string}> $rows As `summary()` gives them.
     * @param int|null $width
     * @param string $indent What each line starts with.
     *
     * @return list<string>
     */
    public static function summaryLines(array $rows, ?int $width = null, string $indent = ''): array
    {
        $labels = max(array_map(fn (array $row) => Cells::width($row[0]), $rows));
        $lines = [];

        foreach ($rows as [$label, $value]) {
            $wrapped = $width === null ? [$value] : self::wrapText($value, max(10, $width - Cells::width($indent) - $labels - 2));

            foreach ($wrapped as $index => $part) {
                $lines[] = rtrim($indent . Cells::pad($index === 0 ? $label : '', $labels) . '  ' . $part);
            }
        }

        return $lines;
    }

    /**
     * Wrap a text by words into lines of at most the width; a word wider than a line is broken across lines, never
     * cut.
     *
     * @param string $text
     * @param int $width
     *
     * @return list<string>
     */
    public static function wrapText(string $text, int $width): array
    {
        $lines = [];

        foreach (Frame::wrap($text, max(1, $width)) as $line) {
            while (Cells::width($line) > $width) {
                $head = mb_strimwidth($line, 0, $width);
                $lines[] = $head;
                $line = mb_substr($line, mb_strlen($head));
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Get how a line is headed: its project and work type, such as `PROTO · Billable`, or null for neither.
     *
     * @param array{project: string|null, charge_type: string|null} $line
     *
     * @return string|null
     */
    public static function headOf(array $line): ?string
    {
        $head = implode(' · ', array_filter([$line['project'], $line['charge_type']], fn (?string $part) => $part !== null && $part !== ''));

        return $head === '' ? null : $head;
    }

    /**
     * Name the invoice a new one repeats: its number (or id) and period, such as `BL-2026-10-14-13 · 01.10–14.10.2026`.
     *
     * @param array{id: int, number: string|null, period_start: string, period_end: string} $template
     * @param InvoiceText $text
     *
     * @return string
     */
    public static function templateName(array $template, InvoiceText $text): string
    {
        return ($template['number'] ?? "#{$template['id']}") . ' · ' . $text->period($template);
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
     * Get the field of the form a 422's message belongs under: `client`, `contract`, `month`, `quantity` (one line's),
     * `line.<n>` (a line of the last one's, by its index there: the API's `items.<i>` counts only the lines kept), or
     * null for the form as a whole.
     *
     * @param string $key The API's field, such as `items.0.quantity`.
     * @param array<string, mixed>|null $plan The plan sent, which tells the lines kept.
     *
     * @return string|null
     */
    public static function fieldOf(string $key, ?array $plan = null): ?string
    {
        $item = preg_match('/^items\.(\d+)\.(\w+)$/', $key, $match) ? [(int) $match[1], $match[2]] : null;

        if ($item !== null && ($plan['way'] ?? self::ONE_LINE) === self::AS_LAST) {
            return isset($plan['kept'][$item[0]]) ? 'line.' . $plan['kept'][$item[0]] : null;
        }

        return match (true) {
            $key === 'client_id' => 'client',
            $key === 'contract_id' => 'contract',
            in_array($key, ['period_start', 'period_end', 'issued_at'], true) => 'month',
            in_array($key, ['items.0.quantity', 'items.0.unit_price'], true) => 'quantity',
            default => null,
        };
    }

    /**
     * Get a value typed for a line of the last one (its hours or amount) as the API takes it, null when it leaves the
     * line out (empty or zero), or false when it is neither.
     *
     * @param string $typed
     *
     * @return string|false|null
     */
    public static function lineValueOf(string $typed): string|false|null
    {
        $plain = str_replace([',', ' ', "\u{202F}", "\u{00A0}"], ['.', '', '', ''], trim($typed));

        if ($plain === '' || preg_match('/^0{1,8}(\.0{0,2})?$/', $plain)) {
            return null;
        }

        return self::quantityOf($typed) ?? false;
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
     * @param string $reason A key of `terminal.new_invoice.reasons`, such as `no_contract` or `no_rate`.
     * @param array<string, string|int> $replace What the reason names.
     *
     * @return TerminalException
     */
    protected function webOnly(string $reason, array $replace = []): TerminalException
    {
        return new TerminalException(trans('terminal.new_invoice.web_only', ['reason' => trans("terminal.new_invoice.reasons.$reason", $replace)]));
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
