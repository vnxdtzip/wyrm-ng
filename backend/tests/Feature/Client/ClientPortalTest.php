<?php

namespace Tests\Feature\Client;

use App\Models\Client;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxySession;
use App\Models\ProxyUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Self-service client portal (/app): UUID registration, UUID bearer auth, the
 * client-scoped account/usage/sessions endpoints, and the proxy-request flow.
 */
class ClientPortalTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    /** @return array{client: Client, uuid: string} */
    private function register(): array
    {
        $res = $this->postJson('/api/v1/client/register')->assertCreated();
        $uuid = $res->json('data.uuid');
        $client = Client::where('public_ref', $res->json('data.public_ref'))->firstOrFail();

        return ['client' => $client, 'uuid' => $uuid];
    }

    private function allocate(Client $client, array $attrs = []): ProxyAccount
    {
        return ProxyAccount::factory()->create(array_merge([
            'client_id' => $client->id,
            'username' => 'rg_test1',
            'max_total_bytes' => self::GB,
        ], $attrs));
    }

    public function test_config_is_public(): void
    {
        $this->getJson('/api/v1/client/config')->assertOk()
            ->assertJsonStructure(['data' => ['min_gb', 'max_gb', 'fetch_url']])
            ->assertJsonMissingPath('data.price_per_gb_btc');
    }

    public function test_registration_only_mints_a_key_and_starts_pending(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();

        $this->assertNotEmpty($uuid);
        $this->assertSame('PENDING', $client->status->value);
        $this->assertTrue($client->self_registered);
        // No plan is set at registration — that comes from a proxy request.
        $this->assertNull($client->exit_mode);
        $this->assertNull($client->desired_bytes);
        // The raw UUID is never stored; only its hash.
        $this->assertSame(hash('sha256', $uuid), $client->uuid_hash);
        $this->assertStringStartsWith('WYRM-', $client->public_ref);
        $this->assertDatabaseMissing('clients', ['name' => $uuid]);
    }

    public function test_me_requires_a_valid_uuid(): void
    {
        $this->getJson('/api/v1/client/me')->assertUnauthorized();
        $this->withToken('not-a-real-uuid')->getJson('/api/v1/client/me')->assertUnauthorized();
    }

    public function test_me_reports_unallocated_then_allocated_account(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();

        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.allocated', false)
            ->assertJsonPath('data.account', null)
            ->assertJsonPath('data.client.status', 'PENDING');

        $this->allocate($client, ['used_upload_bytes' => 100 * 1048576, 'used_download_bytes' => 100 * 1048576]);

        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.allocated', true)
            ->assertJsonPath('data.account.username', 'rg_test1')
            ->assertJsonPath('data.account.max_total_bytes', self::GB)
            ->assertJsonPath('data.alert.triggered', false);
    }

    public function test_usage_alert_triggers_at_eighty_percent(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();
        $this->allocate($client, ['used_upload_bytes' => 450 * 1048576, 'used_download_bytes' => 450 * 1048576]); // ~0.88 GB of 1

        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.alert.triggered', true);
    }

    public function test_credentials_rotation_returns_a_password_once(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();
        $this->withToken($uuid)->postJson('/api/v1/client/credentials')->assertStatus(409); // none allocated

        $this->allocate($client);
        $res = $this->withToken($uuid)->postJson('/api/v1/client/credentials')->assertOk()
            ->assertJsonStructure(['data' => ['username', 'password']]);
        $this->assertNotEmpty($res->json('data.password'));
    }

    public function test_sessions_are_scoped_to_the_clients_account(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();
        $account = $this->allocate($client);
        $device = Device::factory()->online()->create();
        ProxySession::factory()->closed(1000, 5000)->create([
            'proxy_account_id' => $account->id, 'device_id' => $device->id,
            'protocol' => 'HTTP', 'destination_host' => 'api.ipify.org',
        ]);
        // Another client's session must not leak.
        $other = $this->allocate(Client::factory()->create(), ['username' => 'rg_other']);
        ProxySession::factory()->closed(1, 1)->create([
            'proxy_account_id' => $other->id, 'device_id' => $device->id, 'protocol' => 'HTTP',
        ]);

        $this->withToken($uuid)->getJson('/api/v1/client/sessions')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.destination_host', 'api.ipify.org');
    }

    public function test_usage_returns_a_daily_series(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();
        $account = $this->allocate($client);
        $device = Device::factory()->online()->create();
        ProxyUsage::create([
            'proxy_account_id' => $account->id, 'device_id' => $device->id,
            'period_start' => now()->startOfHour(), 'period_end' => now()->startOfHour()->addHour(),
            'upload_bytes' => 1000, 'download_bytes' => 2000, 'total_bytes' => 3000,
            'session_count' => 1, 'duration_seconds' => 60,
        ]);

        $this->withToken($uuid)->getJson('/api/v1/client/usage')->assertOk()
            ->assertJsonCount(30, 'data.series')
            ->assertJsonPath('data.account.username', 'rg_test1');
    }

    public function test_proxy_request_validates_gb_and_exit_mode(): void
    {
        ['uuid' => $uuid] = $this->register();

        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => 1, 'exit_mode' => 'ROTATING'])->assertUnprocessable();
        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => 999999, 'exit_mode' => 'ROTATING'])->assertUnprocessable();
        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => 50, 'exit_mode' => 'WHATEVER'])->assertUnprocessable();
    }

    public function test_client_requests_a_proxy_and_it_shows_pending(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();

        // Nothing allocated and no request yet → the client may request.
        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.request.can_request', true)
            ->assertJsonPath('data.request.pending', null);

        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => 100, 'exit_mode' => 'FIXED'])
            ->assertCreated()
            ->assertJsonPath('data.gb', 100)
            ->assertJsonPath('data.exit_mode', 'FIXED')
            ->assertJsonPath('data.status', 'PENDING');

        // The request mirrors onto the client (for the admin plan column).
        $this->assertSame(100 * self::GB, $client->fresh()->desired_bytes);

        // me() now reports the pending request and refuses a new one.
        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.request.can_request', false)
            ->assertJsonPath('data.request.pending.gb', 100);

        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => 50, 'exit_mode' => 'ROTATING'])
            ->assertStatus(409);
    }

    public function test_client_cannot_request_while_a_usable_proxy_is_allocated(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();
        $this->allocate($client);

        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.request.can_request', false);
        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => 50, 'exit_mode' => 'ROTATING'])
            ->assertStatus(409);
    }

    public function test_client_can_request_again_once_the_allowance_is_used_up(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->register();
        $this->allocate($client, ['status' => 'LIMIT_REACHED']);

        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.request.can_request', true);
        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => 25, 'exit_mode' => 'ROTATING'])
            ->assertCreated();
    }
}
