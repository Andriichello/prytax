<?php

namespace Database\Factories;

use Core\Models\Organization;
use Core\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use PryTax\Models\Integration;

/**
 * Class IntegrationFactory.
 *
 * An organization's Claude integration, off; `terminal()` the terminal's instead; `enabled()` turns it on by a user
 * (Claude's with a key), `writes()` allows it changes.
 *
 * @extends Factory<Integration>
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Database\Factories
 */
class IntegrationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'kind' => Integration::CLAUDE,
        ];
    }

    /**
     * The terminal's integration, which has no key.
     *
     * @return static
     */
    public function terminal(): static
    {
        return $this->state(fn () => ['kind' => Integration::TERMINAL]);
    }

    /**
     * Turned on by the user; Claude's with the key.
     *
     * @param User $user
     * @param string $key
     *
     * @return static
     */
    public function enabled(User $user, string $key = 'prytax_test-key'): static
    {
        return $this->state(fn (array $attributes) => [
            'organization_id' => $user->organization_id,
            'enabled_at' => now(),
            'enabled_by_user_id' => $user->id,
            ...($attributes['kind'] === Integration::CLAUDE ? [
                'key' => $key,
                'key_hash' => Integration::hashOf($key),
                'key_created_at' => now(),
            ] : []),
        ]);
    }

    /**
     * Allowed to change data, by the user.
     *
     * @param User $user
     *
     * @return static
     */
    public function writes(User $user): static
    {
        return $this->state(fn () => ['writes_enabled_at' => now(), 'writes_enabled_by_user_id' => $user->id]);
    }
}
