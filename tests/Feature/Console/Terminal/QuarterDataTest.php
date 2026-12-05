<?php

namespace Tests\Feature\Console\Terminal;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PryTax\Console\Terminal\QuarterData;
use PryTax\Console\Terminal\QuarterStatus;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Services\Reports\DeclarationFigures;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class QuarterDataTest.
 *
 * The terminal's quarter of a ФОП (`QuarterData`): the declaration's readings, ЄСВ, what is left to pay and the
 * deadlines as `DeclarationFigures` gives them, the receipts behind it, a quarter without income, a quarter before the
 * tax tracking, and nothing kept after the read.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class QuarterDataTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * Test that the declaration's figures are the service's, the income's readings add up, and the receipts are
     * listed with their currency, rate, UAH and client.
     *
     * @return void
     */
    public function testTakesTheDeclarationsFiguresAndListsTheReceipts(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = $this->createProfile();
        $this->receive($profile, '2026-02-10', '1000.00', 'USD');
        $receipt = $this->receive($profile, '2026-08-12', '500.00', 'EUR');
        $counts = fn () => collect(['tax_periods', 'esv_obligations', 'audit_logs'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
        $session = $this->terminalSession($this->userOf($profile->organization));
        $before = $counts();

        $quarter = $this->quarterOf($profile, 2026, 3, $session);

        $this->assertSame($before, $counts());

        $figures = $this->inProfile($profile, fn () => app(DeclarationFigures::class)->forQuarter($profile, 2026, 3));
        $this->inProfile($profile, fn () => $receipt->load('invoice.client'));
        $this->assertSame(['ytd' => '61500.00', 'previous' => '41000.00', 'quarter' => '20500.00'], $quarter['declaration']['income']);
        $this->assertSame($figures['income_ytd'], $quarter['declaration']['income']['ytd']);
        $this->assertSame(
            ['rate' => $figures['single_tax']['rate'], 'ytd' => $figures['single_tax']['ytd'], 'previous' => $figures['single_tax']['previously_declared'], 'quarter' => $figures['single_tax']['to_pay']],
            $quarter['declaration']['single_tax'],
        );
        $this->assertSame($figures['military_levy']['to_pay'], $quarter['declaration']['military_levy']['quarter']);
        $this->assertSame($figures['esv']['owed'], $quarter['esv']['quarter']);
        $this->assertSame($figures['income_cap'], $quarter['income_cap']);
        $this->assertSame($figures['remaining'], $quarter['remaining']);
        $this->assertSame(['declaration' => $figures['period']['declaration_due_at'], 'taxes' => $figures['period']['tax_due_at'], 'esv' => $figures['period']['esv_due_at']], $quarter['due']);
        $this->assertSame(QuarterStatus::Due, $quarter['status']);
        $this->assertSame([['currency' => 'EUR', 'amount' => '500.00']], $quarter['received']);
        $this->assertSame([[
            'kind' => 'receipt',
            'date' => '2026-08-12',
            'amount' => '500.00',
            'currency' => 'EUR',
            'nbu_rate' => $receipt->nbu_rate,
            'uah_amount' => '20500.00',
            'client' => $receipt->invoice->client->name,
            'invoice_number' => $receipt->invoice->number,
            'description' => $receipt->description,
        ]], $quarter['receipts']);
    }

    /**
     * Test that a quarter without income lists no receipt, and still owes its ЄСВ.
     *
     * @return void
     */
    public function testShowsAQuarterWithoutIncome(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = $this->createProfile();

        $quarter = $this->quarterOf($profile, 2026, 2);

        $this->assertSame('0.00', $quarter['declaration']['income']['quarter']);
        $this->assertSame('0.00', $quarter['declaration']['single_tax']['quarter']);
        $this->assertSame([], $quarter['receipts']);
        $this->assertSame([], $quarter['received']);
        $this->assertSame($quarter['remaining']['social_contribution']['to_pay'], $quarter['to_pay']);
        $this->assertSame(QuarterStatus::Overdue, $quarter['status']);
    }

    /**
     * Test that a quarter before the tax tracking says so, and owes nothing by its status.
     *
     * @return void
     */
    public function testTellsAQuarterBeforeTheTracking(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $profile = $this->createProfile();

        $quarter = $this->quarterOf($profile, 2025, 4);

        $this->assertFalse($quarter['is_tracked']);
        $this->assertTrue($quarter['is_annual']);
        $this->assertSame(QuarterStatus::None, $quarter['status']);
    }

    /**
     * Read the ФОП's quarter as its owner, through the session given or a new one.
     *
     * @param Profile $profile
     * @param int $year
     * @param int $quarter
     * @param TerminalSession|null $session
     *
     * @return array<string, mixed>
     */
    protected function quarterOf(Profile $profile, int $year, int $quarter, ?TerminalSession $session = null): array
    {
        $session ??= $this->terminalSession($this->userOf($profile->organization));

        return $session->read($profile, fn (Profile $current) => app(QuarterData::class)->make($current, $year, $quarter, CarbonImmutable::now()));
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
