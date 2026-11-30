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
        // The template of the name of the contract's invoices' PDFs, such as "{surname}_{name}_Invoice_{year}_{month}"
        // (design.md §4.1); null names them by their number
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('invoice_file_name', 150)->nullable()->after('description_template');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('invoice_file_name');
        });
    }
};
