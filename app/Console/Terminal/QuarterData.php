<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use PryTax\Helpers\Decimal;
use PryTax\Models\Profile;
use PryTax\Services\Reports\AccountingView;
use PryTax\Services\Reports\DeclarationFigures;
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
 * amounts per currency of `ReceivedAmounts`. The total left to pay adds up the taxes'. Run it inside
 * `TerminalSession::read()`.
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
     */
    public function __construct(
        protected DeclarationFigures $declarations,
        protected TaxLiabilityCalculator $liabilities,
        protected TaxReconciler $reconciler,
        protected TaxTracking $tracking,
        protected AccountingView $accounting,
        protected ReceivedAmounts $received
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
     *     is_annual: bool,
     *     is_tracked: bool,
     *     status: string,
     *     due_at: string|null,
     *     declaration: array{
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
            'is_annual' => $figures['is_annual'],
            'is_tracked' => $tracked,
            ...QuarterStatus::of($isCurrent, $states),
            'declaration' => [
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
        ];
    }
}
