<?php

namespace Tests\Feature\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PryTax\Models\ChargeType;
use Tests\Concerns\ActsInProfiles;
use Tests\TestCase;

/**
 * Class ContractControllerTest.
 *
 * Contracts of a client with their hourly rates: two rates of one charge type starting on one date are refused with
 * 422, rather than failing the database's unique index. A contract may name the company, which pays its invoices
 * instead of the client, and emptying the payer's name empties its details too.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Http\Controllers
 */
class ContractControllerTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;

    /**
     * Test that two default rates starting on one date are refused, while a charge type's rate may start then too.
     *
     * @return void
     */
    public function testReturns422ForTwoRatesOfAChargeTypeStartingOnOneDate(): void
    {
        $profile = $this->createProfile();
        $this->actAs($profile);
        [$client] = $this->createClientWithContract($profile);
        $overhead = $this->inProfile($profile, fn () => ChargeType::factory()->create([
            'profile_id' => $profile->id, 'client_id' => $client->id, 'name' => 'Overhead',
        ]));
        $contract = ['name' => 'Service Agreement', 'started_at' => '2026-01-01', 'currency' => 'USD'];
        $path = $this->profilePath($profile, "clients/{$client->id}/contracts");

        $this->postJson($path, [...$contract, 'rates' => [
            ['charge_type_id' => null, 'effective_from' => '2026-01-01', 'hourly_rate' => '45.00'],
            ['charge_type_id' => null, 'effective_from' => '2026-01-01', 'hourly_rate' => '50.00'],
        ]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rates' => 'Two rates have the same work type and start date.']);

        $this->postJson($path, [...$contract, 'rates' => [
            ['charge_type_id' => null, 'effective_from' => '2026-01-01', 'hourly_rate' => '45.00'],
            ['charge_type_id' => $overhead->id, 'effective_from' => '2026-01-01', 'hourly_rate' => '30.00'],
        ]])->assertCreated();
    }

    /**
     * Test that a contract keeps its subject, the {services} of its invoices' payment purpose.
     *
     * @return void
     */
    public function testCreatesAContractWithItsSubject(): void
    {
        $profile = $this->createProfile();
        $this->actAs($profile);
        [$client] = $this->createClientWithContract($profile);

        $response = $this->postJson($this->profilePath($profile, "clients/{$client->id}/contracts"), [
            'name' => 'Service Agreement', 'started_at' => '2026-01-01', 'currency' => 'USD', 'subject' => 'IT services',
        ]);

        $response->assertCreated()->assertJsonPath('data.subject', 'IT services');
        $this->assertDatabaseHas('contracts', ['id' => $response->json('data.id'), 'subject' => 'IT services']);
    }

    /**
     * Test that a contract keeps its payer with the details, which its invoices print, and that emptying the payer's
     * name empties them too, so the client is billed again.
     *
     * @return void
     */
    public function testKeepsThePayerAndEmptiesItsDetailsWithItsName(): void
    {
        $profile = $this->createProfile();
        $this->actAs($profile);
        [$client, $contract] = $this->createClientWithContract($profile);
        $path = $this->profilePath($profile, "clients/{$client->id}/contracts/{$contract->id}");

        $this->patchJson($path, [
            'payer_name' => 'Talent Partners Ltd',
            'payer_country' => 'gb',
            'payer_address' => ['text' => "1 Canada Square\nLondon E14 5AB"],
            'payer_vat_number' => 'GB123456789',
        ])
            ->assertOk()
            ->assertJsonPath('data.payer_name', 'Talent Partners Ltd')
            ->assertJsonPath('data.payer_country', 'GB')
            ->assertJsonPath('data.payer_address.text', "1 Canada Square\nLondon E14 5AB");

        $this->patchJson($path, ['payer_name' => null])->assertOk();

        $this->assertDatabaseHas('contracts', [
            'id' => $contract->id,
            'payer_name' => null,
            'payer_country' => null,
            'payer_address' => null,
            'payer_vat_number' => null,
        ]);
    }
}
