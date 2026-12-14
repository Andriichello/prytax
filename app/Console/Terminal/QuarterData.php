<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use PryTax\Helpers\Decimal;
use PryTax\Models\Profile;
use PryTax\Services\Reports\AccountingView;
use PryTax\Services\Reports\DeclarationFigures;
use PryTax\Services\Taxes\TaxLedger;
use PryTax\Services\Taxes\TaxLiabilityCalculator;
use PryTax\Services\Taxes\TaxReconciler;
use PryTax\Services\Taxes\TaxTracking;

/**
 * Class QuarterData.
 *
 * The terminal's quarter of a ФОП: its declaration as the form reads (income, ЄП and ВЗ since 1 January, previously
 * declared and this quarter), its ЄСВ, the income cap, what is left to pay of each tax, the deadlines, the status, and
 * the receipts (and refunds) behind it. Every figure is the services': `DeclarationFigures::forQuarter` (the API's
 * `declarations/{year}/{quarter}`), the income's three readings of `TaxLiabilityCalculator::forQuarter`, the states of
 * `TaxReconciler::forYear` for the status (`QuarterStatus`), the rows of Облік (`AccountingView::rows`), and the
 * amounts per currency of `ReceivedAmounts`. The total left to pay adds up the taxes'. Its tax lines are the tax
 * ledger's own items (`TaxLedger::items`, the API's `taxes/{year}/ledger`, the web app's Податки), those which belong to
 * the quarter (a receipt's ЄП and ВЗ to the receipt's quarter, ЄСВ's month to its quarter, a payment to the quarter of
 * its tax, wherever it was made): what is still owed (`unpaid`) and the payments (`sent`, `paid`, `failed`), with their
 * receipts or months, amounts, deadlines and dates; the unpaid ones first, then failed, sent and paid, each oldest
 * first. Run it inside `TerminalSession::read()`.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class QuarterData
{
    /**
     * QuarterData constructor.
     *
     * @param DeclarationFigures $declarations
     * @param TaxLiabilityCalculator $liabilities
     * @param TaxReconciler $reconciler
     * @param TaxTracking $tracking
     * @param AccountingView $accounting
     * @param ReceivedAmounts $received
     * @param TaxLedger $ledger
     */
    public function __construct(
        protected DeclarationFigures $declarations,
        protected TaxLiabilityCalculator $liabilities,
        protected TaxReconciler $reconciler,
        protected TaxTracking $tracking,
        protected AccountingView $accounting,
        protected ReceivedAmounts $received,
        protected TaxLedger $ledger
    ) {}

    /**
     * Get the quarter of the ФОП, the current one.
     *
     * @param Profile $profile
     * @param int $year
     * @param int $quarter
     * @param CarbonImmutable|null $today
     *
     * @return array{
     *     profile: array{id: int, full_name: string, short_name: string, tax_group: string, is_active: bool, closed_at: string|null, money_format: string},
     *     year: int,
     *     quarter: int,
     *     start: string,
     *     end: string,
     *     is_current: bool,
     *     is_ended: bool,
     *     today: string,
     *     is_annual: bool,
     *     is_tracked: bool,
     *     status: string,
     *     due_at: string|null,
     *     declaration: array{
     *         period_id: int,
     *         status: string,
     *         submitted_at: string|null,
     *         is_locked: bool,
     *         income: array{ytd: string, previous: string, quarter: string},
     *         single_tax: array{rate: string, ytd: string, previous: string, quarter: string},
     *         military_levy: array{rate: string, ytd: string, previous: string, quarter: string},
     *     },
     *     esv: array{monthly: string, months: int, quarter: string, ytd: string},
     *     income_cap: array{income_cap: string, ytd_income: string, percent: string, excess: string, excess_rate: string, excess_tax: string},
     *     remaining: array<string, array{owed: string, paid: string, pending: string, balance: string, to_pay: string}>,
     *     to_pay: string,
     *     due: array{declaration: string, taxes: string, esv: string},
     *     received: list<array{currency: string, amount: string}>,
     *     receipts: list<array{kind: string, date: string, amount: string, currency: string, nbu_rate: string, uah_amount: string, client: string|null, invoice_number: string|null, description: string|null}>,
     *     taxes: list<array{kind: string, tax_type: string, amount: string, status: string, tax_payment_id: int|null, receipt: array<string, mixed>|null, period_month: int|null, paid_at: string|null, account: array{id: int, name: string, currency: string}|null, quarter: array{year: int, quarter: int}, month: string, due_at: string}>,
     * }
     */
    public function make(Profile $profile, int $year, int $quarter, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $figures = $this->declarations->forQuarter($profile, $year, $quarter);
        $liability = $this->liabilities->forQuarter($profile, $year, $quarter);
        $tracked = $this->tracking->tracks($profile, $year, $quarter, $today);
        $isCurrent = $year === $today->year && $quarter === $today->quarter;
        $start = CarbonImmutable::create($year, $quarter * 3 - 2);

        $states = [];

        foreach (OverviewData::TAXES as $type) {
            $states[$type->value] = $tracked
                ? collect($this->reconciler->forYear($profile, $type, $year, $today)['quarters'])->firstWhere('quarter', $quarter)
                : null;
        }

        $reading = fn (array $tax) => ['rate' => $tax['rate'], 'ytd' => $tax['ytd'], 'previous' => $tax['previously_declared'], 'quarter' => $tax['to_pay']];

        return [
            'profile' => OverviewData::profileOf($profile),
            'year' => $year,
            'quarter' => $quarter,
            'start' => $start->toDateString(),
            'end' => $start->endOfQuarter()->toDateString(),
            'is_current' => $isCurrent,
            'is_ended' => $start->endOfQuarter()->startOfDay()->lt($today),
            'today' => $today->toDateString(),
            'is_annual' => $figures['is_annual'],
            'is_tracked' => $tracked,
            ...QuarterStatus::of($isCurrent, $states),
            'declaration' => [
                'period_id' => (int) $figures['period']['id'],
                'status' => $figures['period']['declaration_status'],
                'submitted_at' => $figures['period']['declaration_submitted_at'],
                'is_locked' => $figures['period']['is_locked'],
                'income' => ['ytd' => $figures['income_ytd'], 'previous' => $liability['previous_ytd_income'], 'quarter' => $liability['quarter_income']],
                'single_tax' => $reading($figures['single_tax']),
                'military_levy' => $reading($figures['military_levy']),
            ],
            'esv' => [
                'monthly' => $figures['esv']['monthly'],
                'months' => (int) $figures['esv']['months'],
                'quarter' => $figures['esv']['owed'],
                'ytd' => $figures['esv']['ytd'],
            ],
            'income_cap' => $figures['income_cap'],
            'remaining' => $figures['remaining'],
            'to_pay' => Decimal::money(Decimal::sum(array_column($figures['remaining'], 'to_pay'))),
            'due' => [
                'declaration' => $figures['period']['declaration_due_at'],
                'taxes' => $figures['period']['tax_due_at'],
                'esv' => $figures['period']['esv_due_at'],
            ],
            'received' => $this->received->byQuarter()[$year][$quarter] ?? [],
            'receipts' => $this->accounting->rows($year, $quarter)->map(fn (array $row) => [
                'kind' => $row['type'] === 'refund' ? 'refund' : 'receipt',
                'date' => $row['date'],
                'amount' => $row['amount'],
                'currency' => $row['currency'],
                'nbu_rate' => $row['nbu_rate'],
                'uah_amount' => $row['uah_amount'],
                'client' => $row['client_name'],
                'invoice_number' => $row['invoice_number'],
                'description' => $row['description'],
            ])->values()->all(),
            'taxes' => $this->taxes($profile, $year, $quarter, $today),
        ];
    }

    /**
     * Get the tax ledger's items, which belong to the quarter: the unpaid first, then failed, sent and paid; each
     * oldest first (a receipt's date, ЄСВ's month, a payment's date), a receipt's ЄП before its ВЗ.
     *
     * @param Profile $profile
     * @param int $year
     * @param int $quarter
     * @param CarbonImmutable $today
     *
     * @return list<array<string, mixed>>
     */
    protected function taxes(Profile $profile, int $year, int $quarter, CarbonImmutable $today): array
    {
        $order = ['single_tax' => 0, 'military_levy' => 1, 'social_contribution' => 2];
        $date = fn (array $item) => $item['paid_at'] ?? $item['receipt']['received_at'] ?? ($item['month'] . '-01');

        return $this->ledger->items($profile, $year, [$quarter], $today)
            ->filter(fn (array $item) => (int) $item['quarter']['year'] === $year && (int) $item['quarter']['quarter'] === $quarter)
            ->sort(fn (array $a, array $b) => array_search($a['status'], TaxLedger::STATUSES, true) <=> array_search($b['status'], TaxLedger::STATUSES, true)
                ?: $date($a) <=> $date($b)
                ?: ($a['receipt']['id'] ?? $a['tax_payment_id'] ?? 0) <=> ($b['receipt']['id'] ?? $b['tax_payment_id'] ?? 0)
                ?: $order[$a['tax_type']] <=> $order[$b['tax_type']])
            ->values()
            ->all();
    }
}
