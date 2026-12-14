<?php

namespace PryTax\Console\Terminal;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use PryTax\Helpers\Decimal;
use PryTax\Models\Account;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;
use PryTax\Models\TaxPeriod;

/**
 * Class QuarterTaxes.
 *
 * The terminal's writes of a ФОП's quarter (design §4 "Taxes on the quarter screen"): a tax line paid, every unpaid
 * line of the quarter paid, a line's payment undone, the declaration marked submitted. The lines are `QuarterData`'s,
 * the tax ledger's own items. Each write is the request the web app sends, through the app's own API, in-process:
 *
 * - an unpaid line (an obligation) paid is the web app's new payment (`POST tax-payments`, with an `Idempotency-Key`):
 *   a receipt's ЄП or ВЗ names the receipt (`payment_id`; the API takes the amount from it), ЄСВ names its year and
 *   month and the amount the line still owes (what the web form fills in: the month's minimum less its payments, which
 *   didn't fail); status `paid`, the date (today by default), the account; a sent payment paid is its edit
 *   (`PATCH tax-payments/{id}`) to `paid` on the date, keeping its account and amount;
 * - a payment undone is its deletion (`DELETE tax-payments/{id}`), as the web form's «Видалити платіж»; only of a
 *   payment the web app opens (a receipt's ЄП or ВЗ, a month's ЄСВ), not one allocated to a whole quarter;
 * - the declaration submitted is the tax period's edit (`PATCH tax-periods/{id}`: `declaration_status` `submitted`,
 *   `declaration_submitted_at`), which locks the quarter (the API's `TaxPeriodRepository`), so a receipt in it or in an
 *   earlier quarter of its year then needs a correction note; a «filled in» mark is cleared to none, while a submitted
 *   (or accepted) declaration can't be taken back: the API changes it only to accepted or rejected.
 *
 * The account is one taxes are paid from (Налаштування → Податки й сповіщення → Сплата податків): the one named, else
 * the primary one (which the web form starts with), else the only one listed, else none; with several and no primary
 * one, the person chooses. One in a foreign currency needs the amount, which left it, so the terminal leaves that
 * payment to the web app; it never guesses an amount. The texts the screens and commands say of them are here too.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class QuarterTaxes
{
    /**
     * The taxes, in their order.
     *
     * @var list<string>
     */
    public const array TAXES = ['single_tax', 'military_levy', 'social_contribution'];

    /**
     * The declaration's statuses, from which it may be marked submitted (the API's transitions).
     *
     * @var list<string>
     */
    public const array FILEABLE = ['none', 'filled', 'rejected', 'corrected'];

    /**
     * QuarterTaxes constructor.
     *
     * @param TerminalSession $session
     * @param Profile $profile
     */
    public function __construct(protected TerminalSession $session, public readonly Profile $profile) {}

    /**
     * Get how the ФОП's screens write figures.
     *
     * @return TerminalText
     */
    public function text(): TerminalText
    {
        return TerminalText::of(OverviewData::profileOf($this->profile));
    }

    /**
     * Get the ФОП's quarter (`QuarterData`), with what the user's role may write of it (`can`).
     *
     * @param int $year
     * @param int $quarter
     *
     * @return array<string, mixed>
     * @throws TerminalException
     */
    public function quarter(int $year, int $quarter): array
    {
        return $this->session->read($this->profile, fn (Profile $model) => [...app(QuarterData::class)->make($model, $year, $quarter), 'can' => self::abilities()]);
    }

    /**
     * Get what the signed-in user's role may write of a quarter's taxes, as the API's policies decide: record a tax
     * payment (`pay`), change one (`confirm`, a sent one paid), delete one (`undo`), change the declaration (`file`).
     * Ask it inside a read.
     *
     * @return array{pay: bool, confirm: bool, undo: bool, file: bool}
     */
    public static function abilities(): array
    {
        $user = Auth::user();

        return [
            'pay' => (bool) $user?->can('create', TaxPayment::class),
            'confirm' => (bool) $user?->can('update', new TaxPayment),
            'undo' => (bool) $user?->can('delete', new TaxPayment),
            'file' => (bool) $user?->can('update', new TaxPeriod),
        ];
    }

    /**
     * Get the accounts taxes are paid from, the primary one first: those of «Сплата податків» (else every active UAH
     * account and foreign-currency ФОП account, as the web form lists them), which the API accepts.
     *
     * @return list<array{id: int, name: string, currency: string, primary: bool}>
     */
    public function accounts(): array
    {
        return $this->session->read($this->profile, function (Profile $model) {
            $ids = array_map('intval', (array) ($model->setting('taxes.payment_account_ids') ?? []));
            $primary = $model->setting('taxes.default_account_id');
            $accounts = Account::query()
                ->index(Auth::user())
                ->where(fn ($query) => Account::wherePaysTaxes($query))
                ->when($ids !== [], fn ($query) => $query->whereIn('id', $ids))
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (Account $account) => [
                    'id' => (int) $account->id,
                    'name' => (string) $account->name,
                    'currency' => (string) $account->currency,
                    'primary' => $primary !== null && (int) $primary === (int) $account->id,
                ]);

            return $accounts->sortByDesc('primary')->values()->all();
        });
    }

    /**
     * Determine whether the person chooses the account: several are listed, none of them primary.
     *
     * @param list<array{id: int, name: string, currency: string, primary: bool}> $accounts
     *
     * @return bool
     */
    public static function choosesAccount(array $accounts): bool
    {
        return count($accounts) > 1 && array_find($accounts, fn (array $account) => $account['primary']) === null;
    }

    /**
     * Get the account the taxes are paid from: the one named (by id, or by its name or part of it), else the primary
     * one, else the only one, else none (none listed). Several and none named, nor primary, is refused; so is one in a
     * foreign currency (the web app asks for the amount, which left it).
     *
     * @param string|null $named
     * @param list<array{id: int, name: string, currency: string, primary: bool}>|null $accounts As `accounts()` gives them.
     *
     * @return array{id: int, name: string, currency: string, primary: bool}|null
     * @throws TerminalException
     */
    public function account(?string $named, ?array $accounts = null): ?array
    {
        $accounts ??= $this->accounts();
        $listed = implode(', ', array_map(fn (array $account) => "#{$account['id']} {$account['name']}", $accounts));
        $named = trim((string) $named);

        if ($named === '') {
            $account = array_find($accounts, fn (array $account) => $account['primary'])
                ?? match (count($accounts)) {
                    0 => null,
                    1 => $accounts[0],
                    default => throw new TerminalException(trans('terminal.errors.name_tax_account', ['accounts' => $listed])),
                };

            return self::payableFrom($account);
        }

        if ($accounts === []) {
            throw new TerminalException(trans('terminal.errors.no_tax_accounts'));
        }

        if (ctype_digit($named)) {
            return self::payableFrom(array_find($accounts, fn (array $account) => $account['id'] === (int) $named)
                ?? throw new TerminalException(trans('terminal.errors.no_tax_account_id', ['id' => $named, 'accounts' => $listed])));
        }

        $needle = mb_strtolower($named);
        $exact = array_values(array_filter($accounts, fn (array $account) => mb_strtolower($account['name']) === $needle));
        $matches = $exact !== [] ? $exact : array_values(array_filter($accounts, fn (array $account) => str_contains(mb_strtolower($account['name']), $needle)));

        return self::payableFrom(match (count($matches)) {
            1 => $matches[0],
            0 => throw new TerminalException(trans('terminal.errors.no_tax_account_name', ['name' => $named, 'accounts' => $listed])),
            default => throw new TerminalException(trans('terminal.errors.several_accounts', ['name' => $named, 'accounts' => implode(', ', array_map(fn (array $account) => "#{$account['id']} {$account['name']}", $matches))])),
        });
    }

    /**
     * Get the account, refusing one in a foreign currency: the amount, which left it, is the web app's to ask.
     *
     * @param array{id: int, name: string, currency: string, primary: bool}|null $account
     *
     * @return array{id: int, name: string, currency: string, primary: bool}|null
     * @throws TerminalException
     */
    public static function payableFrom(?array $account): ?array
    {
        if ($account !== null && $account['currency'] !== 'UAH') {
            throw new TerminalException(trans('terminal.taxes.foreign_account', ['account' => $account['name'], 'currency' => $account['currency']]));
        }

        return $account;
    }

    /**
     * Get the quarter's unpaid lines, of the taxes given (all by default).
     *
     * @param array<string, mixed> $quarter As `QuarterData` gives it.
     * @param list<string> $taxes
     *
     * @return list<array<string, mixed>>
     */
    public static function unpaid(array $quarter, array $taxes = []): array
    {
        return array_values(array_filter($quarter['taxes'] ?? [], fn (array $line) => $line['status'] === 'unpaid' && ($taxes === [] || in_array($line['tax_type'], $taxes, true))));
    }

    /**
     * Get the quarter's lines `P` leaves out (of the taxes given, all by default): its sent payments, which aren't
     * confirmed yet (each is confirmed with `p` on its line). A failed payment isn't left out: its obligation is an
     * unpaid line again, which `P` pays.
     *
     * @param array<string, mixed> $quarter As `QuarterData` gives it.
     * @param list<string> $taxes
     *
     * @return list<array<string, mixed>>
     */
    public static function leftOut(array $quarter, array $taxes = []): array
    {
        return array_values(array_filter($quarter['taxes'] ?? [], fn (array $line) => $line['status'] === 'sent' && ($taxes === [] || in_array($line['tax_type'], $taxes, true))));
    }

    /**
     * Say what `P` leaves out, or null when nothing: how many sent payments, their sums per tax, and that each is
     * confirmed with `p` on its line (in the full-screen app, `$plain` for a command's output).
     *
     * @param list<array<string, mixed>> $lines As `leftOut()` gives them.
     * @param TerminalText $text
     * @param bool $plain
     *
     * @return string|null
     */
    public static function leftOutText(array $lines, TerminalText $text, bool $plain = false): ?string
    {
        return $lines === [] ? null : trans($plain ? 'terminal.taxes.left_out_plain' : 'terminal.taxes.left_out', ['count' => count($lines), 'totals' => self::totals($lines, $text)]);
    }

    /**
     * Get what `P` leaves out, as data: how many sent payments, and their sums per tax.
     *
     * @param list<array<string, mixed>> $lines As `leftOut()` gives them.
     *
     * @return array{sent: array{count: int, totals: array<string, string>}}
     */
    public static function leftOutData(array $lines): array
    {
        $totals = [];

        foreach (self::TAXES as $tax) {
            $amounts = array_column(array_filter($lines, fn (array $line) => $line['tax_type'] === $tax), 'amount');

            if ($amounts !== []) {
                $totals[$tax] = Decimal::money(Decimal::sum($amounts));
            }
        }

        return ['sent' => ['count' => count($lines), 'totals' => $totals]];
    }

    /**
     * Get what is still to pay for the quarter, as its declaration says (net of payments and opening balances): the
     * total and each tax's.
     *
     * @param array<string, mixed> $quarter As `QuarterData` gives it.
     *
     * @return array{total: string, taxes: array<string, string>}
     */
    public static function toPay(array $quarter): array
    {
        return [
            'total' => (string) $quarter['to_pay'],
            'taxes' => array_map(fn (array $tax) => (string) $tax['to_pay'], $quarter['remaining'] ?? []),
        ];
    }

    /**
     * Say what is still to pay for the quarter, as its declaration says: the total and the taxes that still owe, or
     * that nothing is left.
     *
     * @param array<string, mixed> $quarter As `QuarterData` gives it.
     * @param TerminalText $text
     *
     * @return string
     */
    public static function stillToPay(array $quarter, TerminalText $text): string
    {
        $name = $text->quarter((int) $quarter['quarter'], (int) $quarter['year']);
        $toPay = self::toPay($quarter);

        if (!Decimal::of($toPay['total'])->isPositive()) {
            return trans('terminal.taxes.nothing_to_pay', ['quarter' => $name]);
        }

        $taxes = [];

        foreach (self::TAXES as $tax) {
            if (isset($toPay['taxes'][$tax]) && Decimal::of($toPay['taxes'][$tax])->isPositive()) {
                $taxes[] = trans('terminal.taxes.total', ['tax' => self::taxName($tax), 'amount' => $text->money($toPay['taxes'][$tax])]);
            }
        }

        return trans('terminal.taxes.still_to_pay', ['quarter' => $name, 'total' => $text->money($toPay['total']), 'taxes' => implode(', ', $taxes)]);
    }

    /**
     * Determine whether the web app opens the line's payment, so that it may be changed: a receipt's ЄП or ВЗ, a
     * month's ЄСВ (not one allocated to a whole quarter).
     *
     * @param array<string, mixed> $line
     *
     * @return bool
     */
    public static function opens(array $line): bool
    {
        return $line['tax_payment_id'] !== null && ($line['tax_type'] === 'social_contribution' ? $line['period_month'] !== null : $line['receipt'] !== null);
    }

    /**
     * Determine whether the line can be marked paid: an unpaid one, or a sent payment the web app opens.
     *
     * @param array<string, mixed> $line
     *
     * @return bool
     */
    public static function payable(array $line): bool
    {
        return $line['status'] === 'unpaid' || ($line['status'] === 'sent' && self::opens($line));
    }

    /**
     * Determine whether the line's payment can be undone: a payment the web app opens.
     *
     * @param array<string, mixed> $line
     *
     * @return bool
     */
    public static function undoable(array $line): bool
    {
        return $line['kind'] === 'payment' && self::opens($line);
    }

    /**
     * Determine whether the quarter's declaration can be marked submitted: its quarter has ended, and its status allows
     * it (not submitted or accepted already).
     *
     * @param array<string, mixed> $quarter
     *
     * @return bool
     */
    public static function fileable(array $quarter): bool
    {
        return ($quarter['is_ended'] ?? false) && in_array($quarter['declaration']['status'], self::FILEABLE, true);
    }

    /**
     * Get the body of the line paid on the date from the account, as the web app's form sends it: a new payment of an
     * unpaid line, or a sent payment's edit to paid (its account and amount kept).
     *
     * @param array<string, mixed> $line
     * @param string $date `Y-m-d`.
     * @param array{id: int}|null $account
     *
     * @return array<string, mixed>
     */
    public static function bodyOf(array $line, string $date, ?array $account): array
    {
        $isEsv = $line['tax_type'] === 'social_contribution';
        $owner = $isEsv
            ? ['tax_type' => $line['tax_type'], 'period_year' => (int) $line['quarter']['year'], 'period_month' => (int) $line['period_month'], 'amount' => (string) $line['amount']]
            : ['tax_type' => $line['tax_type'], 'payment_id' => (int) $line['receipt']['id']];

        if ($line['status'] === 'sent') {
            return [...$owner, 'status' => 'paid', 'paid_at' => $date];
        }

        return [
            ...$owner,
            'status' => 'paid',
            'paid_at' => $date,
            'paid_from_account_id' => $account['id'] ?? null,
            'original_amount' => null,
            'reference' => null,
        ];
    }

    /**
     * Mark the line paid on the date through the API: a new payment (`POST tax-payments`, with an `Idempotency-Key`)
     * of an unpaid line, a sent payment's edit (`PATCH tax-payments/{id}`); get the answer (a refusal too).
     *
     * @param array<string, mixed> $line
     * @param string $date
     * @param array{id: int}|null $account
     *
     * @return ApiAnswer
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function pay(array $line, string $date, ?array $account): ApiAnswer
    {
        $path = "profiles/{$this->profile->id}/tax-payments";

        return $line['status'] === 'sent'
            ? $this->session->apiWrite('PATCH', "$path/{$line['tax_payment_id']}", self::bodyOf($line, $date, $account))
            : $this->session->apiWrite('POST', $path, self::bodyOf($line, $date, $account), [], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    /**
     * Mark each line paid on the date, in order, stopping at the first refusal; get the payments recorded (each the
     * API's data) and the refusal, if any: its line and message.
     *
     * @param list<array<string, mixed>> $lines
     * @param string $date
     * @param array{id: int}|null $account
     *
     * @return array{recorded: list<array<string, mixed>>, refused: array{line: array<string, mixed>, message: string}|null}
     * @throws SessionEnded
     */
    public function payAll(array $lines, string $date, ?array $account): array
    {
        $recorded = [];

        foreach ($lines as $line) {
            try {
                $answer = $this->pay($line, $date, $account);
            } catch (SessionEnded $ended) {
                throw $ended;
            } catch (TerminalException $exception) {
                return ['recorded' => $recorded, 'refused' => ['line' => $line, 'message' => $exception->getMessage()]];
            }

            if (!$answer->ok()) {
                return ['recorded' => $recorded, 'refused' => ['line' => $line, 'message' => NewInvoice::refusalOf($answer)]];
            }

            $recorded[] = (array) $answer->data();
        }

        return ['recorded' => $recorded, 'refused' => null];
    }

    /**
     * Undo the line's payment through the API (`DELETE tax-payments/{id}`); get the answer (a refusal too).
     *
     * @param array<string, mixed> $line
     *
     * @return ApiAnswer
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function undo(array $line): ApiAnswer
    {
        return $this->session->apiWrite('DELETE', "profiles/{$this->profile->id}/tax-payments/{$line['tax_payment_id']}");
    }

    /**
     * Mark the quarter's declaration submitted on the date (`PATCH tax-periods/{id}`), which locks the quarter; get the
     * answer (a refusal too).
     *
     * @param array<string, mixed> $quarter
     * @param string $date
     *
     * @return ApiAnswer
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function file(array $quarter, string $date): ApiAnswer
    {
        return $this->session->apiWrite('PATCH', "profiles/{$this->profile->id}/tax-periods/{$quarter['declaration']['period_id']}", [
            'declaration_status' => 'submitted',
            'declaration_submitted_at' => $date,
        ]);
    }

    /**
     * Clear the quarter's «filled in» mark (`PATCH tax-periods/{id}`, back to none); get the answer (a refusal too).
     *
     * @param array<string, mixed> $quarter
     *
     * @return ApiAnswer
     * @throws TerminalException When changes aren't allowed.
     * @throws SessionEnded
     */
    public function clear(array $quarter): ApiAnswer
    {
        return $this->session->apiWrite('PATCH', "profiles/{$this->profile->id}/tax-periods/{$quarter['declaration']['period_id']}", ['declaration_status' => 'none']);
    }

    /**
     * Get the short name of a tax (ЄП, ВЗ, ЄСВ).
     *
     * @param string $tax
     *
     * @return string
     */
    public static function taxName(string $tax): string
    {
        return trans("terminal.columns.$tax");
    }

    /**
     * Get what a line is for: the receipt's date and its client (or description), or ЄСВ's month (or the quarter, for
     * a payment allocated to a whole quarter).
     *
     * @param array<string, mixed> $line
     * @param TerminalText $text
     *
     * @return array{0: string, 1: string|null} The date (or the month's or quarter's words), and the name, if any.
     */
    public static function forOf(array $line, TerminalText $text): array
    {
        if ($line['tax_type'] !== 'social_contribution' && $line['receipt'] !== null) {
            $name = $line['receipt']['client_name'] ?? $line['receipt']['description'] ?? $line['receipt']['invoice_number'] ?? null;

            return [$text->date((string) $line['receipt']['received_at']), $name === null || trim((string) $name) === '' ? null : (string) $name];
        }

        return [$line['period_month'] !== null
            ? trans('terminal.taxes.for_month', ['month' => trans('terminal.months.' . (int) $line['period_month'])])
            : trans('terminal.taxes.for_quarter', ['quarter' => $text->quarter((int) $line['quarter']['quarter'], (int) $line['quarter']['year'])]), null];
    }

    /**
     * Get a line's status in words, with its date where it has one: не сплачено, надіслано 12.10.2026, сплачено
     * 12.10.2026, не пройшов.
     *
     * @param array<string, mixed> $line
     * @param TerminalText $text
     *
     * @return string
     */
    public static function statusOf(array $line, TerminalText $text): string
    {
        return $line['status'] === 'unpaid' || $line['paid_at'] === null
            ? trans("terminal.taxes.status_bare.{$line['status']}")
            : trans("terminal.taxes.status.{$line['status']}", ['date' => $text->date((string) $line['paid_at'])]);
    }

    /**
     * Describe a line in running text, for a question or what a write did: its tax, amount, and what it is for (a
     * client's name shortened to the width given, the only thing ever cut, and joined by no-break spaces).
     *
     * @param array<string, mixed> $line
     * @param TerminalText $text
     * @param Style|null $style The glyphs of the name's ellipsis; Unicode's by default.
     * @param int $nameWidth
     *
     * @return string
     */
    public static function describe(array $line, TerminalText $text, ?Style $style = null, int $nameWidth = 32): string
    {
        [$for, $name] = self::forOf($line, $text);
        $replace = ['tax' => self::taxName($line['tax_type']), 'amount' => $text->money((string) $line['amount'])];

        if ($line['tax_type'] === 'social_contribution' || $line['receipt'] === null) {
            return trans('terminal.taxes.line_for', [...$replace, 'for' => $for]);
        }

        return $name === null
            ? trans('terminal.taxes.line_receipt_bare', [...$replace, 'date' => $for])
            // The name is never wrapped inside, so a wrapped question cuts none of it but its end
            : trans('terminal.taxes.line_receipt', [...$replace, 'date' => $for, 'client' => str_replace(' ', "\u{00A0}", ($style ?? Style::plain())->truncate($name, $nameWidth))]);
    }

    /**
     * Get the lines' sums per tax, in the taxes' order, such as `ЄП 50 000.00, ВЗ 10 000.00, ЄСВ 5 707.02`.
     *
     * @param list<array<string, mixed>> $lines
     * @param TerminalText $text
     *
     * @return string
     */
    public static function totals(array $lines, TerminalText $text): string
    {
        $totals = [];

        foreach (self::TAXES as $tax) {
            $amounts = array_column(array_filter($lines, fn (array $line) => $line['tax_type'] === $tax), 'amount');

            if ($amounts !== []) {
                $totals[] = trans('terminal.taxes.total', ['tax' => self::taxName($tax), 'amount' => $text->money(Decimal::money(Decimal::sum($amounts)))]);
            }
        }

        return implode(', ', $totals);
    }

    /**
     * Get the words of the account the taxes are paid from, after a summary: `, з рахунку …`, or nothing for none.
     *
     * @param array{name: string}|null $account
     *
     * @return string
     */
    public static function fromAccount(?array $account): string
    {
        return $account === null ? '' : trans('terminal.taxes.account', ['account' => $account['name']]);
    }

    /**
     * Get the question of a line paid: of an unpaid one (with its account), or of a sent payment.
     *
     * @param array<string, mixed> $line
     * @param array{name: string}|null $account
     * @param TerminalText $text
     * @param Style|null $style
     *
     * @return string
     */
    public static function payQuestion(array $line, ?array $account, TerminalText $text, ?Style $style = null): string
    {
        return $line['status'] === 'sent'
            ? trans('terminal.taxes.ask_confirm', ['line' => self::describe($line, $text, $style)])
            : trans('terminal.taxes.ask_pay', ['line' => self::describe($line, $text, $style), 'account' => self::fromAccount($account)]);
    }

    /**
     * Get the question of a line's payment undone.
     *
     * @param array<string, mixed> $line
     * @param TerminalText $text
     * @param Style|null $style
     *
     * @return string
     */
    public static function undoQuestion(array $line, TerminalText $text, ?Style $style = null): string
    {
        return trans('terminal.taxes.ask_undo', ['line' => self::describe($line, $text, $style), 'status' => self::statusOf($line, $text)]);
    }

    /**
     * Get the question of every unpaid line of the quarter paid: how many, the sums per tax, the account, and what it
     * leaves out (the sent payments, confirmed each with `p`).
     *
     * @param array<string, mixed> $quarter
     * @param list<array<string, mixed>> $lines
     * @param array{name: string}|null $account
     * @param TerminalText $text
     *
     * @return string
     */
    public static function payAllQuestion(array $quarter, array $lines, ?array $account, TerminalText $text): string
    {
        $leftOut = self::leftOutText(self::leftOut($quarter), $text);

        return trans('terminal.taxes.ask_pay_all', [
            'quarter' => $text->quarter((int) $quarter['quarter'], (int) $quarter['year']),
            'count' => count($lines),
            'totals' => self::totals($lines, $text),
            'account' => self::fromAccount($account),
            'left_out' => $leftOut === null ? '' : " $leftOut",
        ]);
    }

    /**
     * Get the question of the declaration marked submitted, which says that the quarter locks.
     *
     * @param array<string, mixed> $quarter
     * @param TerminalText $text
     *
     * @return string
     */
    public static function fileQuestion(array $quarter, TerminalText $text): string
    {
        return trans('terminal.taxes.ask_file', ['quarter' => $text->quarter((int) $quarter['quarter'], (int) $quarter['year'])]);
    }

    /**
     * Get why the quarter's declaration can't be marked submitted, or null when it can: its quarter isn't over, or it
     * is submitted or accepted already (which can't be taken back).
     *
     * @param array<string, mixed> $quarter
     * @param TerminalText $text
     *
     * @return string|null
     */
    public static function whyNotFileable(array $quarter, TerminalText $text): ?string
    {
        $name = $text->quarter((int) $quarter['quarter'], (int) $quarter['year']);

        return match (true) {
            !in_array($quarter['declaration']['status'], self::FILEABLE, true) => trans('terminal.taxes.cant_clear', ['quarter' => $name, 'status' => trans("terminal.declaration.status.{$quarter['declaration']['status']}")]),
            !($quarter['is_ended'] ?? false) => trans('terminal.taxes.not_ended', ['quarter' => $name]),
            default => null,
        };
    }
}
