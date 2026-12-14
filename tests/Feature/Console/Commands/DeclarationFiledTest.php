<?php

namespace Tests\Feature\Console\Commands;

use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Commands\DeclarationFiled;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Enums\DeclarationStatus;
use PryTax\Models\Profile;
use PryTax\Models\TaxPeriod;
use PryTax\Services\Taxes\DeadlineScheduler;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class DeclarationFiledTest.
 *
 * `prytax:declaration:filed`: without a terminal and without `--yes` it says what changes (the quarter locks) and
 * writes nothing; with it the quarter's declaration is submitted on the date, locked, as the API's PATCH stores it,
 * after which `prytax:declaration` reads it so; a quarter not over yet and a submitted declaration (which `--clear`
 * can't take back) are refused saying why; `--clear` takes a «filled in» mark back to none; changes not allowed are
 * refused.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class DeclarationFiledTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * The ФОП.
     *
     * @var Profile
     */
    private Profile $profile;

    /**
     * Its owner, whom the terminal acts as.
     *
     * @var User
     */
    private User $owner;

    /**
     * Set up the test: on 5 December 2026, in Ukrainian, a ФОП, the terminal on with changes allowed.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-05 10:00:00');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $this->owner = $this->userOf($this->profile->organization);
        $this->owner->forceFill(['locale' => 'uk'])->save();
        $this->turnTerminalOn($this->owner, writes: true);
    }

    /**
     * Test that without `--yes` it says what changes and writes nothing; that with it the declaration is submitted on
     * the date and the quarter locked, as the API's PATCH stores it; and that `prytax:declaration` then reads it so.
     *
     * @return void
     */
    public function testMarksTheDeclarationSubmittedAsTheApiDoes(): void
    {
        $this->assertSame(1, Artisan::call('prytax:declaration:filed', ['period' => '2026Q3', '--no-interaction' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('Декларація за III кв. 2026: не подана → подана 05.12.2026. Квартал закриється', $output);
        $this->assertStringContainsString('Позначку потім не зняти.', $output);
        $this->assertStringContainsString(trans('terminal.errors.needs_yes', [], 'uk'), $output);
        $this->assertSame(0, TaxPeriod::query()->withoutGlobalScopes()->whereNotNull('locked_at')->count());

        $period = $this->inProfile($this->profile, fn () => app(DeadlineScheduler::class)->ensure($this->profile, 2026, 3));
        DB::beginTransaction();
        $this->actingAs($this->owner);
        $this->patchJson($this->profilePath($this->profile, "tax-periods/{$period->id}"), ['declaration_status' => 'submitted', 'declaration_submitted_at' => '2026-12-01'])->assertOk();
        $web = (array) DB::table('tax_periods')->find($period->id);
        DB::rollBack();

        $code = Artisan::call('prytax:declaration:filed', ['period' => '2026Q3', '--date' => '2026-12-01', '--yes' => true, '--no-interaction' => true]);

        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Декларацію за III кв. 2026 подано 01.12.2026.', $output);
        $this->assertEquals(collect($web)->except(['updated_at'])->all(), collect((array) DB::table('tax_periods')->find($period->id))->except(['updated_at'])->all());

        Artisan::call('prytax:declaration', ['period' => '2026Q3', '--json' => true]);
        $declaration = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['declaration'];
        $this->assertSame(['submitted', true], [$declaration['status'], $declaration['is_locked']]);
    }

    /**
     * Test that a quarter not over yet, and a submitted declaration (to file again or to clear), are refused saying
     * why; that `--clear` takes a «filled in» mark back to none; and that changes not allowed are refused.
     *
     * @return void
     */
    public function testRefusesWhatTheApiDoesntAllowAndClearsAFilledMark(): void
    {
        $refused = function (array $options, string $message) {
            $this->assertSame(1, Artisan::call('prytax:declaration:filed', ['--yes' => true, '--no-interaction' => true, ...$options]));
            $this->assertStringContainsString($message, Artisan::output());
        };

        $refused(['period' => '2026Q4'], 'Декларацію за IV кв. 2026 подають після завершення кварталу.');
        $refused(['period' => '2026Q3', '--date' => '2026-12-06'], '«2026-12-06» — пізніше за сьогодні, 05.12.2026');

        $period = $this->inProfile($this->profile, fn () => app(DeadlineScheduler::class)->ensure($this->profile, 2026, 3));
        $period->forceFill(['declaration_status' => DeclarationStatus::Submitted, 'locked_at' => now()])->save();
        $refused(['period' => '2026Q3'], 'API змінює подану декларацію лише на прийняту або відхилену');
        $refused(['period' => '2026Q3', '--clear' => true], 'Декларація за III кв. 2026 подана: API змінює');

        $period->forceFill(['declaration_status' => DeclarationStatus::Filled, 'locked_at' => null])->save();
        $this->assertSame(0, Artisan::call('prytax:declaration:filed', ['period' => '2026Q3', '--clear' => true, '--yes' => true, '--no-interaction' => true]));
        $this->assertStringContainsString('Позначку «заповнена» знято', Artisan::output());
        $this->assertSame(DeclarationStatus::None, $period->refresh()->declaration_status);
        $this->assertSame(0, Artisan::call('prytax:declaration:filed', ['period' => '2026Q3', '--clear' => true, '--yes' => true, '--no-interaction' => true]));
        $this->assertStringContainsString('знімати нічого', Artisan::output());

        DB::table('integrations')->update(['writes_enabled_at' => null]);
        $refused(['period' => '2026Q3'], trans('terminal.errors.read_only', [], 'uk'));
        $this->assertSame(DeclarationStatus::None, $period->refresh()->declaration_status);
    }

    /**
     * Test that on a terminal the submission, which can't be taken back, is asked with «no» as the default (Enter
     * leaves it), while clearing a «filled in» mark keeps «yes».
     *
     * @return void
     */
    public function testAsksTheSubmissionWithNoAsTheDefault(): void
    {
        App::setLocale('uk');
        Prompt::fake([Key::ENTER]);
        $this->assertFalse(FormPrompts::run(fn () => DeclarationFiled::confirmPrompt(false)->prompt()));

        Prompt::fake([Key::ENTER]);
        $this->assertTrue(FormPrompts::run(fn () => DeclarationFiled::confirmPrompt(true)->prompt()));
    }
}
