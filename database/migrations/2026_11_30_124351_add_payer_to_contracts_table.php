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
        // The company, which pays the contract's invoices instead of the client (design.md §4.1): with a name, its
        // invoices are billed to it, with these details, not the client's; without one, to the client
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('payer_name')->nullable()->after('description_template');
            $table->string('payer_name_uk')->nullable()->after('payer_name');
            $table->char('payer_country', 2)->nullable()->after('payer_name_uk');
            $table->string('payer_vat_number', 32)->nullable()->after('payer_country');
            $table->json('payer_address')->nullable()->after('payer_vat_number');
            $table->string('payer_tax_id', 64)->nullable()->after('payer_address');
            $table->string('payer_email')->nullable()->after('payer_tax_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn([
                'payer_name',
                'payer_name_uk',
                'payer_country',
                'payer_vat_number',
                'payer_address',
                'payer_tax_id',
                'payer_email',
            ]);
        });
    }
};
