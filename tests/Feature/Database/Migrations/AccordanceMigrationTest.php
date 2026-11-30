<?php

namespace Tests\Feature\Database\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsInProfiles;
use Tests\TestCase;

/**
 * Class AccordanceMigrationTest.
 *
 * The rewording of the contracts' item description templates (2026-11-30): «in accordance to the» becomes «in
 * accordance with the», the rest of a template stays, and a template without it, or none, is left alone.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Database\Migrations
 */
class AccordanceMigrationTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;

    /**
     * Test that the phrase is reworded in the templates, which have it, and only in them.
     *
     * @return void
     */
    public function testRewordsTheContractsTemplatesInAccordanceWithThe(): void
    {
        $profile = $this->createProfile();
        [, $old] = $this->createClientWithContract($profile);
        [, $own] = $this->createClientWithContract($profile);
        [, $none] = $this->createClientWithContract($profile);
        DB::table('contracts')->where('id', $old->id)->update(['description_template' => 'IT services in accordance to the {name} {number} dated {started_at:F j, Y}']);
        DB::table('contracts')->where('id', $own->id)->update(['description_template' => 'Consulting under the {name}']);
        DB::table('contracts')->where('id', $none->id)->update(['description_template' => null]);

        $migration = require database_path('migrations/2026_11_30_134534_reword_accordance_in_contract_description_templates.php');
        $migration->up();

        $this->assertSame('IT services in accordance with the {name} {number} dated {started_at:F j, Y}', $this->templateOf($old->id));
        $this->assertSame('Consulting under the {name}', $this->templateOf($own->id));
        $this->assertNull($this->templateOf($none->id));
    }

    /**
     * Read the contract's stored template.
     *
     * @param int $id
     *
     * @return string|null
     */
    private function templateOf(int $id): ?string
    {
        return DB::table('contracts')->where('id', $id)->value('description_template');
    }
}
