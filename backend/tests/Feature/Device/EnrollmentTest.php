<?php

namespace Tests\Feature\Device;

use App\Enums\DeviceAuthState;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\User;
use App\Support\Secrets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST /api/v1/device/enroll — contract in docs/DEVICE-API.md
 *
 * Automatic enrollment: the device presents the fleet key and shows up in the
 * panel, with no pre-registration.
 */
class EnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private const UID = 'ESP32-A1B2C3D4E5F6';

    private const KEY = 'fleet-key-0123456789abcdefghijklmnopqrstuvwxyz';

    protected function setUp(): void
    {
        parent::setUp();
        config(['rg.devices.enroll_keys' => [self::KEY]]);
    }

    public function test_a_new_device_shows_up_on_its_own_and_gets_its_secret_once(): void
    {
        $response = $this->enroll()
            ->assertCreated()
            ->assertJsonPath('device_uid', self::UID)
            ->assertJsonPath('heartbeat_interval', 30)
            ->assertJsonMissingPath('site_id');

        $secret = $response->json('device_secret');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $secret);

        $device = Device::query()->where('device_uid', self::UID)->firstOrFail();
        $this->assertSame(DeviceAuthState::Authenticated, $device->auth_state);
        $this->assertSame(DeviceStatus::Connecting, $device->status);
        $this->assertSame('A1:B2:C3:D4:E5:F6', $device->mac_address);
        $this->assertSame('ESP32-S3', $device->chip_model);
        $this->assertSame(Secrets::hash($secret), $device->secret_hash, 'only the hash is stored');
        $this->assertNotNull($device->enrolled_at);
        $this->assertTrue($device->pool_enabled, 'joins the exit pool right away');
        $this->assertSame(8, $device->max_sessions);

        $this->assertDatabaseHas('device_events', ['device_id' => $device->id, 'type' => 'ENROLLED']);
    }

    public function test_the_issued_secret_authenticates_heartbeats(): void
    {
        $secret = $this->enroll()->assertCreated()->json('device_secret');

        $this->heartbeat($secret)->assertOk()->assertJsonPath('status', 'ONLINE');
    }

    public function test_an_enrolled_device_keeps_working_without_time_limit(): void
    {
        $secret = $this->enroll()->assertCreated()->json('device_secret');

        $this->travel(2)->years();

        $this->heartbeat($secret)->assertOk();
    }

    public function test_rejects_a_wrong_key(): void
    {
        $this->enroll('wrong-key-0123456789abcdefghijklmnopqrstuvwxyz')
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'invalid_enroll_key']);

        $this->assertDatabaseCount('devices', 0);
    }

    public function test_requires_the_key(): void
    {
        $payload = $this->payload();
        unset($payload['enroll_key']);

        $this->postJson('/api/v1/device/enroll', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('enroll_key');
    }

    public function test_automatic_enrollment_is_off_without_a_configured_key(): void
    {
        config(['rg.devices.enroll_keys' => []]);

        $this->enroll()->assertUnauthorized()->assertJsonPath('error', 'invalid_enroll_key');
        $this->enroll('')->assertUnprocessable();
        $this->assertDatabaseCount('devices', 0);
    }

    public function test_accepts_any_of_the_configured_keys_during_a_rotation(): void
    {
        $newKey = 'new-fleet-key-0123456789abcdefghijklmnopqrstuv';
        config(['rg.devices.enroll_keys' => [self::KEY, $newKey]]);

        $this->enroll($newKey)->assertCreated();
        $this->enroll(self::KEY, 'ESP32-0A0B0C0D0E0F')->assertCreated();
    }

    public function test_the_config_ignores_short_keys(): void
    {
        $saved = [$_SERVER['RG_DEVICE_ENROLL_KEY'] ?? null, $_ENV['RG_DEVICE_ENROLL_KEY'] ?? null, getenv('RG_DEVICE_ENROLL_KEY')];
        $value = 'short, '.self::KEY.' ,';
        $_SERVER['RG_DEVICE_ENROLL_KEY'] = $_ENV['RG_DEVICE_ENROLL_KEY'] = $value;
        putenv("RG_DEVICE_ENROLL_KEY={$value}");

        try {
            $keys = (require base_path('config/rg.php'))['devices']['enroll_keys'];
        } finally {
            [$server, $env, $put] = $saved;
            if ($server === null) {
                unset($_SERVER['RG_DEVICE_ENROLL_KEY']);
            } else {
                $_SERVER['RG_DEVICE_ENROLL_KEY'] = $server;
            }
            if ($env === null) {
                unset($_ENV['RG_DEVICE_ENROLL_KEY']);
            } else {
                $_ENV['RG_DEVICE_ENROLL_KEY'] = $env;
            }
            putenv($put === false ? 'RG_DEVICE_ENROLL_KEY' : "RG_DEVICE_ENROLL_KEY={$put}");
        }

        $this->assertSame([self::KEY], $keys);
    }

    public function test_a_device_with_a_valid_credential_cannot_be_taken_over(): void
    {
        $secret = 'current-secret-0123456789abcdefghijklmnopqrs';
        $device = Device::factory()->online($secret)->create(['device_uid' => self::UID]);

        $this->enroll()->assertStatus(409)->assertExactJson(['error' => 'device_already_enrolled']);
        $this->enroll()->assertStatus(409);

        $device->refresh();
        $this->assertTrue($device->verifySecret(Secrets::hash($secret)), 'the credential is kept');
        $this->assertSame(DeviceStatus::Online, $device->status);
        $this->assertSame(1, $device->events()->where('type', 'ENROLL_CONFLICT')->count(), 'one event per window');

        $this->travel(16)->minutes();
        $this->enroll()->assertStatus(409);
        $this->assertSame(2, $device->events()->where('type', 'ENROLL_CONFLICT')->count());
    }

    public function test_after_revoking_the_credential_the_device_enrolls_again_on_its_own(): void
    {
        $oldSecret = 'old-secret-0123456789abcdefghijklmnopqrstu';
        $device = Device::factory()->online($oldSecret)->create(['device_uid' => self::UID, 'name' => 'Sala']);
        $device->revokeSecret();
        $device->save();

        $newSecret = $this->enroll()->assertCreated()->json('device_secret');

        $device->refresh();
        $this->assertSame(DeviceStatus::Connecting, $device->status);
        $this->assertTrue($device->verifySecret(Secrets::hash($newSecret)));
        $this->assertFalse($device->verifySecret(Secrets::hash($oldSecret)));
        $this->assertSame('Sala', $device->name, 'a re-enrollment keeps what the panel recorded');

        $event = $device->events()->where('type', 'ENROLLED')->firstOrFail();
        $this->assertTrue($event->data['re_enrollment']);
        $this->assertDatabaseHas('device_events', ['device_id' => $device->id, 'type' => 'STATUS_CHANGED']);
    }

    public function test_a_blocked_device_cannot_enroll(): void
    {
        $device = Device::factory()->enrolled()->withStatus(DeviceStatus::Blocked)->create(['device_uid' => self::UID]);
        $device->revokeSecret();
        $device->save();

        $this->enroll()->assertForbidden()->assertExactJson(['error' => 'device_blocked']);
        $this->assertSame(DeviceAuthState::Revoked, $device->fresh()->auth_state);
    }

    public function test_re_enrollment_keeps_a_device_in_maintenance(): void
    {
        $device = Device::factory()->enrolled()->withStatus(DeviceStatus::Maintenance)->create(['device_uid' => self::UID]);
        $device->revokeSecret();
        $device->save();

        $this->enroll()->assertCreated();

        $this->assertSame(DeviceStatus::Maintenance, $device->fresh()->status);
    }

    public function test_a_removed_device_comes_back_as_a_new_one(): void
    {
        $device = Device::factory()->online()->create([
            'device_uid' => self::UID,
            'name' => 'Old house',
            'notes' => 'old note',
            'max_sessions' => 3,
        ]);
        $device->revokeSecret();
        $device->save();
        $device->delete();

        $this->enroll()->assertCreated();

        $device = $device->fresh();
        $this->assertFalse($device->trashed());
        $this->assertDatabaseCount('devices', 1);
        $this->assertNull($device->name);
        $this->assertNull($device->notes);
        $this->assertSame(8, $device->max_sessions);
        $this->assertTrue($device->events()->where('type', 'ENROLLED')->firstOrFail()->data['returned_after_removal']);
    }

    public function test_removing_a_device_through_the_panel_lets_it_come_back(): void
    {
        $secret = $this->enroll()->assertCreated()->json('device_secret');
        $device = Device::query()->firstOrFail();

        Sanctum::actingAs(User::factory()->operator()->create());
        $this->deleteJson("/api/v1/admin/devices/{$device->id}")->assertNoContent();

        $this->heartbeat($secret)->assertUnauthorized();
        $this->enroll()->assertCreated();
        $this->assertFalse($device->fresh()->trashed());
    }

    public function test_rejects_a_mac_that_does_not_match_the_uid(): void
    {
        $payload = $this->payload();
        $payload['mac'] = '11:22:33:44:55:66';

        $this->postJson('/api/v1/device/enroll', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mac');
    }

    public function test_rejects_a_malformed_uid(): void
    {
        $payload = $this->payload();
        $payload['device_uid'] = 'esp32-a1b2c3d4e5f6';

        $this->postJson('/api/v1/device/enroll', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('device_uid');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $key = self::KEY, string $uid = self::UID): array
    {
        return [
            'enroll_key' => $key,
            'device_uid' => $uid,
            'mac' => implode(':', str_split(substr($uid, 6), 2)),
            'chip_model' => 'ESP32-S3',
            'chip_revision' => 2,
            'firmware_version' => '0.1.0',
        ];
    }

    private function enroll(string $key = self::KEY, string $uid = self::UID): TestResponse
    {
        return $this->postJson('/api/v1/device/enroll', $this->payload($key, $uid));
    }

    private function heartbeat(string $secret): TestResponse
    {
        return $this->withHeaders(['X-Device-Uid' => self::UID, 'Authorization' => "Bearer {$secret}"])
            ->postJson('/api/v1/device/heartbeat', ['seq' => 1]);
    }
}
