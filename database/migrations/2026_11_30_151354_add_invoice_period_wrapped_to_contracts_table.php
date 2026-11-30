<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Whether the contract's invoices print their period on two lines, «Oct 1, 2026 –» above «Oct 31, 2026» (the
        // default, as before), or on one (design.md §4.1)
        Schema::table('contracts', function (Blueprint $table) {
            $table->boolean('invoice_period_wrapped')->default(true)->after('invoice_date_format');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('invoice_period_wrapped');
        });
    }
};
