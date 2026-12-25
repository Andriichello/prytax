<?php

namespace PryTax\Services\Taxes;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PryTax\Enums\EsvStatus;
use PryTax\Enums\TaxPaymentStatus;
use PryTax\Enums\TaxType;
use PryTax\Helpers\Decimal;
use PryTax\Models\EsvObligation;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\Refund;
use PryTax\Models\TaxPayment;
use PryTax\Models\TaxRule;

/**
 * Class TaxLiabilityCalculator.
 *
 * Liabilities of a profile's quarter, computed from its receipts and refunds on demand, never stored (design.md
 * §8.1). Income is the sum of the already rounded `uah_amount` of the receipts, less refunds. The year-to-date ЄП and
 * ВЗ, `ROUND_HALF_UP(Σ YTD × rate, 2)`, are the declaration's figures, and a quarter owes the difference between its
 * year-to-date figure and the previous quarter's: that is authoritative. The standalone `ROUND(Σ quarter × rate)` and
 * the sum of the per-receipt hints are cross-checks, shown with their kopeck deltas. A rate, which changes during a
 * year, splits the income into segments by the receipts' tax rules. Year-to-date income above the cap is taxed at the
 * excess rate (15 %) instead of the single tax's (п. 293.4), so the ЄП figures, the standalone check included, carry
 * the difference on the excess, while the per-receipt hints stay at 5 % and their delta shows it: `overCap()` gives it
 * for each quarter. A month of ЄСВ, which has no obligation, such as one before the tracking starts, owes what was paid
 * for it, as nothing else is known about it.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Services\Taxes
 */
class TaxLiabilityCalculator
{
    /**
     * TaxLiabilityCalculator constructor.
     *
     * @param TaxRuleResolver $rules
     * @param EsvObligationScheduler $esv
     */
    public function __construct(
        protected TaxRuleResolver $rules,
        protected EsvObligationScheduler $esv
    ) {}

    /**
     * Get the liabilities of the profile's quarter.
     *
     * @param Profile $profile
     * @param int $year
     * @param int $quarter
     *
     * @return array{
     *     year: int,
     *     quarter: int,
     *     quarter_income: string,
     *     ytd_income: string,
     *     previous_ytd_income: string,
     *     payments_count: int,
     *     single_tax: array<string, string>,
     *     military_levy: array<string, string>,
     *     esv: array<string, string|int>,
     *     cap: array<string, string>,
     * }
     */
    public function forQuarter(Profile $profile, int $year, int $quarter): array
    {
        $segments = $this->segmentsByQuarter($profile, $year, $quarter);
        $rules = $this->rulesOf($segments);

        $ytd = $this->mergeSegments($segments, fn (int $q) => $q <= $quarter);
        $previous = $this->mergeSegments($segments, fn (int $q) => $q < $quarter);
        $current = $this->mergeSegments($segments, fn (int $q) => $q === $quarter);

        $rule = $this->ruleOf($year, $quarter);

        $ytdIncome = $this->income($ytd);
        $cap = Decimal::of($rule?->income_cap_uah);
        $excess = Decimal::max($ytdIncome->minus($cap), 0);

        return [
            'year' => $year,
            'quarter' => $quarter,
            'quarter_income' => Decimal::money($this->income($current)),
            'ytd_income' => Decimal::money($ytdIncome),
            'previous_ytd_income' => Decimal::money($this->income($previous)),
            'payments_count' => array_sum(array_column($current, 'count')),
            'single_tax' => $this->tax($ytd, $previous, $current, $rules, 'single_tax_rate', 'ep_hints', $rule, $cap),
            'military_levy' => $this->tax($ytd, $previous, $current, $rules, 'military_levy_rate', 'vz_hints', $rule),
            'esv' => $this->esv($profile, $year, $quarter, $rule),
            'cap' => [
                'income_cap' => Decimal::money($cap),
                'ytd_income' => Decimal::money($ytdIncome),
                'percent' => Decimal::percent($ytdIncome, $cap),
                'excess' => Decimal::money($excess),
                'excess_rate' => Decimal::rate($rule?->excess_rate),
                'excess_tax' => Decimal::money(Decimal::times($excess, $rule?->excess_rate)),
            ],
        ];
    }

    /**
     * Get what each quarter of the profile's year owes of ЄП above the income cap, beyond the 5 % of its receipts:
     * the quarter's owed ЄП less the sum of its hints, so the kopecks of the rounding are in it as well. Only the
     * quarters, whose income is above the cap at least in part, are listed.
     *
     * @param Profile $profile
     * @param int $year
     *
     * @return array<int, BigDecimal> Keyed by the quarter, 1 to 4.
     */
    public function overCap(Profile $profile, int $year): array
    {
        $segments = $this->segmentsByQuarter($profile, $year, 4);
        $rules = $this->rulesOf($segments);
        $overCap = [];

        foreach (array_keys($segments) as $quarter) {
            $ytd = $this->mergeSegments($segments, fn (int $q) => $q <= $quarter);
            $previous = $this->mergeSegments($segments, fn (int $q) => $q < $quarter);
            $current = $this->mergeSegments($segments, fn (int $q) => $q === $quarter);

            $rule = $this->ruleOf($year, $quarter);
            $cap = Decimal::of($rule?->income_cap_uah);
            $surcharge = $this->excessSurcharge($this->income($ytd), $cap, $rule)
                ->minus($this->excessSurcharge($this->income($previous), $cap, $rule));

            if (!$surcharge->isPositive()) {
                continue;
            }

            $owed = Decimal::of($this->tax($ytd, $previous, $current, $rules, 'single_tax_rate', 'ep_hints', $rule, $cap)['hints_delta']);

            if ($owed->isPositive()) {
                $overCap[$quarter] = $owed;
            }
        }

        return $overCap;
    }

    /**
     * Get the income of each month of the profile's year: receipts less refunds, in UAH, with the per-receipt hints.
     *
     * @param Profile $profile
     * @param int $year
     *
     * @return array<int, array{income: string, single_tax_hints: string, military_levy_hints: string, count: int}>
     *                                                                                                              Keyed by the month, 1 to 12.
     */
    public function incomeByMonth(Profile $profile, int $year): array
    {
        $months = array_fill_keys(range(1, 12), [
            'income' => Decimal::zero(),
            'single_tax_hints' => Decimal::zero(),
            'military_levy_hints' => Decimal::zero(),
            'count' => 0,
        ]);

        $payments = Payment::query()
            ->where('profile_id', $profile->getKey())
            ->where('period_year', $year)
            ->groupBy('period_month')
            ->selectRaw('period_month, SUM(uah_amount) as income, SUM(single_tax_uah) as ep_hints')
            ->selectRaw('SUM(military_levy_uah) as vz_hints, COUNT(*) as count')
            ->get();

        foreach ($payments as $row) {
            $month = &$months[(int) $row->period_month];
            $month['income'] = $month['income']->plus(Decimal::of((string) $row->income));
            $month['single_tax_hints'] = $month['single_tax_hints']->plus(Decimal::of((string) $row->ep_hints));
            $month['military_levy_hints'] = $month['military_levy_hints']->plus(Decimal::of((string) $row->vz_hints));
            $month['count'] += (int) $row->count;
            unset($month);
        }

        $refunds = Refund::query()
            ->where('profile_id', $profile->getKey())
            ->where('period_year', $year)
            ->with('taxRule')
            ->get(['id', 'period_month', 'tax_rule_id', 'uah_amount']);

        foreach ($refunds as $refund) {
            $month = &$months[(int) $refund->period_month];
            $month['income'] = $month['income']->minus(Decimal::of($refund->uah_amount));
            $month['single_tax_hints'] = $month['single_tax_hints']->minus(Decimal::times($refund->uah_amount, $refund->taxRule->single_tax_rate));
            $month['military_levy_hints'] = $month['military_levy_hints']->minus(Decimal::times($refund->uah_amount, $refund->taxRule->military_levy_rate));
            unset($month);
        }

        return array_map(fn (array $month) => [
            'income' => Decimal::money($month['income']),
            'single_tax_hints' => Decimal::money($month['single_tax_hints']),
            'military_levy_hints' => Decimal::money($month['military_levy_hints']),
            'count' => $month['count'],
        ], $months);
    }

    /**
     * Get the income of the profile's year up to the quarter, by quarter and tax rule: receipts less refunds, the
     * sums of the per-receipt hints, and the counts of receipts.
     *
     * @param Profile $profile
     * @param int $year
     * @param int $quarter
     *
     * @return array<int, array<int, array{income: BigDecimal, ep_hints: BigDecimal, vz_hints: BigDecimal, refunds: BigDecimal, count: int}>>
     */
    protected function segmentsByQuarter(Profile $profile, int $year, int $quarter): array
    {
        $segments = [];
        $empty = fn () => [
            'income' => Decimal::zero(),
            'ep_hints' => Decimal::zero(),
            'vz_hints' => Decimal::zero(),
            'refunds' => Decimal::zero(),
            'count' => 0,
        ];

        $payments = Payment::query()
            ->where('profile_id', $profile->getKey())
            ->yearToQuarter($year, $quarter)
            ->groupBy('period_quarter', 'tax_rule_id')
            ->selectRaw('period_quarter, tax_rule_id, SUM(uah_amount) as income, SUM(single_tax_uah) as ep_hints')
            ->selectRaw('SUM(military_levy_uah) as vz_hints, COUNT(*) as count')
            ->get();

        foreach ($payments as $row) {
            $segment = $segments[(int) $row->period_quarter][(int) $row->tax_rule_id] ?? $empty();
            $segment['income'] = $segment['income']->plus(Decimal::of((string) $row->income));
            $segment['ep_hints'] = $segment['ep_hints']->plus(Decimal::of((string) $row->ep_hints));
            $segment['vz_hints'] = $segment['vz_hints']->plus(Decimal::of((string) $row->vz_hints));
            $segment['count'] += (int) $row->count;
            $segments[(int) $row->period_quarter][(int) $row->tax_rule_id] = $segment;
        }

        $refunds = Refund::query()
            ->where('profile_id', $profile->getKey())
            ->where('period_year', $year)
            ->where('period_quarter', '<=', $quarter)
            ->with('taxRule')
            ->get(['id', 'period_quarter', 'tax_rule_id', 'uah_amount']);

        // A refund takes back the hints of its own amount, each rounded as a receipt's are
        foreach ($refunds as $refund) {
            $segment = $segments[(int) $refund->period_quarter][(int) $refund->tax_rule_id] ?? $empty();
            $segment['income'] = $segment['income']->minus(Decimal::of($refund->uah_amount));
            $segment['refunds'] = $segment['refunds']->plus(Decimal::of($refund->uah_amount));
            $segment['ep_hints'] = $segment['ep_hints']->minus(Decimal::times($refund->uah_amount, $refund->taxRule->single_tax_rate));
            $segment['vz_hints'] = $segment['vz_hints']->minus(Decimal::times($refund->uah_amount, $refund->taxRule->military_levy_rate));
            $segments[(int) $refund->period_quarter][(int) $refund->tax_rule_id] = $segment;
        }

        return $segments;
    }

    /**
     * Get the tax rules of the segments.
     *
     * @param array<int, array<int, array>> $segments
     *
     * @return Collection<int, TaxRule> Keyed by the id.
     */
    protected function rulesOf(array $segments): Collection
    {
        $ids = [];

        foreach ($segments as $byRule) {
            foreach (array_keys($byRule) as $ruleId) {
                $ids[$ruleId] = true;
            }
        }

        return TaxRule::query()->whereKey(array_keys($ids))->get()->keyBy('id');
    }

    /**
     * Get the tax rule in effect at the end of the quarter, or the latest one.
     *
     * @param int $year
     * @param int $quarter
     *
     * @return TaxRule|null
     */
    protected function ruleOf(int $year, int $quarter): ?TaxRule
    {
        return $this->rules->find(CarbonImmutable::create($year, $quarter * 3)->endOfMonth())
            ?? TaxRule::query()->orderByDesc('effective_from')->first();
    }

    /**
     * Merge the segments of the quarters, which the filter accepts, by tax rule.
     *
     * @param array<int, array<int, array>> $segments
     * @param callable(int): bool $filter
     *
     * @return array<int, array{income: BigDecimal, ep_hints: BigDecimal, vz_hints: BigDecimal, refunds: BigDecimal, count: int}>
     */
    protected function mergeSegments(array $segments, callable $filter): array
    {
        $merged = [];

        foreach ($segments as $quarter => $byRule) {
            if (!$filter((int) $quarter)) {
                continue;
            }

            foreach ($byRule as $ruleId => $segment) {
                $into = $merged[$ruleId] ?? null;

                $merged[$ruleId] = $into === null ? $segment : [
                    'income' => $into['income']->plus($segment['income']),
                    'ep_hints' => $into['ep_hints']->plus($segment['ep_hints']),
                    'vz_hints' => $into['vz_hints']->plus($segment['vz_hints']),
                    'refunds' => $into['refunds']->plus($segment['refunds']),
                    'count' => $into['count'] + $segment['count'],
                ];
            }
        }

        return $merged;
    }

    /**
     * Get the income of the segments.
     *
     * @param array<int, array{income: BigDecimal}> $segments
     *
     * @return BigDecimal
     */
    protected function income(array $segments): BigDecimal
    {
        return Decimal::sum(array_column($segments, 'income'));
    }

    /**
     * Get the liability of the segments: ROUND_HALF_UP(Σ segment income × the segment rule's rate + extra, 2).
     *
     * @param array<int, array{income: BigDecimal}> $segments
     * @param Collection<int, TaxRule> $rules
     * @param string $rateColumn
     * @param BigDecimal|null $extra Added before rounding, such as the surcharge on the excess over the cap.
     *
     * @return BigDecimal
     */
    protected function liability(array $segments, $rules, string $rateColumn, ?BigDecimal $extra = null): BigDecimal
    {
        $sum = $extra ?? Decimal::zero();

        foreach ($segments as $ruleId => $segment) {
            $sum = $sum->plus($segment['income']->multipliedBy(Decimal::of($rules->get($ruleId)?->$rateColumn)));
        }

        return Decimal::round($sum);
    }

    /**
     * Get what the excess of the year-to-date income over the cap adds to the single tax, before rounding: the excess
     * at the excess rate instead of the single tax's.
     *
     * @param BigDecimal $income
     * @param BigDecimal|null $cap
     * @param TaxRule|null $rule
     *
     * @return BigDecimal
     */
    protected function excessSurcharge(BigDecimal $income, ?BigDecimal $cap, ?TaxRule $rule): BigDecimal
    {
        if ($cap === null || $cap->isZero() || $rule === null) {
            return Decimal::zero();
        }

        return Decimal::max($income->minus($cap), 0)
            ->multipliedBy(Decimal::of($rule->excess_rate)->minus(Decimal::of($rule->single_tax_rate)));
    }

    /**
     * Get the figures of one tax of the quarter: year-to-date, the previous quarter's year-to-date, the owed
     * difference, and the two cross-checks with their deltas (owed − check).
     *
     * @param array $ytd
     * @param array $previous
     * @param array $current
     * @param Collection<int, TaxRule> $rules
     * @param string $rateColumn
     * @param string $hintsKey
     * @param TaxRule|null $rule
     * @param BigDecimal|null $cap The income cap, above which the single tax is the excess rate; null for ВЗ.
     *
     * @return array<string, string>
     */
    protected function tax(
        array $ytd,
        array $previous,
        array $current,
        $rules,
        string $rateColumn,
        string $hintsKey,
        ?TaxRule $rule,
        ?BigDecimal $cap = null
    ): array {
        $ytdExcess = $this->excessSurcharge($this->income($ytd), $cap, $rule);
        $previousExcess = $this->excessSurcharge($this->income($previous), $cap, $rule);

        $ytdLiability = $this->liability($ytd, $rules, $rateColumn, $ytdExcess);
        $previousLiability = $this->liability($previous, $rules, $rateColumn, $previousExcess);
        $owed = $ytdLiability->minus($previousLiability);
        $standalone = $this->liability($current, $rules, $rateColumn, $ytdExcess->minus($previousExcess));

        $hints = Decimal::sum(array_column($current, $hintsKey));

        return [
            'rate' => Decimal::rate($rule?->$rateColumn),
            'ytd' => Decimal::money($ytdLiability),
            'previous_ytd' => Decimal::money($previousLiability),
            'owed' => Decimal::money($owed),
            'standalone' => Decimal::money($standalone),
            'standalone_delta' => Decimal::money($owed->minus($standalone)),
            'hints_sum' => Decimal::money($hints),
            'hints_delta' => Decimal::money($owed->minus($hints)),
        ];
    }

    /**
     * Get the ЄСВ of the quarter and of the year up to it: the sums of its due months, and of what was paid (sent
     * included) for the months without an obligation, such as the ones before the tracking starts.
     *
     * @param Profile $profile
     * @param int $year
     * @param int $quarter
     * @param TaxRule|null $rule
     *
     * @return array{monthly: string, months: int, owed: string, ytd: string}
     */
    protected function esv(Profile $profile, int $year, int $quarter, ?TaxRule $rule): array
    {
        // Creates the missing months and removes the untracked ones, so the figure doesn't depend on who did it first
        $months = $this->esv->ensureYear($profile, $year);

        $due = $months->filter(fn (EsvObligation $month) => $month->month <= $quarter * 3 && $month->status === EsvStatus::Due);
        $inQuarter = $due->filter(fn (EsvObligation $month) => $month->month > ($quarter - 1) * 3);

        $untracked = TaxPayment::query()
            ->where('profile_id', $profile->getKey())
            ->where('tax_type', TaxType::SocialContribution->value)
            ->where('period_year', $year)
            ->where('period_month', '<=', $quarter * 3)
            ->whereNotIn('period_month', $months->keys())
            ->where('status', '!=', TaxPaymentStatus::Failed->value)
            ->get(['period_quarter', 'amount']);

        return [
            'monthly' => Decimal::money($rule?->esv_monthly),
            'months' => $inQuarter->count(),
            'owed' => Decimal::money(Decimal::sum([
                ...$inQuarter->pluck('amount_due'),
                ...$untracked->where('period_quarter', $quarter)->pluck('amount'),
            ])),
            'ytd' => Decimal::money(Decimal::sum([...$due->pluck('amount_due'), ...$untracked->pluck('amount')])),
        ];
    }
}
