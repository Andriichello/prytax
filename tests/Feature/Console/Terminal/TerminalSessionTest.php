<?php

namespace Tests\Feature\Console\Terminal;

use Closure;
use Core\Models\Organization;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PryTax\Console\Terminal\SessionEnded;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Helpers\CurrentProfile;
use PryTax\Models\Integration;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;
use PryTax\Services\Taxes\DeadlineScheduler;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalSessionTest.
 *
 * Who the terminal acts as (`TerminalSession`): only through the terminal's integration, which is on, as its acting
 * user (named or not; anyone else refused with whom it acts as; never one who can't sign in), chosen or named when
 * several organizations have it on; the ФОП it allows, named by id or part of its name, or the only (active) one,
 * with errors listing them; the role's permissions; the run recorded; the integration read afresh; and a read, which
 * keeps nothing it writes.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalSessionTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * Set up the test: an installation of several organizations, unless a test says otherwise.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['prytax.single_organization' => false]);
    }

    /**
     * Test that no session opens while the terminal's integration is off: none at all, Claude's on instead, or one
     * turned off.
     *
     * @return void
     */
    public function testRefusesWhileTheTerminalIsOff(): void
    {
        $owner = $this->userOf(Organization::factory()->create());
        $off = new TerminalException(trans('terminal.errors.off'));

        $this->assertRefused($off, fn () => TerminalSession::open(null));
        Integration::factory()->enabled($owner)->create();
        $this->assertRefused($off, fn () => TerminalSession::open($owner->email));
        $this->turnTerminalOn($owner)->forceFill(['enabled_at' => null, 'disabled_at' => now()])->save();
        $this->assertRefused($off, fn () => TerminalSession::open(null));
    }

    /**
     * Test that the session acts as the integration's user, the one chosen or else the one who turned it on, without
     * a name or named in any case; and that naming anyone else is refused with whom it acts as.
     *
     * @return void
     */
    public function testActsAsTheIntegrationsUser(): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->userOf($organization);
        $viewer = $this->userOf($organization, 'viewer');
        $integration = $this->turnTerminalOn($owner, actor: $viewer);

        $this->assertTrue(TerminalSession::open(null)->user->is($viewer));
        $this->assertTrue(TerminalSession::open(mb_strtoupper($viewer->email))->integration()->is($integration));
        $this->assertRefused(
            new TerminalException(trans('terminal.errors.not_actor', ['email' => $owner->email, 'users' => "$viewer->email ($viewer->name)"])),
            fn () => TerminalSession::open($owner->email),
        );

        $integration->forceFill(['acting_user_id' => null])->save();

        $this->assertTrue(TerminalSession::open(null)->user->is($owner));
    }

    /**
     * Test that an acting user who can't sign in is refused with what the owner does, named or not.
     *
     * @return void
     */
    public function testRefusesAnActorWhoCantSignIn(): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->userOf($organization);
        $viewer = $this->userOf($organization, 'viewer');
        $this->turnTerminalOn($owner, actor: $viewer);
        $viewer->forceFill(['suspended_at' => now()])->save();
        $suspended = new TerminalException(trans('terminal.errors.suspended', ['email' => $viewer->email]));

        $this->assertRefused($suspended, fn () => TerminalSession::open(null));
        $this->assertRefused($suspended, fn () => TerminalSession::open($viewer->email));
    }

    /**
     * Test that of several organizations with the terminal on the chooser picks an acting user, and without a
     * chooser the error names them and `--user`.
     *
     * @return void
     */
    public function testChoosesOrNamesOneOfSeveralOrganizations(): void
    {
        $first = $this->userOf(Organization::factory()->create());
        $second = $this->userOf(Organization::factory()->create());
        $this->turnTerminalOn($first);
        $this->turnTerminalOn($second);

        $chosen = TerminalSession::open(null, fn (Collection $users) => $users->last());

        $this->assertTrue($chosen->user->is($second));
        $this->assertSame($second->organization_id, $chosen->integration()->organization_id);
        $this->assertTrue(TerminalSession::open($first->email)->user->is($first));

        try {
            TerminalSession::open(null);
            $this->fail('Several organizations were read without a name.');
        } catch (TerminalException $exception) {
            $this->assertStringContainsString('--user', $exception->getMessage());
            $this->assertStringContainsString($first->email, $exception->getMessage());
            $this->assertStringContainsString($second->email, $exception->getMessage());
        }
    }

    /**
     * Test that the session sees only the ФОП its integration allows: listed, named and read.
     *
     * @return void
     */
    public function testSeesOnlyTheProfilesTheIntegrationAllows(): void
    {
        $organization = Organization::factory()->create();
        $allowed = $this->createProfile($organization, ['full_name' => 'Коваленко Олена Петрівна']);
        $hidden = $this->createProfile($organization, ['full_name' => 'Бондар Ірина Вікторівна']);
        $session = $this->terminalSession($this->userOf($organization), profileIds: [$allowed->id]);

        $this->assertSame([$allowed->id], $session->profiles()->pluck('id')->all());
        $this->assertTrue($session->profile(null)->is($allowed));
        $this->assertRefused(new TerminalException(trans('terminal.errors.no_profile_name', [
            'name' => 'Бондар',
            'profiles' => "#$allowed->id Коваленко Олена Петрівна",
        ])), fn () => $session->profile('Бондар'));
        $this->assertRefused(
            new TerminalException(trans('terminal.errors.hidden_profile', ['id' => $hidden->id])),
            fn () => $session->read($hidden, fn () => 'read'),
        );
    }

    /**
     * Test that a run is recorded on the integration (when, and the command), and stays after a read, which is
     * rolled back.
     *
     * @return void
     */
    public function testRecordsTheUse(): void
    {
        $this->travelTo('2026-12-05 12:30:00');
        $profile = $this->createProfile();
        $session = $this->terminalSession($this->userOf($profile->organization));

        $session->recordUse('prytax:terminal');
        $session->read($profile, fn () => null);

        $integration = $session->integration()->fresh();
        $this->assertSame('prytax:terminal', $integration->last_tool);
        $this->assertSame('2026-12-05 12:30:00', $integration->last_used_at->format('Y-m-d H:i:s'));
    }

    /**
     * Test that the integration read afresh ends the session once it's turned off or acts as another user, and gives
     * whether changes are allowed now.
     *
     * @return void
     */
    public function testReadsTheIntegrationAfresh(): void
    {
        $organization = Organization::factory()->create();
        $owner = $this->userOf($organization);
        $viewer = $this->userOf($organization, 'viewer');
        $session = $this->terminalSession($owner);
        $integration = Integration::of($organization->id, Integration::TERMINAL);

        $this->assertFalse($session->allowsWrites());
        $integration->forceFill(['writes_enabled_at' => now(), 'writes_enabled_by_user_id' => $owner->id])->save();
        $session->refresh();
        $this->assertTrue($session->allowsWrites());

        $integration->forceFill(['acting_user_id' => $viewer->id])->save();
        $this->assertRefused(new SessionEnded(trans('terminal.errors.actor_changed', ['email' => $viewer->email])), fn () => $session->refresh());

        $integration->forceFill(['acting_user_id' => null, 'enabled_at' => null, 'disabled_at' => now()])->save();
        $this->assertRefused(new SessionEnded(trans('terminal.errors.off')), fn () => $session->refresh());
    }

    /**
     * Test that the ФОП is the only active one without a name, or named by id, by part of its name, or by its short
     * name; and that none or several matching, or several without a name, are refused with the list.
     *
     * @return void
     */
    public function testNamesTheProfile(): void
    {
        $organization = Organization::factory()->create();
        $olena = $this->createProfile($organization, ['full_name' => 'Коваленко Олена Петрівна']);
        $taras = $this->createProfile($organization, ['full_name' => 'Коваленко Тарас Олегович']);
        $savchuk = $this->createProfile($organization, ['full_name' => 'Савчук Ірина Олегівна', 'is_active' => false, 'closed_at' => '2026-03-31']);
        $session = $this->terminalSession($this->userOf($organization));

        $this->assertTrue($session->profile((string) $taras->id)->is($taras));
        $this->assertTrue($session->profile('олена')->is($olena));
        $this->assertTrue($session->profile('Коваленко О. П.')->is($olena));

        $refusals = [
            '' => trans('terminal.errors.name_profile', ['profiles' => "#$olena->id Коваленко Олена Петрівна, #$taras->id Коваленко Тарас Олегович, #$savchuk->id Савчук Ірина Олегівна (" . trans('terminal.closed') . ')']),
            'Коваленко' => trans('terminal.errors.several_profiles', ['name' => 'Коваленко', 'profiles' => "#$olena->id Коваленко Олена Петрівна, #$taras->id Коваленко Тарас Олегович"]),
            'Бондар' => 'Бондар',
            '999' => '#999',
        ];

        foreach ($refusals as $name => $message) {
            try {
                $session->profile($name);
                $this->fail("«{$name}» named a ФОП.");
            } catch (TerminalException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }

        $taras->forceFill(['is_active' => false, 'closed_at' => '2026-06-30'])->save();

        $this->assertTrue($session->profile(null)->is($olena));
    }

    /**
     * Test that the ФОП of another organization is neither listed nor named.
     *
     * @return void
     */
    public function testSeesOnlyTheProfilesOfTheUsersOrganization(): void
    {
        $own = $this->createProfile();
        $other = $this->createProfile();
        $session = $this->terminalSession($this->userOf($own->organization));

        $this->assertSame([$own->id], $session->profiles()->pluck('id')->all());
        $this->expectException(TerminalException::class);

        $session->profile((string) $other->id);
    }

    /**
     * Test that a user without the role's permission is refused.
     *
     * @return void
     */
    public function testRefusesWhatTheRoleDoesntAllow(): void
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        $session = $this->terminalSession($user);

        $this->expectExceptionObject(new TerminalException(trans('terminal.errors.forbidden', ['user' => $user->name])));

        $session->authorize('viewAny', TaxPayment::class);
    }

    /**
     * Test that a read runs in the ФОП and keeps nothing it writes, such as the tax periods it ensures.
     *
     * @return void
     */
    public function testReadsInTheProfileAndKeepsNothing(): void
    {
        $this->travelTo('2026-10-20 10:00:00');
        $profile = $this->createProfile();
        $session = $this->terminalSession($this->userOf($profile->organization));
        $before = DB::table('tax_periods')->count();

        $read = $session->read($profile, function (Profile $current) {
            app(DeadlineScheduler::class)->ensure($current, 2026, 3);

            return [CurrentProfile::id(), DB::table('tax_periods')->count()];
        });

        $this->assertSame([$profile->id, $before + 1], $read);
        $this->assertSame($before, DB::table('tax_periods')->count());
    }

    /**
     * Assert that the call is refused with the exception's class and message.
     *
     * @param TerminalException $expected
     * @param Closure(): mixed $call
     *
     * @return void
     */
    protected function assertRefused(TerminalException $expected, Closure $call): void
    {
        try {
            $call();
            $this->fail('It wasn\'t refused: ' . $expected->getMessage());
        } catch (TerminalException $exception) {
            $this->assertInstanceOf($expected::class, $exception);
            $this->assertSame($expected->getMessage(), $exception->getMessage());
        }
    }
}
