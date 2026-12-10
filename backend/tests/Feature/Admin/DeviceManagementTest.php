<?php

namespace Tests\Feature\Admin;

use App\Enums\DeviceAuthState;
use App\Enums\DeviceEventType;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceManagementTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'admin-test-secret-0123456789abcdefghijklm';

    public function test_lists_and_filters_devices(): void
    {
        Device::factory()->online()->create(['name' => 'Sala']);
        Device::factory()->online()->withStatus(DeviceStatus::Offline)->create(['name' => 'Quarto']);
        Device::factory()->create();
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->getJson('/api/v1/admin/devices')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/admin/devices?status=online,offline')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/devices?q=quarto')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'OFFLINE')
            ->assertJsonMissingPath('data.0.secret_hash');
    }

    public function test_devices_cannot_be_pre_registered(): void
    {
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson('/api/v1/admin/devices', ['device_uid' => 'ESP32-A1B2C3D4E5F6'])
            ->assertStatus(405);
        $this->assertDatabaseCount('devices', 0);
    }

    public function test_a_device_that_just_showed_up_can_serve_right_away(): void
    {
        $device = Device::factory()->online()->create(['name' => null, 'notes' => null]);
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->assertTrue($device->isServiceable(), 'nothing to fill in before it carries traffic');
        $this->getJson("/api/v1/admin/devices/{$device->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.installation')
            ->assertJsonMissingPath('data.host')
            ->assertJsonMissingPath('data.place');
    }

    public function test_updates_settings_and_logs_the_changed_fields(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->patchJson("/api/v1/admin/devices/{$device->id}", ['heartbeat_interval' => 60, 'pool_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.heartbeat.interval', 60)
            ->assertJsonPath('data.service.pool_enabled', false);

        $this->patchJson("/api/v1/admin/devices/{$device->id}", ['device_uid' => 'ESP32-000000000000'])
            ->assertUnprocessable();

        $event = $device->events()->where('type', 'UPDATED')->firstOrFail();
        $this->assertEqualsCanonicalizing(['heartbeat_interval', 'pool_enabled'], $event->data['fields']);
    }

    public function test_block_refuses_heartbeats_and_unblock_resumes(): void
    {
        $device = Device::factory()->online(self::SECRET)->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson("/api/v1/admin/devices/{$device->id}/block", ['reason' => 'teste'])
            ->assertOk()
            ->assertJsonPath('data.status', 'BLOCKED');
        $this->heartbeat($device)->assertForbidden();

        $this->postJson("/api/v1/admin/devices/{$device->id}/unblock")
            ->assertOk()
            ->assertJsonPath('data.status', 'ONLINE'); // still reporting

        $this->postJson("/api/v1/admin/devices/{$device->id}/unblock")->assertStatus(409);
        $this->assertSame(['BLOCKED', 'UNBLOCKED'], $device->events()->orderBy('id')->pluck('type')->map->value->all());
    }

    public function test_unblocking_a_silent_device_leaves_it_offline(): void
    {
        $device = Device::factory()->online()->withStatus(DeviceStatus::Blocked)->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->travel(10)->minutes();

        $this->postJson("/api/v1/admin/devices/{$device->id}/unblock")->assertOk()->assertJsonPath('data.status', 'OFFLINE');
    }

    public function test_maintenance_on_and_off(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson("/api/v1/admin/devices/{$device->id}/maintenance", ['enabled' => true])
            ->assertOk()->assertJsonPath('data.status', 'MAINTENANCE');
        $this->postJson("/api/v1/admin/devices/{$device->id}/maintenance", ['enabled' => false])
            ->assertOk()->assertJsonPath('data.status', 'ONLINE');
        $this->postJson("/api/v1/admin/devices/{$device->id}/maintenance", [])
            ->assertUnprocessable();
    }

    public function test_revoking_credentials_forces_re_enrollment(): void
    {
        $device = Device::factory()->online(self::SECRET)->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson("/api/v1/admin/devices/{$device->id}/credentials/revoke")
            ->assertOk()
            ->assertJsonPath('data.status', 'PROVISIONING')
            ->assertJsonPath('data.auth_state', 'REVOKED');

        $this->heartbeat($device)->assertUnauthorized();
        $this->assertNull($device->fresh()->secret_hash);
    }

    public function test_deleting_a_device_revokes_its_credential(): void
    {
        $device = Device::factory()->online(self::SECRET)->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->deleteJson("/api/v1/admin/devices/{$device->id}")->assertNoContent();

        $this->assertSoftDeleted($device);
        $this->assertSame(DeviceAuthState::Revoked, $device->fresh()->auth_state);
        $this->heartbeat($device)->assertUnauthorized();
    }

    public function test_a_viewer_cannot_change_devices(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->postJson("/api/v1/admin/devices/{$device->id}/block")->assertForbidden();
        $this->patchJson("/api/v1/admin/devices/{$device->id}", ['name' => 'x'])->assertForbidden();
        $this->deleteJson("/api/v1/admin/devices/{$device->id}")->assertForbidden();
    }

    public function test_exposes_ip_history_and_events(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();
        $this->heartbeat($device, '203.0.113.7')->assertOk();
        $this->heartbeat($device, '198.51.100.20')->assertOk();
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->getJson("/api/v1/admin/devices/{$device->id}/ip-history")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.public_ip', '198.51.100.20');

        $this->getJson("/api/v1/admin/devices/{$device->id}/events?type=IP_CHANGED")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.data.to', '198.51.100.20');
    }

    public function test_dashboard_counts_devices_by_status(): void
    {
        Device::factory()->count(2)->online()->create();
        Device::factory()->online()->withStatus(DeviceStatus::Offline)->create();
        Device::factory()->create();
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('devices.total', 4)
            ->assertJsonPath('devices.by_status.ONLINE', 2)
            ->assertJsonPath('devices.by_status.OFFLINE', 1)
            ->assertJsonPath('devices.by_status.PROVISIONING', 1)
            ->assertJsonPath('devices.by_status.BLOCKED', 0)
            ->assertJsonMissingPath('installations')
            ->assertJsonMissingPath('provisioning_tokens');
    }

    public function test_dashboard_lists_recent_events_across_devices(): void
    {
        $device = Device::factory()->online()->create(['name' => 'Sala']);
        $device->recordEvent(DeviceEventType::Rebooted, ['reset_reason' => 'POWERON']);
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->getJson('/api/v1/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('recent_events.0.type', 'REBOOTED')
            ->assertJsonPath('recent_events.0.device.name', 'Sala')
            ->assertJsonPath('recent_events.0.data.reset_reason', 'POWERON');
    }

    private function heartbeat(Device $device, string $ip = '203.0.113.7'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders(['X-Device-Uid' => $device->device_uid, 'Authorization' => 'Bearer '.self::SECRET])
            ->postJson('/api/v1/device/heartbeat', ['seq' => 1]);
    }
}
