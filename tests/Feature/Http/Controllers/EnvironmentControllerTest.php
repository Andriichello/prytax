<?php

namespace Tests\Feature\Http\Controllers;

use Core\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Class EnvironmentControllerTest.
 *
 * Where the SPA runs (builds.md §4.2): the desktop app's window, when NativePHP runs PryTax.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Http\Controllers
 */
class EnvironmentControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test that the SPA, which asks once, learns before the first registration that the owner will hand the invitations
     * over: where no e-mail is delivered, in one person's installation without several organizations.
     *
     * @return void
     */
    public function testTellsWhetherTheOwnerHandsInvitationsOver(): void
    {
        $handsOver = fn () => $this->getJson('/api/environment')->assertOk()->json('data.hands_invitations_over');

        config(['prytax.single_organization' => true, 'mail.default' => 'log']);
        $this->assertTrue($handsOver());

        config(['mail.default' => 'smtp']);
        $this->assertFalse($handsOver());

        config(['mail.default' => 'log']);
        Organization::factory()->count(2)->create();
        $this->assertFalse($handsOver());
    }

    /**
     * Test that the SPA learns whether it runs in the desktop app, and whether the installation is one person's.
     *
     * @return void
     */
    public function testTellsWhetherTheSpaRunsInTheDesktopApp(): void
    {
        $this->getJson('/api/environment')->assertOk()->assertJsonPath('data', ['desktop' => false, 'single_organization' => false, 'sends_mail' => false, 'hands_invitations_over' => false]);

        config(['nativephp-internal.running' => true, 'prytax.single_organization' => true]);

        $this->getJson('/api/environment')->assertOk()->assertJsonPath('data.desktop', true)->assertJsonPath('data.single_organization', true);

        config(['mail.default' => 'smtp']);

        $this->getJson('/api/environment')->assertOk()->assertJsonPath('data.sends_mail', true);
    }
}
