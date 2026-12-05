<?php

namespace Tests\Feature\Console\Commands;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PryTax\Models\Payment;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class DeclarationTest.
 *
 * `prytax:declaration`: the last completed quarter by default, a period such as `2026Q1`, the declaration as plain
 * text (its readings, ЄСВ, what is left to pay, the deadlines) or as JSON, a period, which isn't a quarter, and
 * nothing while the terminal's integration is off.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class DeclarationTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * Set up the test: an installation of several organizations, on 5 October 2026.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['prytax.single_organization' => false]);
        $this->travelTo('2026-10-05 10:00:00');
    }

    /**
     * Test that without a period the last completed quarter is read, and a period names another.
     *
     * @return void
     */
    public function testReadsTheLastCompletedQuarterByDefault(): void
    {
        $profile = $this->createProfile();
        $user = $this->userOf($profile->organization);
        $this->turnTerminalOn($user);

        Artisan::call('prytax:declaration', ['--user' => $user->email, '--json' => true]);
        $default = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        Artisan::call('prytax:declaration', ['period' => '2026q1', '--user' => $user->email, '--json' => true]);
        $named = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([2026, 3], [$default['year'], $default['quarter']]);
        $this->assertSame([2026, 1], [$named['year'], $named['quarter']]);
    }

    /**
     * Test that the plain text has the readings of income, ЄП and ВЗ, ЄСВ, what is left to pay and the deadlines.
     *
     * @return void
     */
    public function testPrintsTheDeclarationAsPlainText(): void
    {
        $profile = $this->createProfile();
        $user = $this->userOf($profile->organization);
        $this->turnTerminalOn($user);
        $this->inProfile($profile, fn () => Payment::factory()->create(['profile_id' => $profile->id, 'received_at' => '2026-08-12', 'amount' => '500.00']));

        $code = Artisan::call('prytax:declaration', ['period' => '2026Q3', '--user' => $user->email, '--locale' => 'en']);
        // The amounts' groups are apart by a narrow no-break space
        $output = str_replace("\u{202F}", ' ', Artisan::output());

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Declaration for Q3 2026 · 2026-07-01 – 2026-09-30 · not filed', $output);
        $this->assertMatchesRegularExpression('/^Income\s+20 500\.00\s+0\.00\s+20 500\.00$/m', $output);
        $this->assertMatchesRegularExpression('/^ЄП 5%\s+1 025\.00\s+0\.00\s+1 025\.00$/mu', $output);
        $this->assertMatchesRegularExpression('/^ВЗ 1%\s+205\.00\s+0\.00\s+205\.00$/mu', $output);
        $this->assertMatchesRegularExpression('/^ЄСВ: [\d ]+\.\d\d this quarter/mu', $output);
        $this->assertMatchesRegularExpression('/^Left to pay: [\d ]+\.\d\d \(ЄП 1 025\.00 · ВЗ 205\.00 · ЄСВ /mu', $output);
        $this->assertMatchesRegularExpression('/^Due: declaration by 2026-11-\d\d, ЄП and ВЗ by 2026-11-\d\d, ЄСВ by 2026-10-\d\d$/mu', $output);
        $this->assertStringContainsString('Received: 500.00 USD', $output);
    }

    /**
     * Test that a period, which isn't a quarter, is refused with how to give one.
     *
     * @return void
     */
    public function testRefusesAPeriodWhichIsntAQuarter(): void
    {
        $profile = $this->createProfile();
        $user = $this->userOf($profile->organization);
        $this->turnTerminalOn($user);

        foreach (['2026Q5', '2026-07', '1999Q1'] as $period) {
            $this->assertSame(1, Artisan::call('prytax:declaration', ['period' => $period, '--user' => $user->email, '--locale' => 'en']));
            $this->assertStringContainsString('give it as 2026Q3', Artisan::output());
        }
    }

    /**
     * Test that the declaration isn't read while the terminal's integration is off, and the run is recorded once
     * it's on.
     *
     * @return void
     */
    public function testRefusesWhileTheTerminalIsOff(): void
    {
        $profile = $this->createProfile();
        $user = $this->userOf($profile->organization);

        $this->assertSame(1, Artisan::call('prytax:declaration', ['--user' => $user->email, '--locale' => 'en']));
        $this->assertStringContainsString('The terminal is turned off', Artisan::output());

        $integration = $this->turnTerminalOn($user);

        $this->assertSame(0, Artisan::call('prytax:declaration', ['--json' => true]));
        $this->assertSame('prytax:declaration', $integration->fresh()->last_tool);
    }
}
