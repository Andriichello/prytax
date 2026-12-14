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
use PryTax\Services\Taxes\TaxPaymentRecorder;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class QuarterDataTest.
 *
 * The terminal's quarter of a ФОП (`QuarterData`): the declaration's readings, ЄСВ, what is left to pay and the
 * deadlines as `DeclarationFigures` gives them, the receipts behind it, its tax lines as the API's tax ledger gives them,
 * a quarter without income, a quarter before the tax tracking, and nothing kept after the read.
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
     * Test that the quarter's tax lines are the API's tax ledger's items, which belong to it (a receipt's ЄП and ВЗ,
     * ЄСВ's months, its payments of every status, one made in the next quarter too; not the payment of an earlier
     * quarter's tax made in it), the unpaid first; and that they add up to the ledger's summary of the quarter.
     *
     * @return void
     */
    public function testListsTheTaxLedgersLinesOfTheQuarter(): void
    {
        $this->travelTo('2026-12-05 10:00:00');
        $profile = $this->createProfile();
        $owner = $this->userOf($profile->organization);
        $early = $this->receive($profile, '2026-05-10', '500.00', 'USD');
        $first = $this->receive($profile, '2026-08-12', '1000.00', 'USD');
        $second = $this->receive($profile, '2026-09-03', '2000.00', 'EUR');
        $record = fn (array $data) => $this->inProfile($profile, fn () => app(TaxPaymentRecorder::class)->record($profile, $data));
        $record(['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $first->id, 'status' => 'paid', 'paid_at' => '2026-10-15']);
        $record(['tax_type' => 'military_levy', 'allocation' => 'payment', 'payment_id' => $first->id, 'status' => 'failed', 'paid_at' => '2026-10-15']);
        $record(['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $second->id, 'status' => 'sent', 'paid_at' => '2026-11-18']);
        $record(['tax_type' => 'social_contribution', 'allocation' => 'month', 'period_year' => 2026, 'period_month' => 8, 'amount' => '1000.00', 'status' => 'paid', 'paid_at' => '2026-09-19']);
        // ЄП of II кв. paid in III кв.: II кв.'s line
        $record(['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $early->id, 'status' => 'paid', 'paid_at' => '2026-08-01']);

        $quarter = $this->quarterOf($profile, 2026, 3);

        $this->actingAs($owner);
        $ledger = $this->getJson($this->profilePath($profile, 'taxes/2026/ledger'))->assertOk()->json('data');
        $own = collect($ledger['months'])->flatMap(fn (array $month) => $month['items'])->filter(fn (array $item) => $item['quarter'] === ['year' => 2026, 'quarter' => 3]);
        $key = fn (array $item) => json_encode([$item['kind'], $item['tax_type'], $item['tax_payment_id'], $item['receipt']['id'] ?? null, $item['period_month']]);

        $this->assertCount($own->count(), $quarter['taxes']);
        $this->assertEqualsCanonicalizing($own->map($key)->values()->all(), array_map($key, $quarter['taxes']));

        foreach ($quarter['taxes'] as $line) {
            $this->assertEquals($own->first(fn (array $item) => $key($item) === $key($line)), $line);
        }

        // The unpaid first (ЄСВ's July, what August's payment leaves, the first receipt's ВЗ, whose payment failed,
        // September, the second receipt's ВЗ), oldest first; then failed, sent and paid
        $this->assertSame(['unpaid', 'unpaid', 'unpaid', 'unpaid', 'unpaid', 'failed', 'sent', 'paid', 'paid'], array_column($quarter['taxes'], 'status'));
        $this->assertSame(['social_contribution', 'social_contribution', 'military_levy', 'social_contribution', 'military_levy'], array_column(array_slice($quarter['taxes'], 0, 5), 'tax_type'));
        $this->assertSame([7, 8, null, 9, null], array_column(array_slice($quarter['taxes'], 0, 5), 'period_month'));

        $summary = $this->getJson($this->profilePath($profile, 'taxes/2026/ledger') . '?quarter[]=3')->assertOk()->json('data.summary.rows');

        foreach ($summary as $row) {
            $lines = array_filter($quarter['taxes'], fn (array $line) => $line['tax_type'] === $row['tax_type']);
            $sum = fn (array $statuses) => number_format(array_sum(array_map(fn (array $line) => (float) $line['amount'], array_filter($lines, fn (array $line) => in_array($line['status'], $statuses, true)))), 2, '.', '');
            $this->assertSame([$row['accrued'], $row['sent'], $row['paid'], $row['failed']], [$sum(['unpaid', 'sent', 'paid']), $sum(['sent']), $sum(['paid']), $sum(['failed'])], $row['tax_type']);
        }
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
