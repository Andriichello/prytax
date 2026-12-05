<?php

namespace Tests\Concerns;

use Core\Models\User;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Console\Terminal\TerminalSource;
use PryTax\Models\Integration;

/**
 * Trait TerminalFixtures.
 *
 * Fixed data of the terminal's screens, shaped as `OverviewData` and `QuarterData` give it: a ФОП with two whole years
 * (2025 and 2026, today 5 December 2026), its quarters paid, due, overdue, in progress or owing nothing, amounts in
 * the `space_dot` format (grouped by U+202F); a source of them for the full-screen app; and the terminal's
 * integration turned on for a user, with a session through it.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Concerns
 */
trait TerminalFixtures
{
    /**
     * Turn the terminal's integration of the user's organization on, by the user, acting as them unless another
     * user is named; with changes allowed, and some ФОП only, when asked.
     *
     * @param User $user
     * @param bool $writes
     * @param list<int>|null $profileIds
     * @param User|null $actor
     *
     * @return Integration
     */
    protected function turnTerminalOn(User $user, bool $writes = false, ?array $profileIds = null, ?User $actor = null): Integration
    {
        $factory = Integration::factory()->terminal()->enabled($user);

        return ($writes ? $factory->writes($user) : $factory)->create(['acting_user_id' => $actor?->id, 'profile_ids' => $profileIds]);
    }

    /**
     * Get a session as the user, through the terminal's integration of their organization, turned on.
     *
     * @param User $user
     * @param bool $writes
     * @param list<int>|null $profileIds
     *
     * @return TerminalSession
     */
    protected function terminalSession(User $user, bool $writes = false, ?array $profileIds = null): TerminalSession
    {
        return new TerminalSession($user, $this->turnTerminalOn($user, $writes, $profileIds));
    }

    /**
     * Get the overview of a ФОП.
     *
     * @param int $id
     * @param string $shortName
     *
     * @return array<string, mixed>
     */
    protected function overviewFixture(int $id = 1, string $shortName = 'Коваленко О. П.'): array
    {
        $statuses = [
            2026 => [4 => ['in_progress', null], 3 => ['overdue', '2026-11-19'], 2 => ['due', '2026-12-19'], 1 => ['paid', null]],
            2025 => [4 => ['paid', null], 3 => ['paid', null], 2 => ['none', null], 1 => ['paid', null]],
        ];
        $years = [];

        foreach ($statuses as $year => $quarters) {
            $rows = [];

            foreach ($quarters as $quarter => [$status, $dueAt]) {
                $income = $year === 2026 ? 1000000 + $quarter * 250000 : 400000 + $quarter * 100000;
                $tax = fn (float $rate) => ['owed' => number_format($income * $rate, 2, '.', ''), 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'due_at' => "$year-11-19", 'state' => 'closed'];
                $rows[] = [
                    'year' => $year,
                    'quarter' => $quarter,
                    'start' => sprintf('%d-%02d-01', $year, $quarter * 3 - 2),
                    'end' => sprintf('%d-%02d-%02d', $year, $quarter * 3, in_array($quarter, [1, 4], true) ? 31 : 30),
                    'is_current' => $year === 2026 && $quarter === 4,
                    'income' => number_format($income, 2, '.', ''),
                    'received' => [['currency' => 'EUR', 'amount' => '1000.00'], ['currency' => 'USD', 'amount' => number_format($income / 41, 2, '.', '')]],
                    'taxes' => [
                        'single_tax' => $status === 'none' ? null : $tax(0.05),
                        'military_levy' => $status === 'none' ? null : $tax(0.01),
                        'social_contribution' => $status === 'none' ? null : ['owed' => '5707.02', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'due_at' => "$year-10-20", 'state' => 'closed'],
                    ],
                    'status' => $status,
                    'due_at' => $dueAt,
                    'due' => ['declaration' => ($quarter === 4 ? $year + 1 : $year) . '-12-09', 'taxes' => ($quarter === 4 ? $year + 1 : $year) . '-12-19', 'esv' => ($quarter === 4 ? $year + 1 : $year) . '-12-20'],
                ];
            }

            $years[] = [
                'year' => $year,
                'income' => number_format(array_sum(array_column($rows, 'income')), 2, '.', ''),
                'cap' => ['cap' => '10091049.00', 'percent' => $year === 2026 ? '84.2' : '25.0', 'left' => '1591049.00'],
                'taxes' => ['single_tax' => '250000.00', 'military_levy' => '50000.00', 'social_contribution' => '22828.08'],
                'received' => [['currency' => 'EUR', 'amount' => '4000.00']],
                'quarters' => $rows,
            ];
        }

        return [
            'profile' => ['id' => $id, 'full_name' => 'Коваленко Олена Петрівна', 'short_name' => $shortName, 'tax_group' => '3', 'is_active' => true, 'closed_at' => null, 'money_format' => 'space_dot'],
            'today' => '2026-12-05',
            'loaded_at' => '2026-12-05T12:31:00+02:00',
            'current' => ['year' => 2026, 'quarter' => 4],
            'years' => $years,
        ];
    }

    /**
     * Get a quarter of a ФОП, with receipts.
     *
     * @param int $year
     * @param int $quarter
     * @param int $receipts
     *
     * @return array<string, mixed>
     */
    protected function quarterFixture(int $year = 2026, int $quarter = 3, int $receipts = 3): array
    {
        $reading = ['rate' => '0.0500', 'ytd' => '150000.00', 'previous' => '100000.00', 'quarter' => '50000.00'];

        return [
            'profile' => $this->overviewFixture()['profile'],
            'year' => $year,
            'quarter' => $quarter,
            'start' => sprintf('%d-%02d-01', $year, $quarter * 3 - 2),
            'end' => sprintf('%d-%02d-30', $year, $quarter * 3),
            'is_current' => false,
            'is_annual' => $quarter === 4,
            'is_tracked' => true,
            'status' => 'overdue',
            'due_at' => '2026-11-19',
            'declaration' => [
                'status' => 'none',
                'submitted_at' => null,
                'is_locked' => false,
                'income' => ['ytd' => '3000000.00', 'previous' => '2000000.00', 'quarter' => '1000000.00'],
                'single_tax' => $reading,
                'military_levy' => [...$reading, 'rate' => '0.0100'],
            ],
            'esv' => ['monthly' => '1902.34', 'months' => 3, 'quarter' => '5707.02', 'ytd' => '17121.06'],
            'income_cap' => ['income_cap' => '10091049.00', 'ytd_income' => '3000000.00', 'percent' => '29.7', 'excess' => '0.00', 'excess_rate' => '0.1500', 'excess_tax' => '0.00'],
            'remaining' => [
                'single_tax' => ['owed' => '50000.00', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'to_pay' => '50000.00'],
                'military_levy' => ['owed' => '10000.00', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'to_pay' => '10000.00'],
                'social_contribution' => ['owed' => '5707.02', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'to_pay' => '5707.02'],
            ],
            'to_pay' => '65707.02',
            'due' => ['declaration' => '2026-11-09', 'taxes' => '2026-11-19', 'esv' => '2026-10-19'],
            'received' => [['currency' => 'USD', 'amount' => '24000.00']],
            'receipts' => array_map(fn (int $index) => [
                'kind' => 'receipt',
                'date' => sprintf('%d-%02d-%02d', $year, $quarter * 3 - 2, $index + 1),
                'amount' => '8000.00',
                'currency' => 'USD',
                'nbu_rate' => '41.6667',
                'uah_amount' => '333333.33',
                'client' => "Клієнт з дуже довгою назвою, якої не вміщує вузьке вікно № $index",
                'invoice_number' => "INV-$index",
                'description' => null,
            ], range(1, $receipts)),
        ];
    }

    /**
     * Get a source of the fixtures, which counts its reads.
     *
     * @param int $profiles The number of ФОП, the last one closed when there are several.
     *
     * @return TerminalSource&object{reads: list<string>}
     */
    protected function sourceFixture(int $profiles = 1): TerminalSource
    {
        $test = $this;

        return new class($test, $profiles) implements TerminalSource
        {
            /**
             * The reads, such as `overview:1` and `quarter:1:2026:3`.
             *
             * @var list<string>
             */
            public array $reads = [];

            public function __construct(protected object $test, protected int $count) {}

            public function profiles(): array
            {
                return array_map(fn (int $id) => [
                    'id' => $id,
                    'full_name' => "ФОП номер $id",
                    'short_name' => "ФОП $id",
                    'is_active' => $id === 1 || $id < $this->count,
                ], range(1, $this->count));
            }

            public function overview(int $profile): array
            {
                $this->reads[] = "overview:$profile";

                return (fn () => $this->overviewFixture($profile, "ФОП $profile"))->call($this->test);
            }

            public function quarter(int $profile, int $year, int $quarter): array
            {
                $this->reads[] = "quarter:$profile:$year:$quarter";

                return (fn () => $this->quarterFixture($year, $quarter))->call($this->test);
            }
        };
    }
}
