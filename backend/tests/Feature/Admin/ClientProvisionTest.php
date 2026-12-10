<?php

namespace Tests\Feature\Admin;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Operators provision self-service clients with no personal data: the server
 * mints the access key, and the client can sign in to the portal with it.
 */
class ClientProvisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_provisions_a_uuid_only_client(): void
    {
        Sanctum::actingAs(User::factory()->operator()->create());

        // No plan or personal data is asked for — just mint the key.
        $res = $this->postJson('/api/v1/admin/clients/provision')
            ->assertCreated()
            ->assertJsonStructure(['data' => ['uuid', 'client' => ['id', 'public_ref', 'self_registered', 'status']]]);

        $uuid = $res->json('data.uuid');
        $client = Client::firstOrFail();
        $this->assertTrue($client->self_registered);
        $this->assertSame('PENDING', $client->status->value);
        $this->assertSame(hash('sha256', $uuid), $client->uuid_hash);
        $this->assertNull($client->email);
        $this->assertNull($client->desired_bytes);

        // The key works on the client portal.
        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.client.public_ref', $client->public_ref);
    }

    public function test_viewer_cannot_provision(): void
    {
        Sanctum::actingAs(User::factory()->viewer()->create());
        $this->postJson('/api/v1/admin/clients/provision')->assertForbidden();
    }
}
