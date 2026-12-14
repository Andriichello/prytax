<?php

namespace Tests\Feature\Console\Commands;

use Carbon\CarbonImmutable;
use Core\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PryTax\Console\Commands\Terminal;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalTest.
 *
 * `prytax:terminal` off a terminal: the overview as JSON on one line and as a plain aligned table in the user's
 * language (or `--locale`), without escape codes; only through its integration, as its user, the run recorded; the
 * ФОП it reads, the places `--open` names, and the errors, which name them and the option to give.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class TerminalTest extends TestCase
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
     * Test that `--json` prints the overview on one line.
     *
     * @return void
     */
    public function testPrintsTheOverviewAsJson(): void
    {
        $profile = $this->createProfile();
        $user = $this->userOf($profile->organization);
        $this->turnTerminalOn($user);
        $this->receive($profile, '2026-08-12', '500.00');

        $code = Artisan::call('prytax:terminal', ['--user' => $user->email, '--json' => true, '--no-interaction' => true]);
        $output = Artisan::output();
        $overview = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $code);
        $this->assertSame(1, substr_count(trim($output), "\n") + 1);
        $this->assertSame($profile->id, $overview['profile']['id']);
        $this->assertSame([4, 3, 2, 1], array_column($overview['years'][0]['quarters'], 'quarter'));
        $this->assertSame('20500.00', $overview['years'][0]['quarters'][1]['income']);
    }

    /**
     * Test that the table names the ФОП and each quarter with its income and status, in the user's language or the
     * one asked for, without escape codes.
     *
     * @return void
     */
    public function testPrintsTheOverviewAsAPlainTable(): void
    {
        $profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $user = $this->userOf($profile->organization);
        $this->turnTerminalOn($user);
        $user->forceFill(['locale' => 'uk'])->save();
        $this->receive($profile, '2026-08-12', '500.00');

        Artisan::call('prytax:terminal', ['--user' => $user->email, '--no-interaction' => true]);
        $ukrainian = $this->spaced(Artisan::output());
        Artisan::call('prytax:terminal', ['--user' => $user->email, '--locale' => 'en', '--no-interaction' => true]);
        $english = $this->spaced(Artisan::output());

        $this->assertStringStartsWith('PryTax · Коваленко О. П. · ФОП 3 група', $ukrainian);
        $this->assertMatchesRegularExpression('/^  III кв\.\s+20 500\.00\s.*сплатити до /mu', $ukrainian);
        $this->assertMatchesRegularExpression('/^  IV кв\.\s.*триває$/mu', $ukrainian);
        $this->assertStringContainsString('ФОП, group 3', $english);
        $this->assertMatchesRegularExpression('/^  Q3\s+20 500\.00\s.*due /mu', $english);
        $this->assertStringNotContainsString("\e", $ukrainian . $english);
    }

    /**
     * Test that the terminal refuses while its integration is off, saying where an owner turns it on; that it then
     * acts as the integration's user without `--user`, recording the run; and that naming anyone else is refused
     * with whom it acts as.
     *
     * @return void
     */
    public function testActsOnlyThroughItsIntegration(): void
    {
        $this->travelTo('2026-10-05 10:15:00');
        $organization = Organization::factory()->create();
        $this->createProfile($organization);
        $owner = $this->userOf($organization);
        $accountant = $this->userOf($organization, 'accountant');

        $this->assertSame(1, Artisan::call('prytax:terminal', ['--no-interaction' => true, '--locale' => 'en']));
        $this->assertStringContainsString('Settings → Integrations', Artisan::output());

        $integration = $this->turnTerminalOn($owner);

        $this->assertSame(1, Artisan::call('prytax:terminal', ['--user' => $accountant->email, '--no-interaction' => true, '--locale' => 'en']));
        $this->assertStringContainsString("acts as $owner->email", Artisan::output());
        $this->assertSame(0, Artisan::call('prytax:terminal', ['--json' => true, '--no-interaction' => true]));
        $this->assertSame('prytax:terminal', $integration->fresh()->last_tool);
        $this->assertSame('2026-10-05 10:15:00', $integration->fresh()->last_used_at->format('Y-m-d H:i:s'));
    }

    /**
     * Test that several ФОП without `--profile` are refused with the list, and one is named by part of its name.
     *
     * @return void
     */
    public function testNamesTheProfile(): void
    {
        $organization = Organization::factory()->create();
        $olena = $this->createProfile($organization, ['full_name' => 'Коваленко Олена Петрівна']);
        $this->createProfile($organization, ['full_name' => 'Бондар Ірина Вікторівна']);
        $user = $this->userOf($organization);
        $this->turnTerminalOn($user);

        $code = Artisan::call('prytax:terminal', ['--user' => $user->email, '--locale' => 'en', '--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('--profile=', $output);
        $this->assertStringContainsString('Коваленко Олена Петрівна', $output);
        $this->assertStringContainsString('Бондар Ірина Вікторівна', $output);

        $this->assertSame(0, Artisan::call('prytax:terminal', ['--user' => $user->email, '--profile' => 'олена', '--json' => true]));
        $this->assertSame($olena->id, json_decode(Artisan::output(), true)['profile']['id']);
    }

    /**
     * Test that a theme, which isn't one, is refused.
     *
     * @return void
     */
    public function testRefusesAnUnknownTheme(): void
    {
        $profile = $this->createProfile();
        $user = $this->userOf($profile->organization);
        $this->turnTerminalOn($user);

        $this->assertSame(1, Artisan::call('prytax:terminal', ['--user' => $user->email, '--theme' => 'blue', '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString('There\'s no theme "blue"', Artisan::output());
        $this->assertSame(0, Artisan::call('prytax:terminal', ['--user' => $user->email, '--theme' => 'dark', '--ascii' => true, '--no-interaction' => true]));
    }

    /**
     * Test that `--open` names the places the full-screen app opens on, and a place, which isn't one, is refused with
     * what there is, before anything is read.
     *
     * @return void
     */
    public function testNamesThePlaceToOpen(): void
    {
        $today = CarbonImmutable::parse('2026-10-05');

        $this->assertSame([], Terminal::placeOf(null, $today));
        $this->assertSame(['screen' => TerminalApp::Overview], Terminal::placeOf('overview', $today));
        $this->assertSame(['screen' => TerminalApp::Quarter, 'opened' => [[2026, 3]], 'quarter' => [2026, 3], 'anchor' => null], Terminal::placeOf('quarter:2026Q3', $today));
        $this->assertSame(['screen' => TerminalApp::Quarter, 'opened' => [[2026, 3]], 'quarter' => [2026, 3], 'anchor' => null], Terminal::placeOf('quarter', $today));
        $this->assertSame(['screen' => TerminalApp::Invoices], Terminal::placeOf('invoices', $today));
        $this->assertSame(['screen' => TerminalApp::Invoices, 'filter' => 'unpaid'], Terminal::placeOf('Invoices:Unpaid', $today));
        $this->assertSame(['screen' => TerminalApp::Invoice, 'seek' => 'BL-2026-10-14-13'], Terminal::placeOf('invoice:BL-2026-10-14-13', $today));

        $profile = $this->createProfile();
        $user = $this->userOf($profile->organization);
        $this->turnTerminalOn($user);

        foreach (['quarter:2026Q5', 'invoices:paid', 'invoice:', 'receipts'] as $place) {
            $this->assertSame(1, Artisan::call('prytax:terminal', ['--open' => $place, '--locale' => 'en', '--no-interaction' => true]), $place);
            $this->assertStringContainsString("There's no place \"$place\"", Artisan::output());
        }

        $this->assertSame(0, Artisan::call('prytax:terminal', ['--open' => 'invoices:drafts', '--json' => true]));
    }

    /**
     * Get the output with the amounts' narrow no-break spaces as plain ones.
     *
     * @param string $output
     *
     * @return string
     */
    protected function spaced(string $output): string
    {
        return str_replace("\u{202F}", ' ', $output);
    }

    /**
     * Record a USD receipt of the ФОП at the factory's rate (41.0000).
     *
     * @param Profile $profile
     * @param string $date
     * @param string $amount
     *
     * @return Payment
     */
    protected function receive(Profile $profile, string $date, string $amount): Payment
    {
        return $this->inProfile($profile, fn () => Payment::factory()->create(['profile_id' => $profile->id, 'received_at' => $date, 'amount' => $amount]));
    }
}
