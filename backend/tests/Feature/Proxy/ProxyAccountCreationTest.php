<?php

namespace Tests\Feature\Proxy;

use App\Enums\DeviceStatus;
use App\Enums\ProxyAccountStatus;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxyAuditLog;
use App\Models\User;
use App\Services\Gateway\GatewayControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGatewayControl;
use Tests\TestCase;

class ProxyAccountCreationTest extends TestCase
{
    use RefreshDatabase;

    private FakeGatewayControl $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new FakeGatewayControl;
        $this->app->instance(GatewayControl::class, $this->gateway);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixedPayload(Device $device, array $overrides = []): array
    {
        return array_merge([
            'description' => 'Test client',
            'selection_mode' => 'FIXED',
            'fixed_device_id' => $device->id,
            'protocols' => ['SOCKS5', 'HTTP'],
            'max_total_bytes' => 1024 ** 3,
        ], $overrides);
    }

    public function test_creates_a_fixed_account_and_shows_the_password_only_once(): void
    {
        $device = Device::factory()->online()->create();
        $operator = User::factory()->operator()->create();
        Sanctum::actingAs($operator);

        $response = $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device))
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.selection_mode', 'FIXED')
            ->assertJsonPath('data.fixed_device.device_uid', $device->device_uid)
            ->assertJsonPath('data.protocols', ['HTTP', 'SOCKS5'])
            ->assertJsonPath('data.offline_policy', 'REJECT')
            ->assertJsonPath('data.pool', null)
            ->assertJsonPath('data.created_by', $operator->name)
            ->assertJsonPath('data.limits.max_total_bytes', 1024 ** 3)
            ->assertJsonPath('data.usage.remaining_bytes', 1024 ** 3)
            ->assertJsonMissingPath('data.validity')
            ->assertJsonMissingPath('data.password_hash');

        $username = $response->json('credentials.username');
        $password = $response->json('credentials.password');
        $this->assertMatchesRegularExpression('/^rg_[a-z0-9]{10}$/', $username);
        $this->assertSame(24, strlen($password));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', $password);

        $account = ProxyAccount::firstOrFail();
        $this->assertSame($username, $account->username);
        $this->assertTrue(Hash::check($password, $account->password_hash));
        $this->assertStringStartsWith('$2y$', $account->password_hash);
        $this->assertSame(1024 ** 3, $account->max_total_bytes);

        // Never again: not in the detail nor in the list.
        $this->getJson("/api/v1/admin/proxy-accounts/{$account->id}")
            ->assertOk()
            ->assertJsonMissingPath('credentials')
            ->assertDontSee($password);
        $this->getJson('/api/v1/admin/proxy-accounts')->assertOk()->assertDontSee($password);

        $this->assertDatabaseHas('proxy_audit_logs', ['proxy_account_id' => $account->id, 'action' => 'CREATED', 'performed_by' => $operator->id]);
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['action'] === 'CREATED' && $m['usernames'] === [$username]);
    }

    public function test_password_length_and_symbols_are_configurable(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $password = $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, [
            'password_length' => 40,
            'password_symbols' => true,
        ]))->assertCreated()->json('credentials.password');

        $this->assertSame(40, strlen($password));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._~-]+$/', $password);

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, ['password_length' => 8]))
            ->assertUnprocessable()->assertJsonValidationErrors('password_length');
    }

    public function test_fixed_device_must_be_able_to_serve_now(): void
    {
        Sanctum::actingAs(User::factory()->operator()->create());
        $offline = Device::factory()->online()->withStatus(DeviceStatus::Offline)->create();
        $maintenance = Device::factory()->online()->withStatus(DeviceStatus::Maintenance)->create();
        $pending = Device::factory()->create();

        foreach ([$offline, $maintenance, $pending] as $device) {
            $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('fixed_device_id');
        }
        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($offline, ['fixed_device_id' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('fixed_device_id');

        $this->assertDatabaseCount('proxy_accounts', 0);
    }

    public function test_creates_a_pool_account_with_selected_devices_and_sticky_sessions(): void
    {
        [$a, $b] = Device::factory()->online()->count(2)->create();
        $offline = Device::factory()->online()->withStatus(DeviceStatus::Offline)->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $payload = [
            'selection_mode' => 'RANDOM_POOL',
            'pool_scope' => 'SELECTED',
            'device_ids' => [$a->id, $offline->id],
            'rotation_mode' => 'STICKY',
            'sticky_session_seconds' => 600,
            'max_sessions_per_device' => 2,
            'protocols' => ['CONNECT'],
            'max_total_bytes' => 100 * 1024 ** 2,
            'max_concurrent_sessions' => 5,
        ];

        $this->postJson('/api/v1/admin/proxy-accounts', array_merge($payload, ['sticky_session_seconds' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('sticky_session_seconds');
        $this->postJson('/api/v1/admin/proxy-accounts', array_merge($payload, ['device_ids' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors('device_ids');

        $this->postJson('/api/v1/admin/proxy-accounts', $payload)
            ->assertCreated()
            ->assertJsonPath('data.selection_mode', 'RANDOM_POOL')
            ->assertJsonPath('data.fixed_device', null)
            ->assertJsonPath('data.offline_policy', null)
            ->assertJsonPath('data.pool.scope', 'SELECTED')
            ->assertJsonPath('data.pool.rotation_mode', 'STICKY')
            ->assertJsonPath('data.pool.sticky_session_seconds', 600)
            ->assertJsonCount(2, 'data.pool.devices')
            ->assertJsonCount(0, 'data.pool.excluded_devices')
            ->assertJsonPath('data.limits.max_total_bytes', 100 * 1024 ** 2);

        $this->assertDatabaseHas('proxy_account_devices', ['device_id' => $a->id, 'enabled' => true]);
        $this->assertDatabaseMissing('proxy_account_devices', ['device_id' => $b->id]);
    }

    public function test_pool_over_all_devices_records_exclusions(): void
    {
        $excluded = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson('/api/v1/admin/proxy-accounts', [
            'selection_mode' => 'RANDOM_POOL',
            'excluded_device_ids' => [$excluded->id],
            'rotation_mode' => 'ROTATE',
            'sticky_session_seconds' => 900, // ignored outside STICKY
            'protocols' => ['HTTP', 'CONNECT', 'SOCKS5'],
            'max_total_bytes' => 5 * 1024 ** 3,
        ])->assertCreated()
            ->assertJsonPath('data.pool.scope', 'ALL')
            ->assertJsonPath('data.pool.rotation_mode', 'ROTATE')
            ->assertJsonPath('data.pool.sticky_session_seconds', null)
            ->assertJsonPath('data.pool.excluded_devices.0.id', $excluded->id);
    }

    public function test_the_data_package_is_required_and_bounded(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        // No unlimited accounts, not even for an ADMIN.
        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, ['max_total_bytes' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('max_total_bytes');
        $without = $this->fixedPayload($device);
        unset($without['max_total_bytes']);
        $this->postJson('/api/v1/admin/proxy-accounts', $without)
            ->assertUnprocessable()->assertJsonValidationErrors('max_total_bytes');
        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, ['max_total_bytes' => 1024]))
            ->assertUnprocessable()->assertJsonValidationErrors('max_total_bytes');
        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, ['max_total_bytes' => 101 * 1024 ** 4]))
            ->assertUnprocessable()->assertJsonValidationErrors('max_total_bytes');

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, ['max_total_bytes' => 50 * 1024 ** 3]))
            ->assertCreated()
            ->assertJsonPath('data.limits.max_total_bytes', 50 * 1024 ** 3);
    }

    public function test_time_settings_are_ignored(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, [
            'validity_minutes' => 60,
            'expires_at' => now()->addHour()->toIso8601String(),
            'max_session_seconds' => 600,
        ]))->assertCreated();

        $this->travel(2)->years();
        $this->artisan('proxy:enforce')->assertSuccessful();

        $this->assertSame(ProxyAccountStatus::Active, ProxyAccount::firstOrFail()->status);
    }

    public function test_validates_and_normalizes_the_destination_policy(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, [
            'destination_policy' => ['allowed_ports' => [443, 25]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('destination_policy.allowed_ports.1');

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, [
            'destination_policy' => ['allowed_hosts' => ['192.168.0.1']],
        ]))->assertUnprocessable()->assertJsonValidationErrors('destination_policy.allowed_hosts.0');

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, [
            'destination_policy' => ['allowed_hosts' => ['not a host']],
        ]))->assertUnprocessable()->assertJsonValidationErrors('destination_policy.allowed_hosts.0');

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, [
            'destination_policy' => [
                'allowed_ports' => [443, 8443],
                'allowed_hosts' => [' Example.COM ', '*.Example.org', '8.8.8.8', 'example.com'],
                'blocked_hosts' => [],
            ],
        ]))->assertCreated()
            ->assertJsonPath('data.destination_policy.allowed_ports', [443, 8443])
            ->assertJsonPath('data.destination_policy.allowed_hosts', ['example.com', '*.example.org', '8.8.8.8'])
            ->assertJsonPath('data.destination_policy.blocked_hosts', []);
    }

    public function test_initial_status_can_be_suspended(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device, ['status' => 'SUSPENDED']))
            ->assertCreated()
            ->assertJsonPath('data.status', 'SUSPENDED')
            ->assertJsonPath('data.suspension_source', 'MANUAL');
    }

    public function test_viewers_cannot_create_accounts(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->postJson('/api/v1/admin/proxy-accounts', $this->fixedPayload($device))->assertForbidden();
        $this->getJson('/api/v1/admin/proxy-accounts')->assertOk();
        $this->assertSame(0, ProxyAuditLog::count());
    }

    public function test_usernames_are_unique(): void
    {
        $device = Device::factory()->online()->create();
        Sanctum::actingAs(User::factory()->operator()->create());

        $usernames = collect(range(1, 5))->map(fn () => $this->postJson(
            '/api/v1/admin/proxy-accounts', $this->fixedPayload($device)
        )->assertCreated()->json('credentials.username'));

        $this->assertCount(5, $usernames->unique());
    }

    public function test_lists_and_filters_accounts(): void
    {
        $device = Device::factory()->online()->create();
        ProxyAccount::factory()->fixed($device)->create(['description' => 'Fixed store']);
        ProxyAccount::factory()->count(2)->create();
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->getJson('/api/v1/admin/proxy-accounts')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/admin/proxy-accounts?selection_mode=fixed')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/proxy-accounts?device_id={$device->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/proxy-accounts?q=STORE')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.usage.active_sessions', 0);
    }
}
