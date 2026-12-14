<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use PryTax\Enums\AccountKind;
use PryTax\Helpers\Decimal;
use PryTax\Models\Account;
use PryTax\Models\Contract;
use PryTax\Models\Profile;

/**
 * Class NewReceipt.
 *
 * The terminal's receipt of a ФОП (design §4 "A receipt"): of an invoice (one frozen, with something left to pay), or,
 * without an invoice, of a client's contract for a month (the API's virtual invoice); on a date (today by default), of
 * an amount (what is left of the invoice by default), landing on an account (the invoice's receiving account by
 * default; without an invoice the first one of the contract's currency, as the web app's form takes it). Only the
 * ФОП's active business accounts of the receipt's currency are offered: one of another currency needs the amount that
 * arrived, which the web app asks for. The body is the one the web app's «Нове надходження» sends (`POST payments`,
 * with an `Idempotency-Key`); its preview (`POST payments/preview`, in a rolled-back read) gives the summary: the NBU
 * rate and its date, the UAH amount, ЄП and ВЗ, how it covers the invoice. A preview, which the API refuses, or whose
 * quarter is declared (a correction, which needs a note the web app asks for), is refused here too. A receipt, which
 * covers its invoice, then marks it paid on its date (`POST invoices/{id}/pay`), as the web app's form does by default.
 * The clients, contracts and accounts are read as the user sees them, in a rolled-back read, and named by id or part
 * of a name.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class NewReceipt
{
    /**
     * The clients and contracts, as a new invoice reads and names them.
     *
     * @var NewInvoice
     */
    public readonly NewInvoice $invoices;

    /**
     * NewReceipt constructor.
     *
     * @param TerminalSession $session
     * @param Profile $profile
     */
    public function __construct(protected TerminalSession $session, public readonly Profile $profile)
    {
        $this->invoices = new NewInvoice($session, $profile);
    }

    /**
     * Get how the ФОП's screens write the receipt's figures.
     *
     * @return InvoiceText
     */
    public function text(): InvoiceText
    {
        return InvoiceText::of(OverviewData::profileOf($this->profile));
    }

    /**
     * Get the invoice a receipt is recorded against, named by its number (any case) or id, as its screen shows it: its
     * currency, what is left, its receiving account. One, which takes no receipt (a draft, paid, cancelled, nothing
     * left), or which the user may not record a receipt of, is refused.
     *
     * @param string $named
     *
     * @return array<string, mixed> As `InvoiceData::make()` gives it.
     * @throws TerminalException
     */
    public function invoice(string $named): array
    {
        $found = $this->session->read($this->profile, fn (Profile $model) => InvoicesData::find(app(InvoicesData::class)->make($model), $named))
            ?? throw new TerminalException(trans('terminal.errors.no_invoice', ['invoice' => trim($named)]));
        $invoice = $this->session->read($this->profile, fn (Profile $model) => app(InvoiceData::class)->make($model, (int) $found['id']));

        if (!in_array('receipt', $invoice['actions'], true)) {
            throw new TerminalException(trans('terminal.receipt.no_receipt', ['number' => $this->text()->fullNumber($invoice)]));
        }

        return $invoice;
    }

    /**
     * Get the contract's currency, the currency of a receipt without an invoice.
     *
     * @param int $contract
     *
     * @return string
     */
    public function contractCurrency(int $contract): string
    {
        return (string) $this->session->read($this->profile, fn () => Contract::query()->index(Auth::user())->findOrFail($contract)->currency);
    }

    /**
     * Get the accounts a receipt in the currency may land on: the ФОП's active business accounts of the currency, in
     * the order the web app lists them.
     *
     * @param string $currency
     *
     * @return list<array{id: int, name: string, currency: string}>
     */
    public function accounts(string $currency): array
    {
        return $this->session->read($this->profile, fn () => Account::query()
            ->index(Auth::user())
            ->where('is_active', true)
            ->where('kind', '!=', AccountKind::Personal->value)
            ->where('currency', $currency)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Account $account) => ['id' => (int) $account->id, 'name' => (string) $account->name, 'currency' => (string) $account->currency])
            ->all());
    }

    /**
     * Get the account a receipt lands on: the one named (by id, or by its name or part of it), else the preferred one
     * where it fits (the invoice's receiving account), else the only one. None of the currency, or several and none
     * named, is refused.
     *
     * @param string $currency
     * @param string|null $name
     * @param int|null $preferred
     *
     * @return array{id: int, name: string, currency: string}
     * @throws TerminalException
     */
    public function account(string $currency, ?string $name, ?int $preferred = null): array
    {
        $accounts = $this->accounts($currency);
        $listed = fn (array $account) => "#{$account['id']} {$account['name']}";

        if ($accounts === []) {
            throw new TerminalException(trans('terminal.receipt.no_accounts', ['currency' => $currency]));
        }

        $name = trim((string) $name);

        if ($name === '') {
            return array_find($accounts, fn (array $account) => $account['id'] === $preferred)
                ?? (count($accounts) === 1 ? $accounts[0] : throw new TerminalException(trans('terminal.errors.name_account', ['accounts' => implode(', ', array_map($listed, $accounts))])));
        }

        if (ctype_digit($name)) {
            return array_find($accounts, fn (array $account) => $account['id'] === (int) $name)
                ?? throw new TerminalException(trans('terminal.errors.no_account_id', ['id' => $name, 'currency' => $currency, 'accounts' => implode(', ', array_map($listed, $accounts))]));
        }

        $needle = mb_strtolower($name);
        $exact = array_values(array_filter($accounts, fn (array $account) => mb_strtolower($account['name']) === $needle));
        $matches = $exact !== [] ? $exact : array_values(array_filter($accounts, fn (array $account) => str_contains(mb_strtolower($account['name']), $needle)));

        return match (count($matches)) {
            1 => $matches[0],
            0 => throw new TerminalException(trans('terminal.errors.no_account_name', ['name' => $name, 'currency' => $currency, 'accounts' => implode(', ', array_map($listed, $accounts))])),
            default => throw new TerminalException(trans('terminal.errors.several_accounts', ['name' => $name, 'accounts' => implode(', ', array_map($listed, $matches))])),
        };
    }

    /**
     * Get a date typed as the screens write it (`05.12.2026` in Ukrainian), or as `2026-12-05`, or null.
     *
     * @param string $typed
     *
     * @return string|null `Y-m-d`.
     */
    public static function dateOf(string $typed): ?string
    {
        $typed = trim($typed);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $typed) && checkdate((int) substr($typed, 5, 2), (int) substr($typed, 8, 2), (int) substr($typed, 0, 4))) {
            return (int) substr($typed, 0, 4) >= 2000 && (int) substr($typed, 0, 4) <= 2100 ? $typed : null;
        }

        return FooterQuestion::dateOf($typed);
    }

    /**
     * Get why a date can't be a receipt's, tax payment's or declaration's in the terminal, or null: after today (the
     * API takes a receipt a day ahead; the terminal doesn't).
     *
     * @param string $date `Y-m-d`.
     *
     * @return string|null
     */
    public static function futureError(string $date): ?string
    {
        $today = CarbonImmutable::today();

        return $date > $today->toDateString() ? trans('terminal.form.future', ['today' => $today->format(trans('terminal.date_format'))]) : null;
    }

    /**
     * Refuse a date given by an option (`--date`) after today.
     *
     * @param string $date `Y-m-d`.
     * @param string $typed As it was given.
     *
     * @return void
     * @throws TerminalException
     */
    public static function assertNotFuture(string $date, string $typed): void
    {
        $today = CarbonImmutable::today();

        if ($date > $today->toDateString()) {
            throw new TerminalException(trans('terminal.errors.future_date', ['date' => $typed, 'today' => $today->format(trans('terminal.date_format'))]));
        }
    }

    /**
     * Get the plan of a receipt: what it is of, its date, amount and account, and the body the API is sent, as the web
     * app's form sends a receipt of one invoice, or of a contract's month without an invoice (its notes left empty).
     *
     * @param array{invoice?: array<string, mixed>, client?: array{id: int, name: string}, contract?: array{id: int, name: string}, month?: CarbonImmutable} $of
     *                                                                                                                                                           The invoice (as `invoice()` gives it), or the client, contract and month.
     * @param string $currency
     * @param string $date `Y-m-d`.
     * @param string $amount As `NewInvoice::quantityOf()` gives it.
     * @param array{id: int, name: string, currency: string} $account
     *
     * @return array{
     *     invoice: array<string, mixed>|null,
     *     client: array{id: int, name: string},
     *     contract: array{id: int, name: string}|null,
     *     month: string|null,
     *     currency: string,
     *     date: string,
     *     amount: string,
     *     account: array{id: int, name: string, currency: string},
     *     body: array<string, mixed>,
     * }
     */
    public function plan(array $of, string $currency, string $date, string $amount, array $account): array
    {
        $invoice = $of['invoice'] ?? null;
        $month = $of['month'] ?? null;
        $owner = $invoice !== null
            ? ['invoice_id' => (int) $invoice['id']]
            : ['virtual_invoice' => [
                'client_id' => $of['client']['id'],
                'contract_id' => $of['contract']['id'],
                'period_start' => $month->startOfMonth()->toDateString(),
                'period_end' => $month->endOfMonth()->toDateString(),
                'notes' => null,
            ]];

        return [
            'invoice' => $invoice,
            'client' => $invoice !== null ? $invoice['client'] : $of['client'],
            'contract' => $invoice !== null ? $invoice['contract'] : $of['contract'],
            'month' => $month?->format('Y-m'),
            'currency' => $currency,
            'date' => $date,
            'amount' => $amount,
            'account' => $account,
            'body' => [
                ...$owner,
                'amount' => $amount,
                'client_fee_amount' => null,
                'received_to_account_id' => $account['id'],
                // The account is in the receipt's currency, so what arrived is the amount, as the form fills it
                'received_amount' => $amount,
                'received_at' => $date,
                'nbu_rate' => null,
            ],
        ];
    }

    /**
     * Get what the API would save the plan's receipt with (`POST payments/preview`, in a rolled-back read): its
     * amount, date, NBU rate and its date, UAH amount, ЄП and ВЗ, how it covers its invoice, the declared quarter it
     * would correct.
     *
     * @param array<string, mixed> $plan
     *
     * @return ApiAnswer
     * @throws TerminalException When the integration doesn't allow the ФОП.
     */
    public function preview(array $plan): ApiAnswer
    {
        return $this->session->apiRead("profiles/{$this->profile->id}/payments/preview", [], 'POST', [...$plan['body'], 'payment_id' => null]);
    }

    /**
     * Get why the receipt can't be recorded as previewed, or null: a declared quarter, which it would correct (the web
     * app asks for the correction's note).
     *
     * @param array<string, mixed> $preview The preview's data.
     *
     * @return string|null
     */
    public function lockedBy(array $preview): ?string
    {
        $locked = $preview['locked_quarter'] ?? null;

        if (!is_array($locked)) {
            return null;
        }

        return trans('terminal.receipt.locked', ['quarter' => $this->text()->text->quarter((int) $locked['quarter'], (int) $locked['year'])]);
    }

    /**
     * Get the summary of the receipt, as the preview answers it, a line each: what it is of, the date, the amount, the
     * account, the NBU rate and its date, the UAH amount, ЄП and ВЗ, and what it leaves of the invoice (or that it
     * pays it, so it will be marked paid, and by how much it is more than was left, which the API allows).
     *
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $preview The preview's data.
     *
     * @return list<array{0: string, 1: string}> Each label and value.
     */
    public function summary(array $plan, array $preview): array
    {
        $text = $this->text();
        $label = fn (string $field) => trans("terminal.receipt.summary.$field");
        $currency = (string) ($preview['currency'] ?? $plan['currency']);
        $invoice = $plan['invoice'];
        $of = $invoice !== null
            ? $text->fullNumber($invoice) . " · {$plan['client']['name']}"
            : "{$plan['client']['name']} · {$plan['contract']['name']} · " . $text->period(['period_start' => $plan['month'] . '-01', 'period_end' => CarbonImmutable::parse($plan['month'] . '-01')->endOfMonth()->toDateString()]);
        $coverage = $preview['invoice'] ?? null;
        $rows = [
            [$label($invoice !== null ? 'invoice' : 'without'), $of],
            [$label('date'), $text->text->date((string) $preview['received_at'])],
            [$label('amount'), $text->money((string) $preview['amount'], $currency)],
            [$label('account'), $plan['account']['name']],
            [$label('rate'), trans('terminal.receipt.rate', ['rate' => $preview['nbu_rate'], 'date' => $text->text->date((string) $preview['nbu_rate_date'])])],
            [$label('uah'), $text->money((string) $preview['uah_amount'], 'UAH')],
            [$label('single_tax'), $text->money((string) $preview['single_tax_uah'], 'UAH')],
            [$label('military_levy'), $text->money((string) $preview['military_levy_uah'], 'UAH')],
        ];

        if (is_array($coverage)) {
            // More than was left is recorded as the API allows, and said: by how much
            $excess = ($coverage['overpaid'] ?? false) ? $text->money(Decimal::money(Decimal::of((string) $coverage['paid_amount'])->minus(Decimal::of((string) $coverage['total']))), $currency) : null;
            $date = $text->text->date((string) $preview['received_at']);
            $isPaid = ($coverage['status'] ?? null) === 'paid';
            $rows[] = [$label('left'), match (true) {
                $excess !== null => trans($isPaid ? 'terminal.receipt.paid_over' : 'terminal.receipt.pays_over', ['excess' => $excess, 'date' => $date]),
                (bool) $coverage['covers_total'] && !$isPaid => trans('terminal.receipt.pays', ['date' => $date]),
                (bool) $coverage['covers_total'] => trans('terminal.receipt.paid'),
                default => $text->money((string) $coverage['remaining'], $currency),
            }];
        }

        return $rows;
    }

    /**
     * Record the plan's receipt through the API (`POST payments`, as the web app's form saves it, with an
     * `Idempotency-Key`); get the answer (a refusal too), its data the receipt, its `meta.invoice` how it covers its
     * invoice.
     *
     * @param array<string, mixed> $plan
     *
     * @return ApiAnswer
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function record(array $plan): ApiAnswer
    {
        return $this->session->apiWrite('POST', "profiles/{$this->profile->id}/payments", [...$plan['body'], 'correction_note' => null], [], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    /**
     * Mark the invoice, which the recorded receipt pays in full, paid on the receipt's date, as the web app's form does
     * by default; get the answer, or null when there is nothing to mark (it was paid already, or isn't covered).
     *
     * @param ApiAnswer $recorded The answer of `record()`.
     *
     * @return ApiAnswer|null
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function markPaid(ApiAnswer $recorded): ?ApiAnswer
    {
        $coverage = $recorded->body['meta']['invoice'] ?? null;

        if (!is_array($coverage) || !($coverage['covers_total'] ?? false) || ($coverage['status'] ?? null) === 'paid') {
            return null;
        }

        return $this->session->apiWrite('POST', "profiles/{$this->profile->id}/invoices/{$coverage['id']}/pay", ['paid_at' => $recorded->data()['received_at'] ?? null]);
    }

    /**
     * Get the field of the form a 422's message belongs under: `client`, `contract`, `month`, `date`, `amount`,
     * `account`, or null for the form as a whole.
     *
     * @param string $key The API's field, such as `received_at`.
     *
     * @return string|null
     */
    public static function fieldOf(string $key): ?string
    {
        return match (true) {
            $key === 'virtual_invoice.client_id' => 'client',
            $key === 'virtual_invoice.contract_id' => 'contract',
            in_array($key, ['virtual_invoice.period_start', 'virtual_invoice.period_end'], true) => 'month',
            in_array($key, ['received_at', 'nbu_rate'], true) => 'date',
            in_array($key, ['amount', 'received_amount', 'client_fee_amount'], true) => 'amount',
            $key === 'received_to_account_id' => 'account',
            default => null,
        };
    }

    /**
     * Say what was recorded, for a footer or a command's line: the amount, the date, and the invoice paid.
     *
     * @param array<string, mixed> $receipt The recorded receipt's data.
     * @param string|null $paid The number of the invoice marked paid, or null.
     *
     * @return string
     */
    public function recorded(array $receipt, ?string $paid): string
    {
        $text = $this->text();
        $said = trans('terminal.receipt.recorded', [
            'amount' => $text->money((string) $receipt['amount'], (string) $receipt['currency']),
            'date' => $text->text->date((string) $receipt['received_at']),
            'uah' => $text->money((string) $receipt['uah_amount'], 'UAH'),
        ]);

        return $paid === null ? $said : $said . ' ' . trans('terminal.receipt.marked_paid', ['number' => $paid]);
    }
}
