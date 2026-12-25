<?php

namespace Tests\Feature\Services\Taxes;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PryTax\Enums\TaxType;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Services\Taxes\TaxLedger;
use PryTax\Services\Taxes\TaxLiabilityCalculator;
use PryTax\Services\Taxes\TaxPaymentRecorder;
use Tests\Concerns\ActsInProfiles;
use Tests\TestCase;

/**
 * Class TaxLedgerTest.
 *
 * Податки as one ledger (design.md §8.5): a receipt owes its ЄП and ВЗ until a payment, which didn't fail, pays them;
 * every month of a started quarter owes its ЄСВ; the summary counts each item in the quarter of its tax, while the
 * list places it in its month, with the unpaid ones on top, then failed, sent and paid; failed payments count
 * nowhere, and the filters narrow the summary and the list alike.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Services\Taxes
 */
class TaxLedgerTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;

    /**
     * Create a receipt of 1 000 USD at 41.0000 on the date, whose ЄП is 2 050.00 and ВЗ 410.00.
     *
     * @param Profile $profile
     * @param string $date
     *
     * @return Payment
     */
    private function receipt(Profile $profile, string $date): Payment
    {
        return $this->inProfile($profile, fn () => Payment::factory()->create([
            'profile_id' => $profile->id, 'received_at' => $date, 'received_to_account_id' => $this->createAccount($profile)->id,
        ]));
    }

    /**
     * Record a tax payment of the profile.
     *
     * @param Profile $profile
     * @param array<string, mixed> $data
     *
     * @return void
     */
    private function pay(Profile $profile, array $data): void
    {
        $this->inProfile($profile, fn () => app(TaxPaymentRecorder::class)->record($profile, $data));
    }

    /**
     * Get the ledger of the profile's period.
     *
     * @param Profile $profile
     * @param array<int, int> $quarters
     * @param array<int, TaxType> $types
     * @param array<int, string> $statuses
     *
     * @return array<string, mixed>
     */
    private function ledger(Profile $profile, array $quarters, array $types = [], array $statuses = []): array
    {
        return $this->inProfile($profile, fn () => app(TaxLedger::class)->forPeriod($profile, 2026, $quarters, $types, $statuses));
    }

    /**
     * Get a tax's row of the summary, without its deadline.
     *
     * @param array<string, mixed> $ledger
     * @param string $type
     *
     * @return array<string, string>|null
     */
    private function row(array $ledger, string $type): ?array
    {
        $row = collect($ledger['summary']['rows'])->firstWhere('tax_type', $type);

        return $row === null ? null : array_intersect_key($row, array_flip(['accrued', 'sent', 'paid', 'failed']));
    }

    /**
     * Test that the summary counts a payment in the quarter of its tax, while the list places it in the month it was
     * paid: September's ЄСВ paid on 19.10 counts in III кв. and is listed in October.
     *
     * @return void
     */
    public function testCountsAPaymentInTheQuarterOfItsTaxAndListsItInTheMonthItWasPaid(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $this->pay($profile, ['tax_type' => 'social_contribution', 'allocation' => 'month', 'period_year' => 2026, 'period_month' => 9, 'amount' => '1902.34', 'status' => 'paid', 'paid_at' => '2026-10-19']);

        $fourth = $this->ledger($profile, [4]);
        $third = $this->ledger($profile, [3]);

        $this->assertSame(['accrued' => '5707.02', 'sent' => '0.00', 'paid' => '0.00', 'failed' => '0.00'], $this->row($fourth, 'social_contribution'));
        $this->assertSame(['accrued' => '5707.02', 'sent' => '0.00', 'paid' => '1902.34', 'failed' => '0.00'], $this->row($third, 'social_contribution'));

        $october = collect($fourth['months'])->firstWhere('month', '2026-10');
        $this->assertSame(['3804.68', '1902.34'], [$october['accrued'], $october['paid']]);
        $this->assertSame(['unpaid', 'paid'], array_column($october['items'], 'status'));
        $this->assertNull(collect($third['months'])->firstWhere('month', '2026-10'));
    }

    /**
     * Test that every month of a started quarter owes its ЄСВ, the months ahead included, newest first, and a quarter,
     * which hasn't started, owes nothing yet.
     *
     * @return void
     */
    public function testListsEveryMonthOfAStartedQuarter(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();

        $months = $this->ledger($profile, [4])['months'];

        $this->assertSame(['2026-12', '2026-11', '2026-10'], array_column($months, 'month'));
        $this->assertSame(
            [['social_contribution', '1902.34', 'unpaid', 12]],
            array_map(fn (array $item) => [$item['tax_type'], $item['amount'], $item['status'], $item['period_month']], $months[0]['items'])
        );
        $this->assertSame('2027-01-19', $months[0]['items'][0]['due_at']);
        $this->assertSame([], $this->inProfile($profile, fn () => app(TaxLedger::class)->forPeriod($profile, 2027, [1]))['months']);
    }

    /**
     * Test that a month lists the unpaid items first (ЄСВ, then the receipts' taxes, newest first), then the failed,
     * sent and paid payments, and sums them without the failed one.
     *
     * @return void
     */
    public function testOrdersAMonthFromUnpaidToPaid(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $earlier = $this->receipt($profile, '2026-10-05');
        $later = $this->receipt($profile, '2026-10-06');
        $this->pay($profile, ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $earlier->id, 'status' => 'failed', 'paid_at' => '2026-10-08']);
        $this->pay($profile, ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $earlier->id, 'status' => 'sent', 'paid_at' => '2026-10-12']);
        $this->pay($profile, ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $later->id, 'status' => 'paid', 'paid_at' => '2026-10-15']);

        $october = collect($this->ledger($profile, [4])['months'])->firstWhere('month', '2026-10');

        $this->assertSame([
            ['social_contribution', 'unpaid', null],
            ['military_levy', 'unpaid', $later->id],
            ['military_levy', 'unpaid', $earlier->id],
            ['single_tax', 'failed', $earlier->id],
            ['single_tax', 'sent', $earlier->id],
            ['single_tax', 'paid', $later->id],
        ], array_map(fn (array $item) => [$item['tax_type'], $item['status'], $item['receipt']['id'] ?? null], $october['items']));
        $this->assertSame(['6822.34', '2050.00', '2050.00'], [$october['accrued'], $october['sent'], $october['paid']]);
    }

    /**
     * Test that the summary sums the selected statuses only, reports the failed payments apart, leaves out a tax
     * with nothing in the period, and dates each tax by the earliest deadline it still owes.
     *
     * @return void
     */
    public function testSumsTheSelectedStatusesAndReportsTheFailedOnesApart(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $receipt = $this->receipt($profile, '2026-10-05');
        $this->pay($profile, ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $receipt->id, 'status' => 'failed', 'paid_at' => '2026-10-08']);
        $this->pay($profile, ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $receipt->id, 'status' => 'sent', 'paid_at' => '2026-10-12']);
        $this->pay($profile, ['tax_type' => 'military_levy', 'allocation' => 'payment', 'payment_id' => $receipt->id, 'status' => 'paid', 'paid_at' => '2026-10-12']);

        $all = $this->ledger($profile, [4]);
        $failedAndSent = $this->ledger($profile, [4], [], ['failed', 'sent']);

        $this->assertSame(['accrued' => '2050.00', 'sent' => '2050.00', 'paid' => '0.00', 'failed' => '2050.00'], $this->row($all, 'single_tax'));
        $this->assertSame(['accrued' => '410.00', 'sent' => '0.00', 'paid' => '410.00', 'failed' => '0.00'], $this->row($all, 'military_levy'));
        $this->assertSame(['accrued' => '8167.02', 'sent' => '2050.00', 'paid' => '410.00'], $all['summary']['total']);
        $this->assertSame(['2027-02-19', null], collect($all['summary']['rows'])->whereIn('tax_type', ['single_tax', 'military_levy'])->pluck('due_at')->all());

        $this->assertSame(['single_tax'], array_column($failedAndSent['summary']['rows'], 'tax_type'));
        $this->assertSame(['failed', 'sent'], array_column($failedAndSent['months'][0]['items'], 'status'));
    }

    /**
     * Test that the tax filter narrows the summary and the list to the chosen taxes.
     *
     * @return void
     */
    public function testNarrowsTheLedgerToTheChosenTaxes(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $this->receipt($profile, '2026-10-05');

        $ledger = $this->ledger($profile, [4], [TaxType::MilitaryLevy]);

        $this->assertSame(['military_levy'], array_column($ledger['summary']['rows'], 'tax_type'));
        $this->assertSame(['2026-10'], array_column($ledger['months'], 'month'));
        $this->assertSame(['military_levy'], array_column($ledger['months'][0]['items'], 'tax_type'));
    }

    /**
     * Get the ledger's items of a tax, as pairs of the status and the amount with the surplus, from every month.
     *
     * @param array<string, mixed> $ledger
     * @param string $type
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    private function items(array $ledger, string $type): array
    {
        return collect($ledger['months'])->pluck('items')->flatten(1)->where('tax_type', $type)
            ->map(fn (array $item) => [$item['status'], $item['amount'], $item['surplus']])->values()->all();
    }

    /**
     * Test that a receipt corrected upwards after its ЄП was paid owes the difference as a top-up, whose payment
     * closes it, so what is accrued is the receipt's own ЄП throughout.
     *
     * @return void
     */
    public function testOwesATopUpOnceAPaidReceiptIsCorrectedUpwards(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $receipt = $this->receipt($profile, '2026-10-05');
        $payment = ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $receipt->id, 'status' => 'paid'];
        $this->pay($profile, [...$payment, 'paid_at' => '2026-10-12']);
        $this->inProfile($profile, fn () => $receipt->forceFill(['single_tax_uah' => '2600.00'])->save());

        $corrected = $this->ledger($profile, [4]);
        $this->pay($profile, [...$payment, 'paid_at' => '2026-10-19']);
        $toppedUp = $this->ledger($profile, [4]);

        $this->assertSame([['unpaid', '550.00', '0.00'], ['paid', '2050.00', '0.00']], $this->items($corrected, 'single_tax'));
        $this->assertTrue(collect($corrected['months'][2]['items'])->firstWhere('tax_type', 'single_tax')['top_up']);
        $this->assertSame(['accrued' => '2600.00', 'sent' => '0.00', 'paid' => '2050.00', 'failed' => '0.00'], $this->row($corrected, 'single_tax'));
        $this->assertSame([['paid', '550.00', '0.00'], ['paid', '2050.00', '0.00']], $this->items($toppedUp, 'single_tax'));
        $this->assertSame(['accrued' => '2600.00', 'sent' => '0.00', 'paid' => '2600.00', 'failed' => '0.00'], $this->row($toppedUp, 'single_tax'));
    }

    /**
     * Test that a receipt corrected downwards after its ЄП was paid shows the rest of the payment as a surplus, which
     * isn't accrued and doesn't pay another receipt.
     *
     * @return void
     */
    public function testCountsWhatIsPaidBeyondACorrectedReceiptAsASurplus(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $receipt = $this->receipt($profile, '2026-10-05');
        $this->receipt($profile, '2026-10-06');
        $this->pay($profile, ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $receipt->id, 'status' => 'paid', 'paid_at' => '2026-10-12']);
        $this->inProfile($profile, fn () => $receipt->forceFill(['single_tax_uah' => '2000.00'])->save());

        $ledger = $this->ledger($profile, [4]);

        $this->assertSame([['unpaid', '2050.00', '0.00'], ['paid', '2050.00', '50.00']], $this->items($ledger, 'single_tax'));
        $this->assertSame(['accrued' => '4050.00', 'sent' => '0.00', 'paid' => '2050.00', 'failed' => '0.00'], $this->row($ledger, 'single_tax'));
    }

    /**
     * Test that ЄСВ paid above the month's minimum in two payments accrues the minimum, and the rest is the surplus of
     * the later payment.
     *
     * @return void
     */
    public function testAccruesTheMinimumOfAMonthOfEsvPaidAboveIt(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $esv = ['tax_type' => 'social_contribution', 'allocation' => 'month', 'period_year' => 2026, 'period_month' => 10, 'status' => 'paid'];
        $this->pay($profile, [...$esv, 'amount' => '1500.00', 'paid_at' => '2026-10-19']);
        $this->pay($profile, [...$esv, 'amount' => '1000.00', 'paid_at' => '2026-10-12']);

        $ledger = $this->ledger($profile, [4], [TaxType::SocialContribution], ['paid']);

        $this->assertSame([['paid', '1500.00', '597.66'], ['paid', '1000.00', '0.00']], $this->items($ledger, 'social_contribution'));
        $this->assertSame('5707.02', $this->row($this->ledger($profile, [4]), 'social_contribution')['accrued']);
    }

    /**
     * Test that a quarter with income above the cap owes the 10 % its receipts don't have as a row of its own, so the
     * accrued ЄП is the quarter's owed one, until a payment of the quarter pays it.
     *
     * @return void
     */
    public function testOwesTheTaxAboveTheIncomeCapInTheQuarterItIsExceeded(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $account = $this->createAccount($profile, ['currency' => 'UAH']);

        foreach (['2026-05-10' => '10000000.00', '2026-10-05' => '191049.00'] as $date => $amount) {
            $this->inProfile($profile, fn () => Payment::factory()->create([
                'profile_id' => $profile->id, 'currency' => 'UAH', 'amount' => $amount, 'received_at' => $date, 'received_to_account_id' => $account->id,
            ]));
        }

        $fourth = $this->ledger($profile, [4], [TaxType::SingleTax]);
        $december = $fourth['months'][0];
        $owed = $this->inProfile($profile, fn () => app(TaxLiabilityCalculator::class)->forQuarter($profile, 2026, 4))['single_tax']['owed'];

        $this->assertSame(['2026-12', '10000.00', true, null], [$december['month'], $december['items'][0]['amount'], $december['items'][0]['over_cap'], $december['items'][0]['receipt']]);
        $this->assertSame(['19552.45', '19552.45'], [$owed, $this->row($fourth, 'single_tax')['accrued']]);
        $this->assertSame('500000.00', $this->row($this->ledger($profile, [2]), 'single_tax')['accrued']);

        $this->pay($profile, ['tax_type' => 'single_tax', 'allocation' => 'quarter', 'period_year' => 2026, 'period_quarter' => 4, 'status' => 'paid', 'paid_at' => '2026-10-19']);

        $paid = $this->ledger($profile, [4], [TaxType::SingleTax]);
        $this->assertSame([['unpaid', '9552.45', '0.00'], ['paid', '10000.00', '0.00']], $this->items($paid, 'single_tax'));
        $this->assertSame(['accrued' => '19552.45', 'sent' => '0.00', 'paid' => '10000.00', 'failed' => '0.00'], $this->row($paid, 'single_tax'));
    }
}
