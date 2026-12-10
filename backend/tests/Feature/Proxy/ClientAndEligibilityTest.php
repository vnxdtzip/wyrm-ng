<?php

namespace Tests\Feature\Proxy;

use App\Enums\DeviceStatus;
use App\Enums\ProxyAccountStatus;
use App\Models\Client;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientAndEligibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_crud(): void
    {
        Sanctum::actingAs(User::factory()->operator()->create());

        $id = $this->postJson('/api/v1/admin/clients', ['name' => 'North Branch', 'email' => 'contact@example.com'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.proxy_accounts_count', 0)
            ->json('data.id');

        $this->postJson('/api/v1/admin/clients', ['email' => 'not-an-email'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);

        $this->patchJson("/api/v1/admin/clients/{$id}", ['status' => 'INACTIVE'])->assertOk()->assertJsonPath('data.status', 'INACTIVE');
        $this->getJson('/api/v1/admin/clients?q=north')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/admin/clients/{$id}")->assertNoContent();
        $this->assertSoftDeleted('clients', ['id' => $id]);
    }

    public function test_client_with_open_accounts_cannot_be_deleted(): void
    {
        Sanctum::actingAs(User::factory()->operator()->create());
        $client = Client::factory()->create();
        ProxyAccount::factory()->create(['client_id' => $client->id]);
        ProxyAccount::factory()->status(ProxyAccountStatus::Revoked)->create(['client_id' => $client->id]);

        $this->getJson("/api/v1/admin/clients/{$client->id}")->assertOk()
            ->assertJsonPath('data.proxy_accounts_count', 2)
            ->assertJsonPath('data.active_proxy_accounts_count', 1);
        $this->deleteJson("/api/v1/admin/clients/{$client->id}")->assertStatus(409);
        $this->getJson("/api/v1/admin/proxy-accounts?client_id={$client->id}")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_viewer_reads_but_cannot_write_clients(): void
    {
        Sanctum::actingAs(User::factory()->viewer()->create());
        $this->getJson('/api/v1/admin/clients')->assertOk();
        $this->postJson('/api/v1/admin/clients', ['name' => 'X'])->assertForbidden();
    }

    public function test_eligible_devices_are_the_ones_that_can_serve(): void
    {
        $ok = Device::factory()->online()->create();
        ProxySession::factory()->create(['device_id' => $ok->id]);
        Device::factory()->online()->withStatus(DeviceStatus::Maintenance)->create();
        Device::factory()->online()->withStatus(DeviceStatus::Offline)->create();
        Device::factory()->create();
        Sanctum::actingAs(User::factory()->viewer()->create());

        $data = $this->getJson('/api/v1/admin/proxy/eligible-devices')->assertOk()->json('data');
        $byId = collect($data)->keyBy('id');
        $this->assertTrue($byId->has($ok->id));
        $this->assertSame(1, $byId[$ok->id]['active_sessions']);
        $this->assertCount(1, $data);
    }

    public function test_device_capacity_scope(): void
    {
        $full = Device::factory()->online()->create(['max_sessions' => 1]);
        $free = Device::factory()->online()->create(['max_sessions' => 2]);
        $out = Device::factory()->online()->create(['pool_enabled' => false]);
        ProxySession::factory()->create(['device_id' => $full->id]);
        ProxySession::factory()->create(['device_id' => $free->id]);
        ProxySession::factory()->closed()->create(['device_id' => $free->id]);

        $eligible = Device::query()->eligibleForPool()->pluck('id');
        $this->assertTrue($eligible->contains($free->id));
        $this->assertFalse($eligible->contains($full->id));
        $this->assertFalse($eligible->contains($out->id));
    }

    public function test_settings_expose_the_form_options(): void
    {
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->getJson('/api/v1/admin/proxy/settings')->assertOk()
            ->assertJsonPath('data.password.default_length', 24)
            ->assertJsonPath('data.blocked_ports', [25, 465, 587])
            ->assertJsonPath('data.data_presets_bytes.0', 1024 ** 3)
            ->assertJsonMissingPath('data.validity_presets_minutes');
    }
}
