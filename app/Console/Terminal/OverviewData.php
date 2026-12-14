<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use PryTax\Enums\TaxType;
use PryTax\Helpers\Decimal;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Services\Reports\AccountingBooks;
use PryTax\Services\Taxes\DeadlineScheduler;
use PryTax\Services\Taxes\TaxReconciler;
use PryTax\Services\Taxes\TaxTracking;

/**
 * Class OverviewData.
 *
 * The terminal's overview of a ФОП: every year from the first with data (its first receipt, or the start of its tax
 * tracking, whichever is earlier) to the current one (or to its closure), newest first, each with its quarters up to
 * today's, newest first. Every figure is the services': the income and the cap of the income book
 * (`AccountingBooks::income`), each tax's owed amount, payments, running balance, deadline and state of the
 * reconciliation (`TaxReconciler::forYear`, the API's `taxes/{year}/reconciliation`), the declaration's deadline of
 * the tax period (`DeadlineScheduler`) and its declaration's status; per year, so a year costs four reads, not one per quarter. The year's taxes
 * add up its quarters' owed amounts; the status is `QuarterStatus`'s. Run it inside `TerminalSession::read()`.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class OverviewData
{
    /**
     * The taxes, in the order of the terminal's columns: ЄП, ВЗ, ЄСВ.
     *
     * @var list<TaxType>
     */
    public const array TAXES = [TaxType::SingleTax, TaxType::MilitaryLevy, TaxType::SocialContribution];

    /**
     * OverviewData constructor.
     *
     * @param AccountingBooks $books
     * @param TaxReconciler $reconciler
     * @param TaxTracking $tracking
     * @param DeadlineScheduler $deadlines
     * @param ReceivedAmounts $received
     */
    public function __construct(
        protected AccountingBooks $books,
        protected TaxReconciler $reconciler,
        protected TaxTracking $tracking,
        protected DeadlineScheduler $deadlines,
        protected ReceivedAmounts $received
    ) {}

    /**
     * Get the overview of the ФОП, the current one.
     *
     * @param Profile $profile
     * @param CarbonImmutable|null $today
     *
     * @return array{
     *     profile: array{id: int, full_name: string, short_name: string, tax_group: string, is_active: bool, closed_at: string|null, money_format: string},
     *     today: string,
     *     loaded_at: string,
     *     current: array{year: int, quarter: int},
     *     years: list<array{
     *         year: int,
     *         income: string,
     *         cap: array{cap: string, percent: string, left: string},
     *         taxes: array{single_tax: string|null, military_levy: string|null, social_contribution: string|null},
     *         received: list<array{currency: string, amount: string}>,
     *         quarters: list<array{
     *             year: int,
     *             quarter: int,
     *             start: string,
     *             end: string,
     *             is_current: bool,
     *             income: string,
     *             received: list<array{currency: string, amount: string}>,
     *             taxes: array<string, array{owed: string, paid: string, pending: string, balance: string, due_at: string, state: string}|null>,
     *             status: string,
     *             due_at: string|null,
     *             due: array{declaration: string, taxes: string, esv: string},
     *             declaration: string,
     *         }>,
     *     }>,
     * }
     */
    public function make(Profile $profile, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        [$first, $last] = $this->span($profile, $today);
        $received = $this->received->byQuarter();
        $years = [];

        for ($year = $last[0]; $year >= $first[0]; $year--) {
            $from = $year === $first[0] ? $first[1] : 1;
            $to = $year === $last[0] ? $last[1] : 4;
            $years[] = $this->year($profile, $year, $from, $to, $received[$year] ?? [], $today);
        }

        return [
            'profile' => self::profileOf($profile),
            'today' => $today->toDateString(),
            'loaded_at' => CarbonImmutable::now()->toIso8601String(),
            'current' => ['year' => $today->year, 'quarter' => $today->quarter],
            'years' => $years,
        ];
    }

    /**
     * Describe the ФОП for a screen's header.
     *
     * @param Profile $profile
     *
     * @return array{id: int, full_name: string, short_name: string, tax_group: string, is_active: bool, closed_at: string|null, money_format: string}
     */
    public static function profileOf(Profile $profile): array
    {
        return [
            'id' => $profile->id,
            'full_name' => $profile->full_name,
            'short_name' => $profile->short_name,
            'tax_group' => (string) $profile->tax_group,
            'is_active' => (bool) $profile->is_active,
            'closed_at' => $profile->closed_at?->toDateString(),
            // How the ФОП's screens write amounts (Налаштування → Відображення), such as `space_dot`
            'money_format' => (string) $profile->setting('display.money_format'),
        ];
    }

    /**
     * Get the first and the last quarter of the overview, as pairs of a year and a quarter: from the earlier of the
     * tracking's start and the first receipt, to the earlier of today's quarter and the closure's.
     *
     * @param Profile $profile
     * @param CarbonImmutable $today
     *
     * @return array{0: array{0: int, 1: int}, 1: array{0: int, 1: int}}
     */
    protected function span(Profile $profile, CarbonImmutable $today): array
    {
        $start = $this->tracking->start($profile);
        $first = [$start->year, $start->quarter];
        $receipt = Payment::query()->orderBy('period_year')->orderBy('period_quarter')->first(['period_year', 'period_quarter']);

        if ($receipt !== null && [$receipt->period_year, $receipt->period_quarter] < $first) {
            $first = [(int) $receipt->period_year, (int) $receipt->period_quarter];
        }

        $last = [$today->year, $today->quarter];
        $end = $this->tracking->end($profile);

        if ($end !== null && [$end->year, $end->quarter] < $last) {
            $last = [$end->year, $end->quarter];
        }

        return [$first, max($first, $last)];
    }

    /**
     * Get a year of the overview with its quarters from one to another, newest first.
     *
     * @param Profile $profile
     * @param int $year
     * @param int $from
     * @param int $to
     * @param array<int, list<array{currency: string, amount: string}>> $received
     * @param CarbonImmutable $today
     *
     * @return array<string, mixed>
     */
    protected function year(Profile $profile, int $year, int $from, int $to, array $received, CarbonImmutable $today): array
    {
        $book = $this->books->income($profile, $year, $today);
        $income = collect($book['quarters'])->keyBy('quarter');
        $series = [];

        foreach (self::TAXES as $type) {
            $series[$type->value] = collect($this->reconciler->forYear($profile, $type, $year, $today)['quarters'])->keyBy('quarter');
        }

        $quarters = [];

        for ($quarter = $to; $quarter >= $from; $quarter--) {
            $tracked = $this->tracking->tracks($profile, $year, $quarter, $today);
            $taxes = [];

            foreach (self::TAXES as $type) {
                $own = $tracked ? $series[$type->value]->get($quarter) : null;
                $taxes[$type->value] = $own === null ? null : [
                    'owed' => $own['owed'],
                    'paid' => $own['paid'],
                    'pending' => $own['pending'],
                    'balance' => $own['balance'],
                    'due_at' => $own['due_at'],
                    'state' => $own['state'],
                ];
            }

            $isCurrent = $year === $today->year && $quarter === $today->quarter;
            $period = $this->deadlines->ensure($profile, $year, $quarter);
            $start = CarbonImmutable::create($year, $quarter * 3 - 2);

            $quarters[] = [
                'year' => $year,
                'quarter' => $quarter,
                'start' => $start->toDateString(),
                'end' => $start->endOfQuarter()->toDateString(),
                'is_current' => $isCurrent,
                'income' => $income->get($quarter)['total'] ?? '0.00',
                'received' => $received[$quarter] ?? [],
                'taxes' => $taxes,
                ...QuarterStatus::of($isCurrent, $taxes),
                'due' => [
                    'declaration' => $period->declaration_due_at->toDateString(),
                    'taxes' => $period->tax_due_at->toDateString(),
                    'esv' => $period->esv_due_at->toDateString(),
                ],
                'declaration' => $period->declaration_status->value,
            ];
        }

        $totals = [];

        foreach (self::TAXES as $type) {
            $owed = array_filter(array_map(fn (array $quarter) => $quarter['taxes'][$type->value]['owed'] ?? null, $quarters), fn (?string $owed) => $owed !== null);
            $totals[$type->value] = $owed === [] ? null : Decimal::money(Decimal::sum($owed));
        }

        return [
            'year' => $year,
            'income' => $book['ytd'],
            'cap' => $book['limit'],
            'taxes' => $totals,
            'received' => ReceivedAmounts::total(array_column($quarters, 'received')),
            'quarters' => $quarters,
        ];
    }
}
