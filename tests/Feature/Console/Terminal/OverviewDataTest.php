<?php

namespace Tests\Feature\Console\Terminal;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PryTax\Console\Terminal\OverviewData;
use PryTax\Console\Terminal\QuarterStatus;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Enums\TaxType;
use PryTax\Helpers\Decimal;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\TaxOpeningBalance;
use PryTax\Models\TaxPayment;
use PryTax\Services\Reports\AccountingBooks;
use PryTax\Services\Taxes\TaxReconciler;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class OverviewDataTest.
 *
 * The terminal's overview of a ФОП (`OverviewData`): its years and quarters, newest first, with the figures of the
 * income book and of the reconciliation, the amounts received per currency, a quarter without income, the statuses,
 * a year before the tax tracking, a closed ФОП, and nothing kept after the read.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class OverviewDataTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * Test that every quarter's income and taxes are the services', the year's totals add them up, and a quarter
     * without income has none.
     *
     * @return void
     */
    public function testTakesTheFiguresOfTheServices(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = $this->createProfile();
        $this->receive($profile, '2026-02-10', '1000.00', 'USD');
        $this->receive($profile, '2026-08-12', '500.00', 'EUR');
        $this->receive($profile, '2026-09-01', '250.00', 'USD');

        $overview = $this->overviewOf($profile);
        $expected = $this->inProfile($profile, fn () => [
            'book' => app(AccountingBooks::class)->income($profile, 2026),
            'series' => collect(OverviewData::TAXES)->mapWithKeys(fn (TaxType $type) => [
                $type->value => collect(app(TaxReconciler::class)->forYear($profile, $type, 2026)['quarters'])->keyBy('quarter'),
            ]),
        ]);

        [$year] = $overview['years'];
        $quarters = collect($year['quarters'])->keyBy('quarter');

        $this->assertSame([2026], array_column($overview['years'], 'year'));
        $this->assertSame([4, 3, 2, 1], $quarters->keys()->all());
        $this->assertSame($expected['book']['ytd'], $year['income']);
        $this->assertSame($expected['book']['limit'], $year['cap']);
        $this->assertSame('0.00', $quarters[2]['income']);
        $this->assertSame([], $quarters[2]['received']);
        $this->assertSame([['currency' => 'EUR', 'amount' => '500.00'], ['currency' => 'USD', 'amount' => '250.00']], $quarters[3]['received']);
        $this->assertSame([['currency' => 'EUR', 'amount' => '500.00'], ['currency' => 'USD', 'amount' => '1250.00']], $year['received']);

        foreach ($expected['book']['quarters'] as $quarter) {
            $this->assertSame($quarter['total'], $quarters[$quarter['quarter']]['income']);
        }

        foreach (OverviewData::TAXES as $type) {
            foreach ([1, 2, 3, 4] as $quarter) {
                $this->assertSame($expected['series'][$type->value][$quarter]['owed'], $quarters[$quarter]['taxes'][$type->value]['owed']);
                $this->assertSame($expected['series'][$type->value][$quarter]['state'], $quarters[$quarter]['taxes'][$type->value]['state']);
            }

            $owed = array_map(fn (array $quarter) => $quarter['taxes'][$type->value]['owed'], $year['quarters']);
            $this->assertSame(Decimal::money(Decimal::sum($owed)), $year['taxes'][$type->value]);
        }
    }

    /**
     * Test that the current quarter is in progress, an unpaid quarter before its deadlines is due by the earliest of
     * them, one after its ЄСВ's deadline is overdue since it, and a paid one is paid.
     *
     * @return void
     */
    public function testTellsEachQuartersStatus(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = $this->createProfile();
        $this->receive($profile, '2026-02-10', '1000.00', 'USD');
        $this->receive($profile, '2026-08-12', '1000.00', 'USD');
        $this->inProfile($profile, function () use ($profile) {
            foreach (OverviewData::TAXES as $type) {
                $owed = app(TaxReconciler::class)->forYear($profile, $type, 2026)['quarters'][0]['owed'];
                TaxPayment::factory()->create(['profile_id' => $profile->id, 'tax_type' => $type, 'amount' => $owed, 'period_quarter' => 1, 'paid_at' => '2026-04-15']);
            }
        });

        $quarters = collect($this->overviewOf($profile)['years'][0]['quarters'])->keyBy('quarter');

        $this->assertSame(QuarterStatus::InProgress, $quarters[4]['status']);
        $this->assertSame(QuarterStatus::Due, $quarters[3]['status']);
        $this->assertSame(min(array_column($quarters[3]['taxes'], 'due_at')), $quarters[3]['due_at']);
        $this->assertSame(QuarterStatus::Overdue, $quarters[2]['status']);
        $this->assertSame($quarters[2]['taxes']['social_contribution']['due_at'], $quarters[2]['due_at']);
        $this->assertSame(QuarterStatus::Paid, $quarters[1]['status']);
    }

    /**
     * Test that a receipt before the tax tracking starts its year, whose taxes aren't tracked: dashes, nothing owed.
     *
     * @return void
     */
    public function testShowsAYearBeforeTheTrackingWithoutTaxes(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = $this->createProfile();
        $this->inProfile($profile, fn () => TaxOpeningBalance::factory()->create(['profile_id' => $profile->id, 'tax_type' => TaxType::SingleTax, 'as_of' => '2026-01-01', 'amount' => '0.00']));
        $this->receive($profile, '2025-11-10', '1000.00', 'USD');

        $years = collect($this->overviewOf($profile)['years'])->keyBy('year');

        $this->assertSame([2026, 2025], $years->keys()->all());
        $this->assertSame([4], array_column($years[2025]['quarters'], 'quarter'));
        $this->assertSame(['single_tax' => null, 'military_levy' => null, 'social_contribution' => null], $years[2025]['quarters'][0]['taxes']);
        $this->assertSame(['single_tax' => null, 'military_levy' => null, 'social_contribution' => null], $years[2025]['taxes']);
        $this->assertSame(QuarterStatus::None, $years[2025]['quarters'][0]['status']);
        $this->assertSame('41000.00', $years[2025]['income']);
    }

    /**
     * Test that a closed ФОП's overview ends with the quarter of its closure.
     *
     * @return void
     */
    public function testEndsAClosedProfileAtItsClosure(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = Profile::factory()->inactive()->create();

        $overview = $this->overviewOf($profile);

        $this->assertFalse($overview['profile']['is_active']);
        $this->assertSame('2026-03-31', $overview['profile']['closed_at']);
        $this->assertSame([1], array_column($overview['years'][0]['quarters'], 'quarter'));
    }

    /**
     * Test that the read keeps none of the tax periods and ЄСВ months it ensures, nor their audit.
     *
     * @return void
     */
    public function testKeepsNothingAfterTheRead(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = $this->createProfile();
        $this->receive($profile, '2026-02-10', '1000.00', 'USD');
        $counts = fn () => collect(['tax_periods', 'esv_obligations', 'audit_logs'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
        $session = $this->terminalSession($this->userOf($profile->organization));
        $before = $counts();

        $this->overviewOf($profile, $session);

        $this->assertSame($before, $counts());
    }

    /**
     * Read the ФОП's overview as its owner, through the session given or a new one.
     *
     * @param Profile $profile
     * @param TerminalSession|null $session
     *
     * @return array<string, mixed>
     */
    protected function overviewOf(Profile $profile, ?TerminalSession $session = null): array
    {
        $session ??= $this->terminalSession($this->userOf($profile->organization));

        return $session->read($profile, fn (Profile $current) => app(OverviewData::class)->make($current, CarbonImmutable::now()));
    }

    /**
     * Record a receipt of the ФОП at the factory's rate (41.0000 for a currency).
     *
     * @param Profile $profile
     * @param string $date
     * @param string $amount
     * @param string $currency
     *
     * @return Payment
     */
    protected function receive(Profile $profile, string $date, string $amount, string $currency): Payment
    {
        return $this->inProfile($profile, fn () => Payment::factory()->create([
            'profile_id' => $profile->id, 'received_at' => $date, 'amount' => $amount, 'currency' => $currency,
        ]));
    }
}
