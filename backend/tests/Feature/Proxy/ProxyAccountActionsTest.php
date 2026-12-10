<?php

namespace Tests\Feature\Proxy;

use App\Enums\ProxyAccountStatus;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxySession;
use App\Models\User;
use App\Services\Gateway\GatewayControl;
use Database\Factories\ProxyAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeGatewayControl;
use Tests\TestCase;

class ProxyAccountActionsTest extends TestCase
{
    use RefreshDatabase;

    private FakeGatewayControl $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new FakeGatewayControl;
        $this->app->instance(GatewayControl::class, $this->gateway);
        Sanctum::actingAs(User::factory()->operator()->create());
    }

    private function url(ProxyAccount $account, string $action = ''): string
    {
        return "/api/v1/admin/proxy-accounts/{$account->id}".($action === '' ? '' : "/{$action}");
    }

    public function test_suspends_and_reactivates(): void
    {
        $account = ProxyAccount::factory()->create();

        $this->postJson($this->url($account, 'suspend'), ['reason' => 'Pagamento pendente', 'terminate_sessions' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUSPENDED')
            ->assertJsonPath('data.suspension_source', 'MANUAL')
            ->assertJsonPath('data.status_reason', 'Pagamento pendente');
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['action'] === 'SUSPENDED' && $m['terminate_sessions'] === true);

        // The scheduler never lifts a manual suspension.
        $this->artisan('proxy:enforce')->assertSuccessful();
        $this->assertSame(ProxyAccountStatus::Suspended, $account->fresh()->status);

        $this->postJson($this->url($account, 'reactivate'))
            ->assertOk()
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.suspension_source', null)
            ->assertJsonPath('data.status_reason', null);
        $this->postJson($this->url($account, 'reactivate'))->assertStatus(409);

        $this->assertDatabaseHas('proxy_audit_logs', ['proxy_account_id' => $account->id, 'action' => 'SUSPENDED']);
        $this->assertDatabaseHas('proxy_audit_logs', ['proxy_account_id' => $account->id, 'action' => 'REACTIVATED']);
    }

    public function test_reactivating_an_account_that_used_up_its_package_ends_it(): void
    {
        $account = ProxyAccount::factory()
            ->status(ProxyAccountStatus::Suspended)
            ->used(['used_upload_bytes' => 1024 ** 3])
            ->create(['max_total_bytes' => 1024 ** 3]);

        $this->postJson($this->url($account, 'reactivate'))->assertOk()->assertJsonPath('data.status', 'LIMIT_REACHED');
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['status'] === 'LIMIT_REACHED' && $m['terminate_sessions'] === true);
    }

    public function test_revoke_is_permanent_and_closes_sessions_in_the_gateway(): void
    {
        $account = ProxyAccount::factory()->create();

        $this->postJson($this->url($account, 'revoke'), ['reason' => 'Contrato encerrado'])
            ->assertOk()
            ->assertJsonPath('data.status', 'REVOKED');
        $this->assertNotNull($account->fresh()->revoked_at);
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['action'] === 'REVOKED' && $m['terminate_sessions'] === true);

        foreach (['reactivate', 'suspend', 'credentials/rotate'] as $action) {
            $this->postJson($this->url($account, $action))->assertStatus(409);
        }
        $this->patchJson($this->url($account), ['description' => 'x'])->assertStatus(409);
        $this->assertSame(ProxyAccountStatus::Revoked, $account->fresh()->status);
    }

    public function test_an_account_that_used_up_its_package_can_never_be_used_again(): void
    {
        $account = ProxyAccount::factory()
            ->status(ProxyAccountStatus::LimitReached)
            ->used(['used_upload_bytes' => 600 * 1024 ** 2, 'used_download_bytes' => 600 * 1024 ** 2])
            ->create(['max_total_bytes' => 1024 ** 3]);

        foreach (['reactivate', 'suspend', 'revoke', 'credentials/rotate'] as $action) {
            $this->postJson($this->url($account, $action))->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'data allowance'));
        }
        $this->patchJson($this->url($account), ['max_total_bytes' => 5 * 1024 ** 3])->assertStatus(409);
        $this->postJson($this->url($account, 'renew'), ['extend_minutes' => 60])->assertNotFound();
        $this->postJson($this->url($account, 'reset-usage'))->assertNotFound();

        $this->artisan('proxy:enforce')->assertSuccessful();
        $this->assertSame(ProxyAccountStatus::LimitReached, $account->fresh()->status);

        // Only removal is left.
        $this->deleteJson($this->url($account))->assertNoContent();
    }

    public function test_rotating_credentials_invalidates_the_old_ones(): void
    {
        $account = ProxyAccount::factory()->create();
        $oldUsername = $account->username;

        $response = $this->postJson($this->url($account, 'credentials/rotate'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $newUsername = $response->json('credentials.username');
        $newPassword = $response->json('credentials.password');

        $fresh = $account->fresh();
        $this->assertNotSame($oldUsername, $newUsername);
        $this->assertSame($newUsername, $fresh->username);
        $this->assertTrue(Hash::check($newPassword, $fresh->password_hash));
        $this->assertFalse(Hash::check(ProxyAccountFactory::PASSWORD, $fresh->password_hash));
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['action'] === 'CREDENTIALS_ROTATED'
            && $m['usernames'] === [$oldUsername, $newUsername]
            && $m['terminate_sessions'] === true);

        $kept = $this->postJson($this->url($account, 'credentials/rotate'), ['keep_username' => true, 'terminate_sessions' => false])
            ->assertOk();
        $this->assertSame($newUsername, $kept->json('credentials.username'));
        $this->assertNotSame($newPassword, $kept->json('credentials.password'));
    }

    public function test_terminate_sessions_is_sent_to_the_gateway(): void
    {
        $account = ProxyAccount::factory()->create();
        ProxySession::factory()->count(2)->create(['proxy_account_id' => $account->id]);
        $closed = ProxySession::factory()->closed()->create(['proxy_account_id' => $account->id]);
        $active = ProxySession::factory()->create(['proxy_account_id' => $account->id]);

        $this->postJson($this->url($account, 'sessions/terminate'))
            ->assertStatus(202)
            ->assertJsonPath('active_sessions', 3);
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['action'] === 'SESSIONS_TERMINATED' && $m['terminate_sessions']);

        $this->postJson("/api/v1/admin/proxy-sessions/{$active->id}/terminate")->assertStatus(202);
        $this->gateway->assertPublished('session.terminate', fn ($m) => $m['session_id'] === $active->id);
        $this->postJson("/api/v1/admin/proxy-sessions/{$closed->id}/terminate")->assertStatus(409);
    }

    public function test_update_changes_configuration_and_the_package_size(): void
    {
        $account = ProxyAccount::factory()
            ->used(['used_upload_bytes' => 200 * 1024 ** 2, 'used_download_bytes' => 0])
            ->create(['max_total_bytes' => 1024 ** 3]);

        // The package cannot go down to what was already used.
        $this->patchJson($this->url($account), ['max_total_bytes' => 200 * 1024 ** 2])
            ->assertUnprocessable()->assertJsonValidationErrors('max_total_bytes');
        $this->patchJson($this->url($account), ['max_total_bytes' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('max_total_bytes');

        $this->patchJson($this->url($account), ['max_total_bytes' => 5 * 1024 ** 3, 'protocols' => ['SOCKS5']])
            ->assertOk()
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.limits.max_total_bytes', 5 * 1024 ** 3)
            ->assertJsonPath('data.usage.remaining_bytes', 5 * 1024 ** 3 - 200 * 1024 ** 2)
            ->assertJsonPath('data.protocols', ['SOCKS5']);
        $this->assertDatabaseHas('proxy_audit_logs', ['proxy_account_id' => $account->id, 'action' => 'UPDATED']);

        $this->patchJson($this->url($account), ['password_length' => 30])->assertUnprocessable();
    }

    public function test_switching_a_pool_account_to_fixed_requires_a_serviceable_device(): void
    {
        $account = ProxyAccount::factory()->create();
        $device = Device::factory()->online()->create();

        $this->patchJson($this->url($account), ['selection_mode' => 'FIXED'])
            ->assertUnprocessable()->assertJsonValidationErrors('fixed_device_id');
        $this->patchJson($this->url($account), ['selection_mode' => 'FIXED', 'fixed_device_id' => $device->id, 'offline_policy' => 'SUSPEND'])
            ->assertOk()
            ->assertJsonPath('data.fixed_device.id', $device->id)
            ->assertJsonPath('data.offline_policy', 'SUSPEND')
            ->assertJsonPath('data.pool', null);
    }

    public function test_delete_revokes_and_soft_deletes(): void
    {
        $account = ProxyAccount::factory()->create();

        $this->deleteJson($this->url($account))->assertNoContent();
        $this->getJson($this->url($account))->assertNotFound();

        $trashed = ProxyAccount::withTrashed()->findOrFail($account->id);
        $this->assertSame(ProxyAccountStatus::Revoked, $trashed->status);
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['action'] === 'DELETED' && $m['terminate_sessions']);
    }

    public function test_history_endpoints(): void
    {
        $account = ProxyAccount::factory()->create();
        $device = Device::factory()->online()->create();
        ProxySession::factory()->closed(100, 900)->create(['proxy_account_id' => $account->id, 'device_id' => $device->id]);
        ProxySession::factory()->create(['proxy_account_id' => $account->id, 'device_id' => $device->id]);
        $account->usage()->create([
            'device_id' => $device->id,
            'period_start' => now()->startOfHour(),
            'period_end' => now()->startOfHour()->addHour(),
            'upload_bytes' => 100, 'download_bytes' => 900, 'total_bytes' => 1000,
            'session_count' => 1, 'duration_seconds' => 300,
        ]);
        $this->postJson($this->url($account, 'suspend'))->assertOk();

        $this->getJson($this->url($account, 'sessions'))->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($this->url($account, 'sessions').'?status=active')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.destination', 'example.com:443');
        $this->getJson($this->url($account, 'usage'))->assertOk()
            ->assertJsonPath('data.totals.total_bytes', 1000)
            ->assertJsonPath('data.by_device.0.device.device_uid', $device->device_uid);
        $this->getJson($this->url($account, 'audit'))->assertOk()
            ->assertJsonPath('data.0.action', 'SUSPENDED');
        $this->getJson($this->url($account))->assertOk()->assertJsonPath('data.usage.active_sessions', 1);
    }
}
