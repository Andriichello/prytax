<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The contracts' templates of the item description read «in accordance with the», not «in accordance to the»
        // (the owner, 2026-11-30); items already on invoices keep the text they were given
        DB::table('contracts')
            ->where('description_template', 'like', '%in accordance to the%')
            ->update(['description_template' => DB::raw("REPLACE(description_template, 'in accordance to the', 'in accordance with the')")]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Nothing to reverse: a template, which was reworded, can't be told from one typed with «with» to begin with
    }
};
