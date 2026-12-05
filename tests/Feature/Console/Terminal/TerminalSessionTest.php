<?php

namespace Tests\Feature\Console\Terminal;

use Core\Models\Organization;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Helpers\CurrentProfile;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;
use PryTax\Services\Taxes\DeadlineScheduler;
use Tests\Concerns\ActsInProfiles;
use Tests\TestCase;

/**
 * Class TerminalSessionTest.
 *
 * Who the terminal reads as (`TerminalSession`): the user named by e-mail, or the only one of one person's
 * installation, or the only one who can sign in, or the one chosen, never a suspended one; the ФОП named by id or
 * part of its name, or the only (active) one, with errors listing them; the role's permissions; and a read, which
 * keeps nothing it writes.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalSessionTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;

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
     * Test that the user is named by e-mail in any case, and an unknown one is refused with the list of users.
     *
     * @return void
     */
    public function testNamesTheUserByEmail(): void
    {
        $organization = Organization::factory()->create();
        $olena = User::factory()->create(['organization_id' => $organization->id, 'email' => 'olena@example.com']);
        $this->userOf($organization);

        $this->assertTrue(TerminalSession::open('Olena@Example.com')->user->is($olena));

        $this->expectExceptionObject(new TerminalException(trans('terminal.errors.no_user', [
            'email' => 'nobody@example.com',
            'users' => User::query()->orderBy('id')->get()->map(fn (User $user) => "$user->email ($user->name)")->implode(', '),
        ])));

        TerminalSession::open('nobody@example.com');
    }

    /**
     * Test that a suspended user is refused, named or not.
     *
     * @return void
     */
    public function testRefusesASuspendedUser(): void
    {
        $user = $this->userOf(Organization::factory()->create());
        $user->forceFill(['suspended_at' => now()])->save();

        $this->expectException(TerminalException::class);
        $this->expectExceptionMessage("$user->email");

        TerminalSession::open($user->email);
    }

    /**
     * Test that without a name the only user who can sign in is read as, a suspended one aside.
     *
     * @return void
     */
    public function testReadsAsTheOnlyUserWhoCanSignIn(): void
    {
        $organization = Organization::factory()->create();
        $active = $this->userOf($organization);
        $this->userOf($organization)->forceFill(['suspended_at' => now()])->save();

        $this->assertTrue(TerminalSession::open(null)->user->is($active));
    }

    /**
     * Test that one person's installation reads as its account.
     *
     * @return void
     */
    public function testReadsAsTheAccountOfOnePersonsInstallation(): void
    {
        config(['prytax.single_organization' => true]);
        $account = $this->userOf(Organization::factory()->create());

        $this->assertTrue(TerminalSession::open(null)->user->is($account));
    }

    /**
     * Test that of several users the chooser picks one, and without a chooser the error names them and `--user`.
     *
     * @return void
     */
    public function testChoosesOrNamesOneOfSeveralUsers(): void
    {
        $organization = Organization::factory()->create();
        $first = $this->userOf($organization);
        $second = $this->userOf($organization);

        $chosen = TerminalSession::open(null, fn (Collection $users) => $users->last());

        $this->assertTrue($chosen->user->is($second));

        try {
            TerminalSession::open(null);
            $this->fail('Several users were read as without a name.');
        } catch (TerminalException $exception) {
            $this->assertStringContainsString('--user', $exception->getMessage());
            $this->assertStringContainsString($first->email, $exception->getMessage());
            $this->assertStringContainsString($second->email, $exception->getMessage());
        }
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
        $session = new TerminalSession($this->userOf($organization));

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
        $session = new TerminalSession($this->userOf($own->organization));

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
        $session = new TerminalSession($user);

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
        $session = new TerminalSession($this->userOf($profile->organization));
        $before = DB::table('tax_periods')->count();

        $read = $session->read($profile, function (Profile $current) {
            app(DeadlineScheduler::class)->ensure($current, 2026, 3);

            return [CurrentProfile::id(), DB::table('tax_periods')->count()];
        });

        $this->assertSame([$profile->id, $before + 1], $read);
        $this->assertSame($before, DB::table('tax_periods')->count());
    }
}
