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
        // How the dates of the contract's invoices are written (InvoiceDateFormat, design.md §4.1): null writes the
        // month as a word in the invoice's language, «Feb 18, 2025» or «18 лютого 2025»
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('invoice_date_format', 16)->nullable()->after('invoice_file_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('invoice_date_format');
        });
    }
};
