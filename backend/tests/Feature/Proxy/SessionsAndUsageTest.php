<?php

namespace Tests\Feature\Proxy;

use App\Models\Client;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxySession;
use App\Models\ProxyUsage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Global proxy sessions list (spec §7) and traffic accounting (spec §8) — the
 * two Phase 5 panel pages.
 */
class SessionsAndUsageTest extends TestCase
{
    use RefreshDatabase;

    private function seedSessions(): array
    {
        $client = Client::factory()->create(['name' => 'South Branch']);
        $account = ProxyAccount::factory()->create(['client_id' => $client->id, 'username' => 'rg_user1']);
        $device = Device::factory()->online()->create();

        $active = ProxySession::factory()->create([
            'proxy_account_id' => $account->id,
            'device_id' => $device->id,
            'protocol' => 'CONNECT',
            'destination_host' => 'example.com',
            'started_at' => now()->subMinutes(2),
        ]);
        $closed = ProxySession::factory()->closed(1000, 5000)->create([
            'proxy_account_id' => $account->id,
            'device_id' => $device->id,
            'protocol' => 'HTTP',
            'destination_host' => 'foo.test',
            'started_at' => now()->subMinutes(10),
        ]);

        return compact('client', 'account', 'device', 'active', 'closed');
    }

    public function test_sessions_list_filters_and_includes_relations(): void
    {
        Sanctum::actingAs(User::factory()->operator()->create());
        ['client' => $client, 'device' => $device] = $this->seedSessions();

        // Newest first, with account + client + device embedded.
        $this->getJson('/api/v1/admin/proxy-sessions')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.status', 'ACTIVE')
            ->assertJsonPath('data.0.account.username', 'rg_user1')
            ->assertJsonPath('data.0.account.client.name', 'South Branch')
            ->assertJsonPath('data.0.device.device_uid', $device->device_uid);

        $this->getJson('/api/v1/admin/proxy-sessions?status=ACTIVE')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.destination', 'example.com:443');
        $this->getJson('/api/v1/admin/proxy-sessions?protocol=HTTP')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'CLOSED');
        $this->getJson("/api/v1/admin/proxy-sessions?client_id={$client->id}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/proxy-sessions?q=foo')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.destination_host', 'foo.test');
    }

    public function test_sessions_summary_counts_last_24h(): void
    {
        Sanctum::actingAs(User::factory()->viewer()->create());
        $seed = $this->seedSessions();
        // An old closed session outside the 24h window must not count.
        ProxySession::factory()->closed(2000, 2000)->create([
            'proxy_account_id' => $seed['account']->id,
            'device_id' => $seed['device']->id,
            'started_at' => now()->subDays(3),
        ]);

        $this->getJson('/api/v1/admin/proxy-sessions/summary')->assertOk()
            ->assertJsonPath('data.active_sessions', 1)
            ->assertJsonPath('data.sessions_24h', 2)
            ->assertJsonPath('data.bytes_24h', 6000);
    }

    public function test_usage_aggregates_totals_series_and_tops(): void
    {
        Sanctum::actingAs(User::factory()->operator()->create());

        $clientA = Client::factory()->create(['name' => 'Cliente A']);
        $accountA = ProxyAccount::factory()->create(['client_id' => $clientA->id, 'username' => 'rg_a']);
        $accountB = ProxyAccount::factory()->create(['username' => 'rg_b']);
        $d1 = Device::factory()->online()->create();
        $d2 = Device::factory()->online()->create();

        $bucket = fn (array $a) => ProxyUsage::create(array_merge([
            'period_end' => $a['period_start'],
            'session_count' => 1,
            'duration_seconds' => 60,
        ], $a));

        $today = now()->startOfDay()->addHours(10);
        $yesterday = now()->subDay()->startOfDay()->addHours(10);

        $bucket(['proxy_account_id' => $accountA->id, 'device_id' => $d1->id, 'period_start' => $today, 'upload_bytes' => 100, 'download_bytes' => 400, 'total_bytes' => 500, 'session_count' => 2]);
        $bucket(['proxy_account_id' => $accountB->id, 'device_id' => $d2->id, 'period_start' => $today, 'upload_bytes' => 10, 'download_bytes' => 90, 'total_bytes' => 100, 'session_count' => 1]);
        $bucket(['proxy_account_id' => $accountA->id, 'device_id' => $d1->id, 'period_start' => $yesterday, 'upload_bytes' => 50, 'download_bytes' => 50, 'total_bytes' => 100, 'session_count' => 1]);

        $from = now()->subDay()->toDateString();
        $to = now()->toDateString();

        $response = $this->getJson("/api/v1/admin/proxy/usage?from={$from}&to={$to}")->assertOk()
            ->assertJsonPath('data.range.from', $from)
            ->assertJsonPath('data.range.to', $to)
            ->assertJsonPath('data.totals.total_bytes', 700)
            ->assertJsonPath('data.totals.upload_bytes', 160)
            ->assertJsonPath('data.totals.download_bytes', 540)
            ->assertJsonPath('data.totals.sessions', 4)
            // Series: one point per day in the window, oldest first.
            ->assertJsonCount(2, 'data.series')
            ->assertJsonPath('data.series.0.total_bytes', 100)
            ->assertJsonPath('data.series.1.total_bytes', 600)
            // Heaviest account first, with identity.
            ->assertJsonPath('data.by_account.0.account.username', 'rg_a')
            ->assertJsonPath('data.by_account.0.total_bytes', 600)
            ->assertJsonPath('data.by_account.0.account.client.name', 'Cliente A')
            ->assertJsonPath('data.by_account.1.total_bytes', 100)
            ->assertJsonPath('data.by_device.0.total_bytes', 600);

        $this->assertSame($d1->id, $response->json('data.by_device.0.device.id'));
    }

    public function test_usage_defaults_to_30_day_window(): void
    {
        Sanctum::actingAs(User::factory()->viewer()->create());

        $this->getJson('/api/v1/admin/proxy/usage')->assertOk()
            ->assertJsonCount(30, 'data.series')
            ->assertJsonPath('data.totals.total_bytes', 0);
    }
}
