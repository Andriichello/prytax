<?php

namespace Tests\Feature\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PryTax\Models\Integration;
use Tests\Concerns\ActsInProfiles;
use Tests\TestCase;

/**
 * Class TerminalIntegrationTest.
 *
 * The organization's terminal integration on Налаштування → Інтеграції (builds.md §8): off until an owner turns it
 * on, which records who and when and makes no key; changes allowed apart, recorded too; the acting user and the ФОП
 * configured within the organization; Claude's integration left as it was; and nobody but owners.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Http\Controllers
 */
class TerminalIntegrationTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;

    /**
     * The endpoint of the organization's terminal integration.
     *
     * @var string
     */
    private const string URL = '/api/organization/integrations/terminal';

    /**
     * Test that the terminal is off until an owner turns it on, which records who and when, makes no key, and leaves
     * Claude off; and that its answer has none of Claude's key, connection or probe.
     *
     * @return void
     */
    public function testIsOffUntilAnOwnerTurnsItOnWithoutAKey(): void
    {
        $owner = $this->actAs($this->createProfile());
        $this->travelTo('2026-12-05 12:00:00');

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.kind', 'terminal')->assertJsonPath('data.enabled', false);
        $response = $this->putJson(self::URL, ['enabled' => true]);

        $response->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.enabled_at', '2026-12-05T12:00:00+02:00')
            ->assertJsonPath('data.enabled_by.id', $owner->id)
            ->assertJsonPath('data.acting_user.id', $owner->id)
            ->assertJsonPath('data.writes_enabled', false)
            ->assertJsonMissingPath('data.key_hint')
            ->assertJsonMissingPath('data.last_connected_at')
            ->assertJsonMissingPath('data.probe_available');
        $this->assertNull(Integration::of($owner->organization_id, Integration::TERMINAL)->key_hash);
        $this->assertFalse(Integration::of($owner->organization_id, Integration::CLAUDE)->exists);
        $this->getJson('/api/organization/integrations/claude')->assertOk()->assertJsonPath('data.enabled', false);
    }

    /**
     * Test that changes are allowed apart, recording who and when, and that turning it off records who and when.
     *
     * @return void
     */
    public function testAllowsChangesAndTurnsOffRecordingWhoAndWhen(): void
    {
        $owner = $this->actAs($this->createProfile());
        $this->putJson(self::URL, ['enabled' => true])->assertOk();

        $this->putJson(self::URL, ['writes' => true])
            ->assertOk()
            ->assertJsonPath('data.writes_enabled', true)
            ->assertJsonPath('data.writes_enabled_by.id', $owner->id);
        $this->putJson(self::URL, ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.disabled_by.id', $owner->id);
    }

    /**
     * Test that the acting user and the ФОП are chosen within the organization.
     *
     * @return void
     */
    public function testConfiguresTheActingUserAndProfilesOfTheOrganization(): void
    {
        $profile = $this->createProfile();
        $this->actAs($profile);
        $viewer = $this->userOf($profile->organization, 'viewer');
        $elsewhere = $this->createProfile();
        $this->putJson(self::URL, ['enabled' => true])->assertOk();

        $this->putJson(self::URL, ['acting_user_id' => $viewer->id, 'profile_ids' => [$profile->id]])
            ->assertOk()
            ->assertJsonPath('data.acting_user.id', $viewer->id)
            ->assertJsonPath('data.profile_ids', [$profile->id]);
        $this->putJson(self::URL, ['acting_user_id' => $this->userOf($elsewhere->organization)->id, 'profile_ids' => [$elsewhere->id]])
            ->assertJsonValidationErrors(['acting_user_id', 'profile_ids.0']);
    }

    /**
     * Test that an accountant or a viewer neither sees nor changes the terminal's integration.
     *
     * @param string $role
     *
     * @return void
     */
    #[DataProvider('otherRoles')]
    public function testShutsOutEveryoneButOwners(string $role): void
    {
        $this->actAs($this->createProfile(), $role);

        $this->getJson(self::URL)->assertForbidden();
        $this->putJson(self::URL, ['enabled' => true])->assertForbidden();
        $this->assertSame(0, Integration::query()->withoutGlobalScopes()->count());
    }

    /**
     * Get the roles, which aren't owners.
     *
     * @return array<string, array{string}>
     */
    public static function otherRoles(): array
    {
        return ['accountant' => ['accountant'], 'viewer' => ['viewer']];
    }
}
