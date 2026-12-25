<?php

namespace Tests\Feature\Http\Controllers;

use Core\Models\Organization;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PryTax\Models\RecoveryCode;
use PryTax\Services\Setup\SingleOrganization;
use Tests\TestCase;

/**
 * Class SingleOrganizationControllerTest.
 *
 * One person's installation (builds.md §1.4): its only organization registered with a password alone, with a made-up
 * name, e-mail and a recovery code; the password alone signing in while it has one user, not counting an invited one;
 * a new password from the recovery code or the installation's key, with more users too; the owner's own e-mail, set
 * before inviting; the invitation's link, where no e-mail is delivered; and the recovery kit outside the desktop app,
 * with the code and without the key.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Http\Controllers
 */
class SingleOrganizationControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Turn one person's installation on, with registration off, as a server's settings have it.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['prytax.single_organization' => true, 'prytax.registration' => false]);
    }

    /**
     * Test that the only organization is registered with a password alone, though registration is off, its name and
     * e-mail made up and a recovery code given, and that no second one is.
     *
     * @return void
     */
    public function testRegistersTheOnlyOrganizationWithAPasswordAloneThoughRegistrationIsOff(): void
    {
        $this->getJson('/api/registration')->assertOk()
            ->assertJsonPath('data', ['enabled' => true, 'first_owner' => true, 'single_organization' => true, 'password_only' => false]);

        $this->postJson('/api/registration', ['password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery'])->assertCreated();

        $user = User::query()->sole();
        $name = Organization::query()->sole()->name;
        $this->assertMatchesRegularExpression('/^[a-z0-9]{3}-[a-z0-9]{3}-[a-z0-9]{3}$/', $name);
        $this->assertSame("$name@prytax.invalid", $user->email);
        $this->assertTrue($user->hasRole('owner'));
        $this->assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{5}(-[2-9A-HJKMNP-Z]{5}){3}$/', RecoveryCode::query()->sole()->code);
        $this->getJson('/api/registration')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.password_only', true);
        $this->postJson('/api/registration', ['password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery'])->assertNotFound();
    }

    /**
     * Test that the password alone signs in while the installation has one user, and not with a wrong one or once
     * there are two.
     *
     * @return void
     */
    public function testSignsInWithThePasswordAloneWhileThereIsOneUser(): void
    {
        $owner = app(SingleOrganization::class)->register('correct-horse-battery');

        $this->postJson('/api/single/login', ['password' => 'wrong-horse-battery'])->assertUnprocessable()->assertJsonValidationErrors(['password' => __('The password isn\'t right.')]);
        $this->postJson('/api/single/login', ['password' => 'correct-horse-battery'])->assertOk()->assertJsonPath('data.user.id', $owner->id);

        User::factory()->create(['organization_id' => $owner->organization_id]);

        $this->getJson('/api/registration')->assertOk()->assertJsonPath('data.password_only', false);
        $this->postJson('/api/single/login', ['password' => 'correct-horse-battery'])->assertNotFound();
    }

    /**
     * Test that the recovery code, typed in any case and with spaces, or the installation's key, sets a new password,
     * and that anything else doesn't.
     *
     * @return void
     */
    public function testSetsANewPasswordWithTheRecoveryCodeOrTheKey(): void
    {
        $single = app(SingleOrganization::class);
        $owner = $single->register('correct-horse-battery');
        $code = $single->codeOf($owner)->code;
        $reset = fn (string $secret, string $password) => $this->postJson('/api/single/password', ['secret' => $secret, 'password' => $password, 'password_confirmation' => $password]);

        $reset('WRONG-CODE0-00000-00000', 'brand-new-battery')->assertUnprocessable()->assertJsonValidationErrors('secret');
        $reset(strtolower(str_replace('-', ' ', $code)), 'brand-new-battery')->assertOk()->assertJsonPath('data.user.id', $owner->id);
        $this->assertTrue(Hash::check('brand-new-battery', $owner->fresh()->password));

        $reset((string) config('app.key'), 'another-new-battery')->assertOk();
        $this->assertTrue(Hash::check('another-new-battery', $owner->fresh()->password));
    }

    /**
     * Test that an invited person changes nothing until they join: the password alone still signs in.
     *
     * @return void
     */
    public function testSignsInWithThePasswordAloneWhileAnInvitationIsPending(): void
    {
        $owner = app(SingleOrganization::class)->register('correct-horse-battery');
        $invited = User::factory()->unverified()->create(['organization_id' => $owner->organization_id]);

        $this->getJson('/api/registration')->assertOk()->assertJsonPath('data.password_only', true);
        $this->postJson('/api/single/login', ['password' => 'correct-horse-battery'])->assertOk()->assertJsonPath('data.user.id', $owner->id);

        $invited->forceFill(['email_verified_at' => now()])->save();

        $this->getJson('/api/registration')->assertOk()->assertJsonPath('data.password_only', false);
    }

    /**
     * Test that the owner gets back in with the recovery code or the key once someone else has joined, and that the
     * other user's password stays.
     *
     * @return void
     */
    public function testLetsTheOwnerBackInOnceThereAreMoreUsers(): void
    {
        $single = app(SingleOrganization::class);
        $owner = $single->register('correct-horse-battery');
        $code = $single->codeOf($owner)->code;
        $accountant = User::factory()->create(['organization_id' => $owner->organization_id, 'password' => 'accountant-battery'])->assignRole('accountant');
        $reset = fn (string $secret, string $password) => $this->postJson('/api/single/password', ['secret' => $secret, 'password' => $password, 'password_confirmation' => $password]);

        $reset('WRONG-CODE0-00000-00000', 'brand-new-battery')->assertUnprocessable()->assertJsonValidationErrors('secret');
        $reset($code, 'brand-new-battery')->assertOk()->assertJsonPath('data.user.id', $owner->id);
        $reset((string) config('app.key'), 'another-new-battery')->assertOk()->assertJsonPath('data.user.id', $owner->id);

        $this->assertTrue(Hash::check('another-new-battery', $owner->fresh()->password));
        $this->assertTrue(Hash::check('accountant-battery', $accountant->fresh()->password));

        $owner->forceFill(['suspended_at' => now()])->save();
        $reset($code, 'suspended-battery')->assertUnprocessable()->assertJsonValidationErrors('secret');
    }

    /**
     * Test that an owner with a made-up e-mail invites nobody until they set their own, which then signs them in.
     *
     * @return void
     */
    public function testAsksForTheOwnersOwnEmailBeforeInviting(): void
    {
        Notification::fake();
        $owner = app(SingleOrganization::class)->register('correct-horse-battery');
        $this->actingAs($owner);
        $invite = fn () => $this->postJson('/api/users', ['name' => 'Марія', 'email' => 'maria@example.com', 'roles' => ['accountant']]);

        $invite()->assertUnprocessable()->assertJsonValidationErrors('own_email');
        $this->assertSame(1, User::query()->count());

        $this->patchJson('/api/single/email', ['email' => 'someone@prytax.invalid'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->patchJson('/api/single/email', ['email' => ' Olena@Example.com '])->assertOk()->assertJsonPath('data.email', 'olena@example.com');
        $this->assertTrue($owner->fresh()->hasVerifiedEmail());

        $invite()->assertCreated();
        $this->patchJson('/api/single/email', ['email' => 'maria@example.com'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/auth/login', ['email' => 'olena@example.com', 'password' => 'correct-horse-battery'])->assertOk();
    }

    /**
     * Test that only an owner of one person's installation sets their e-mail this way.
     *
     * @return void
     */
    public function testLetsOnlyTheOwnerOfOnePersonsInstallationSetTheirEmail(): void
    {
        $owner = app(SingleOrganization::class)->register('correct-horse-battery');
        $accountant = User::factory()->create(['organization_id' => $owner->organization_id])->assignRole('accountant');

        $this->patchJson('/api/single/email', ['email' => 'olena@example.com'])->assertUnauthorized();
        $this->actingAs($accountant)->patchJson('/api/single/email', ['email' => 'olena@example.com'])->assertForbidden();

        config(['prytax.single_organization' => false]);
        $this->actingAs($owner)->patchJson('/api/single/email', ['email' => 'olena@example.com'])->assertNotFound();
    }

    /**
     * Test that, where no e-mail is delivered, the owner gets the link of an invitation, which lets the person join,
     * and none once they did.
     *
     * @return void
     */
    public function testGivesTheOwnerTheLinkOfAnInvitationWhereNoEmailIsDelivered(): void
    {
        $single = app(SingleOrganization::class);
        $owner = $single->changeEmail($single->register('correct-horse-battery'), 'olena@example.com');
        $invited = User::factory()->unverified()->create(['organization_id' => $owner->organization_id])->assignRole('accountant');
        $path = "/api/single/invitations/$invited->id";
        config(['mail.default' => 'log']);
        $this->getJson('/api/environment')->assertOk()->assertJsonPath('data.hands_invitations_over', true);

        $this->actingAs($owner);
        parse_str((string) parse_url($this->getJson($path)->assertOk()->json('data.url'), PHP_URL_QUERY), $link);
        $this->postJson('/api/auth/accept-invitation', [...$link, 'password' => 'accountant-battery', 'password_confirmation' => 'accountant-battery'])->assertOk();

        $this->assertTrue($invited->fresh()->hasVerifiedEmail());
        $this->getJson($path)->assertConflict();
    }

    /**
     * Test that nobody gets the link of an invitation, which an e-mail delivers, nor anyone but an owner, nor with
     * several organizations, where it would open the person's account in another one.
     *
     * @return void
     */
    public function testKeepsTheLinkOfAnInvitationFromOthers(): void
    {
        $single = app(SingleOrganization::class);
        $owner = $single->changeEmail($single->register('correct-horse-battery'), 'olena@example.com');
        $invited = User::factory()->unverified()->create(['organization_id' => $owner->organization_id]);
        $accountant = User::factory()->create(['organization_id' => $owner->organization_id])->assignRole('accountant');
        $path = "/api/single/invitations/$invited->id";

        config(['mail.default' => 'log']);
        $this->actingAs($accountant)->getJson($path)->assertForbidden();

        config(['mail.default' => 'smtp']);
        $this->actingAs($owner)->getJson($path)->assertNotFound();

        config(['mail.default' => 'log']);
        Organization::factory()->create();
        $this->actingAs($owner)->getJson($path)->assertNotFound();
    }

    /**
     * Test that each owner's kit has their own e-mail and recovery code.
     *
     * @return void
     */
    public function testGivesEachOwnerAKitOfTheirOwn(): void
    {
        $single = app(SingleOrganization::class);
        $first = $single->register('correct-horse-battery');
        $second = User::factory()->create(['organization_id' => $first->organization_id, 'email' => 'second@example.com'])->assignRole('owner');

        $kit = $this->actingAs($second)->getJson('/api/desktop/recovery-kit')->assertOk()->json('data.text');

        $this->assertStringContainsString($single->codeOf($second)->code, $kit);
        $this->assertStringContainsString('second@example.com', $kit);
        $this->assertStringNotContainsString($single->codeOf($first)->code, $kit);
    }

    /**
     * Test that one person's web installation shows its owner the recovery kit with the code and without the key, and
     * records that it was downloaded.
     *
     * @return void
     */
    public function testShowsTheRecoveryKitWithTheCodeOutsideTheDesktopApp(): void
    {
        $single = app(SingleOrganization::class);
        $owner = $single->register('correct-horse-battery');
        $this->actingAs($owner);

        $kit = $this->getJson('/api/desktop/recovery-kit')->assertOk()->assertJsonPath('data.saved_at', null)->json('data.text');

        $this->assertStringContainsString($single->codeOf($owner)->code, $kit);
        $this->assertStringContainsString($owner->email, $kit);
        $this->assertStringNotContainsString((string) config('app.key'), $kit);
        $this->postJson('/api/desktop/recovery-kit/save')->assertNotFound();
        $this->postJson('/api/desktop/recovery-kit/confirm', ['via' => 'file'])->assertOk()->assertJsonPath('data.saved_at', fn ($at) => $at !== null);

        config(['prytax.single_organization' => false]);
        $this->getJson('/api/desktop/recovery-kit')->assertNotFound();
    }
}
