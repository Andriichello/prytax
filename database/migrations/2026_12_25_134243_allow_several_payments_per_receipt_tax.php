<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // A receipt, corrected after its ЄП or ВЗ was paid, is topped up with a second payment (design.md §8.4), so
        // TaxPaymentRecorder refuses one only when nothing is left to pay. The generated column stays, as a dropped
        // column would need a new format of the backups
        Schema::table('tax_payments', function (Blueprint $table) {
            $table->dropUnique(['receipt_tax_key']);
        });

        $this->followReceipts();
    }

    /**
     * Reverse the migrations. It fails while a receipt has two payments of a tax, which didn't fail.
     */
    public function down(): void
    {
        Schema::table('tax_payments', function (Blueprint $table) {
            $table->unique('receipt_tax_key');
        });
    }

    /**
     * Move the payments of the receipts, whose date had moved to another month before the payments followed it.
     */
    protected function followReceipts(): void
    {
        DB::table('tax_payments')
            ->join('payments', 'payments.id', '=', 'tax_payments.payment_id')
            ->where('tax_payments.allocation', 'payment')
            ->where(fn ($query) => $query
                ->whereColumn('tax_payments.period_year', '!=', 'payments.period_year')
                ->orWhereColumn('tax_payments.period_month', '!=', 'payments.period_month'))
            ->get(['tax_payments.id', 'payments.period_year', 'payments.period_quarter', 'payments.period_month'])
            ->each(fn (object $row) => DB::table('tax_payments')->where('id', $row->id)->update([
                'period_year' => $row->period_year,
                'period_quarter' => $row->period_quarter,
                'period_month' => $row->period_month,
            ]));
    }
};
