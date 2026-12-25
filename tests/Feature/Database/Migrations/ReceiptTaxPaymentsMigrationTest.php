<?php

namespace Tests\Feature\Database\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PryTax\Models\Payment;
use PryTax\Services\Taxes\TaxPaymentRecorder;
use ReflectionMethod;
use Tests\Concerns\ActsInProfiles;
use Tests\TestCase;

/**
 * Class ReceiptTaxPaymentsMigrationTest.
 *
 * The migration, which lets a receipt's tax be topped up (design.md §8.4), also moves the tax payments, which stayed
 * in the old quarter of a receipt, whose date was corrected, to its present one.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Database\Migrations
 */
class ReceiptTaxPaymentsMigrationTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;

    /**
     * Test that a payment left in the old quarter of its receipt moves to the new one, and a month's payment stays.
     *
     * @return void
     */
    public function testMovesThePaymentsLeftInTheOldQuarterOfTheirReceipt(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        [$left, $ofMonth] = $this->inProfile($profile, function () use ($profile) {
            $receipt = Payment::factory()->create(['profile_id' => $profile->id, 'received_at' => '2026-10-05']);
            $taxes = app(TaxPaymentRecorder::class);

            return [
                $taxes->record($profile, ['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $receipt->id, 'status' => 'paid', 'paid_at' => '2026-10-12'])->id,
                $taxes->record($profile, ['tax_type' => 'social_contribution', 'allocation' => 'month', 'period_year' => 2026, 'period_month' => 8, 'amount' => '1902.34', 'status' => 'paid', 'paid_at' => '2026-10-12'])->id,
            ];
        });
        DB::table('tax_payments')->where('id', $left)->update(['period_quarter' => 3, 'period_month' => 9]);

        $migration = require database_path('migrations/2026_12_25_134243_allow_several_payments_per_receipt_tax.php');
        (new ReflectionMethod($migration, 'followReceipts'))->invoke($migration);

        $this->assertDatabaseHas('tax_payments', ['id' => $left, 'period_year' => 2026, 'period_quarter' => 4, 'period_month' => 10]);
        $this->assertDatabaseHas('tax_payments', ['id' => $ofMonth, 'period_quarter' => 3, 'period_month' => 8]);
    }
}
