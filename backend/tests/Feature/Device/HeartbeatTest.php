<?php

namespace Tests\Feature\Device;

use App\Enums\DeviceAuthState;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Services\Geo\GeoLocation;
use App\Services\Geo\GeoLocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * POST /api/v1/device/heartbeat — contract in docs/DEVICE-API.md
 */
class HeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'heartbeat-secret-0123456789abcdefghijklmn';

    private const IP = '203.0.113.7';

    public function test_first_heartbeat_stores_telemetry_and_brings_the_device_online(): void
    {
        $this->freezeSecond(); // the database stores whole seconds
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload())
            ->assertOk()
            ->assertJsonPath('status', 'ONLINE')
            ->assertJsonPath('heartbeat_interval', 30)
            ->assertJsonPath('public_ip', self::IP)
            ->assertJsonPath('server_time', now()->utc()->toIso8601ZuluString());

        $device->refresh();
        $this->assertSame(DeviceStatus::Online, $device->status);
        $this->assertSame('Casa_A', $device->ssid);
        $this->assertSame('AA:BB:CC:DD:EE:FF', $device->bssid);
        $this->assertSame(6, $device->wifi_channel);
        $this->assertSame(-55, $device->rssi);
        $this->assertSame('192.168.0.10', $device->local_ip);
        $this->assertSame(self::IP, $device->public_ip);
        $this->assertSame(210000, $device->free_heap);
        $this->assertSame(41.5, $device->temperature_c);
        $this->assertSame(120, $device->uptime_seconds);
        $this->assertTrue($device->last_heartbeat_at->equalTo(now()));
        $this->assertTrue($device->last_boot_at->equalTo(now()->subSeconds(120)));

        $this->assertDatabaseHas('device_events', ['device_id' => $device->id, 'type' => 'STATUS_CHANGED']);
        $this->assertDatabaseMissing('device_events', ['device_id' => $device->id, 'type' => 'IP_CHANGED']);
        $this->assertDatabaseHas('device_ip_history', ['device_id' => $device->id, 'public_ip' => self::IP, 'heartbeat_count' => 1]);
    }

    public function test_the_same_ip_extends_the_current_history_period(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload(['seq' => 1]))->assertOk();
        $this->travel(30)->seconds();
        $this->heartbeat($device, $this->payload(['seq' => 2]))->assertOk();

        $this->assertDatabaseCount('device_ip_history', 1);
        $this->assertSame(2, $device->ipHistory()->firstOrFail()->heartbeat_count);
    }

    public function test_an_ip_change_opens_a_new_period_and_logs_an_event(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload(), ip: '203.0.113.7')->assertOk();
        $this->heartbeat($device, $this->payload(), ip: '198.51.100.20')->assertOk();
        $this->heartbeat($device, $this->payload(), ip: '203.0.113.7')->assertOk();

        $this->assertSame(
            ['203.0.113.7', '198.51.100.20', '203.0.113.7'],
            $device->ipHistory()->orderBy('id')->pluck('public_ip')->all(),
        );
        $event = $device->events()->where('type', 'IP_CHANGED')->orderBy('id')->firstOrFail();
        $this->assertSame(['203.0.113.7', '198.51.100.20'], [$event->data['from'], $event->data['to']]);
    }

    public function test_the_public_ip_is_geolocated_when_it_changes(): void
    {
        $this->app->instance(GeoLocator::class, new class implements GeoLocator
        {
            public function locate(string $ip): GeoLocation
            {
                return new GeoLocation('BR', 'São Paulo', 'Campinas', -22.9, -47.06, 'Example Telecom');
            }
        });
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload())->assertOk();

        $device->refresh();
        $this->assertSame(['BR', 'São Paulo', 'Campinas', 'Example Telecom'], [
            $device->geo_country, $device->geo_region, $device->geo_city, $device->geo_asn_org,
        ]);
        $this->assertDatabaseHas('device_ip_history', ['device_id' => $device->id, 'geo_city' => 'Campinas']);
    }

    public function test_a_device_reported_public_ip_is_used_over_the_request_source(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload(['public_ip' => '45.167.145.189']))
            ->assertOk()
            ->assertJsonPath('public_ip', '45.167.145.189');

        $this->assertSame('45.167.145.189', $device->fresh()->public_ip);
        $this->assertDatabaseHas('device_ip_history', ['device_id' => $device->id, 'public_ip' => '45.167.145.189']);
    }

    public function test_a_private_reported_ip_falls_back_to_the_request_source(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload(['public_ip' => '192.168.0.50']))
            ->assertOk()
            ->assertJsonPath('public_ip', self::IP);

        $this->assertSame(self::IP, $device->fresh()->public_ip);
    }

    public function test_detects_reboot_firmware_and_wifi_changes(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();
        $this->heartbeat($device, $this->payload())->assertOk();

        $this->heartbeat($device, $this->payload([
            'seq' => 1,
            'boot_id' => str_repeat('b', 32),
            'uptime_seconds' => 5,
            'reset_reason' => 'BROWNOUT',
            'firmware_version' => '0.2.0',
            'wifi' => ['ssid' => 'Casa_B', 'bssid' => '11:22:33:44:55:66'],
        ]))->assertOk();

        $types = $device->events()->pluck('type')->map->value->all();
        $this->assertContains('REBOOTED', $types);
        $this->assertContains('FIRMWARE_CHANGED', $types);
        $this->assertContains('WIFI_CHANGED', $types);
        $this->assertSame('BROWNOUT', $device->events()->where('type', 'REBOOTED')->firstOrFail()->data['reset_reason']);
    }

    public function test_an_offline_device_comes_back_online(): void
    {
        $device = Device::factory()->online(self::SECRET)->withStatus(DeviceStatus::Offline)->create();

        $this->heartbeat($device, $this->payload())->assertOk()->assertJsonPath('status', 'ONLINE');
    }

    public function test_a_device_in_maintenance_stays_in_maintenance(): void
    {
        $device = Device::factory()->online(self::SECRET)->withStatus(DeviceStatus::Maintenance)->create();

        $this->heartbeat($device, $this->payload())->assertOk()->assertJsonPath('status', 'MAINTENANCE');
        $this->assertSame(DeviceStatus::Maintenance, $device->fresh()->status);
    }

    public function test_a_blocked_device_gets_403(): void
    {
        $device = Device::factory()->online(self::SECRET)->withStatus(DeviceStatus::Blocked)->create();

        $this->heartbeat($device, $this->payload())->assertForbidden()->assertExactJson(['error' => 'device_blocked']);
    }

    public function test_rejects_a_wrong_secret(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload(), secret: 'wrong-secret')
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'invalid_device_credentials']);
    }

    public function test_rejects_missing_credentials_and_unknown_devices(): void
    {
        $this->postJson('/api/v1/device/heartbeat', $this->payload())->assertUnauthorized();

        $this->withHeaders(['X-Device-Uid' => 'ESP32-FFFFFFFFFFFF', 'Authorization' => 'Bearer '.self::SECRET])
            ->postJson('/api/v1/device/heartbeat', $this->payload())
            ->assertUnauthorized();
    }

    public function test_rejects_a_revoked_credential(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();
        $device->forceFill(['auth_state' => DeviceAuthState::Revoked])->save();

        $this->heartbeat($device, $this->payload())->assertUnauthorized();
    }

    public function test_validates_the_payload(): void
    {
        $device = Device::factory()->enrolled(self::SECRET)->create();

        $this->heartbeat($device, $this->payload(['wifi' => ['bssid' => 'not-a-mac', 'rssi' => 20]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['wifi.bssid', 'wifi.rssi']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'seq' => 1,
            'boot_id' => str_repeat('a', 32),
            'uptime_seconds' => 120,
            'firmware_version' => '0.1.0',
            'reset_reason' => 'POWERON',
            'wifi' => [
                'ssid' => 'Casa_A',
                'bssid' => 'aa:bb:cc:dd:ee:ff',
                'channel' => 6,
                'rssi' => -55,
                'local_ip' => '192.168.0.10',
                'gateway_ip' => '192.168.0.1',
                'subnet_mask' => '255.255.255.0',
            ],
            'system' => [
                'free_heap' => 210000,
                'min_free_heap' => 180000,
                'max_alloc_heap' => 110000,
                'free_psram' => 0,
                'cpu_freq_mhz' => 240,
                'temperature_c' => 41.5,
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function heartbeat(Device $device, array $payload, string $secret = self::SECRET, string $ip = self::IP): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders(['X-Device-Uid' => $device->device_uid, 'Authorization' => "Bearer {$secret}"])
            ->postJson('/api/v1/device/heartbeat', $payload);
    }
}
