<?php

namespace Tests\Feature\Proxy;

use App\Enums\DeviceStatus;
use App\Enums\OfflinePolicy;
use App\Enums\ProxyAccountStatus;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Services\Gateway\GatewayControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeGatewayControl;
use Tests\TestCase;

class EnforceProxyAccountsTest extends TestCase
{
    use RefreshDatabase;

    private FakeGatewayControl $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new FakeGatewayControl;
        $this->app->instance(GatewayControl::class, $this->gateway);
    }

    public function test_ends_accounts_that_used_up_their_data_package(): void
    {
        $usedUp = ProxyAccount::factory()->used(['used_upload_bytes' => 60, 'used_download_bytes' => 40])->create(['max_total_bytes' => 100]);
        $over = ProxyAccount::factory()->used(['used_download_bytes' => 150])->create(['max_total_bytes' => 100]);
        $below = ProxyAccount::factory()->used(['used_upload_bytes' => 99])->create(['max_total_bytes' => 100]);
        // Sessions left open after a manual suspension can still use up the package.
        $suspended = ProxyAccount::factory()->status(ProxyAccountStatus::Suspended)
            ->used(['used_download_bytes' => 100])->create(['max_total_bytes' => 100]);

        $this->artisan('proxy:enforce')->assertSuccessful();

        foreach ([$usedUp, $over, $suspended] as $account) {
            $this->assertSame(ProxyAccountStatus::LimitReached, $account->fresh()->status);
            $this->assertSame('data_exhausted', $account->fresh()->status_reason);
            $this->assertNull($account->fresh()->suspension_source);
        }
        $this->assertSame(ProxyAccountStatus::Active, $below->fresh()->status);
        $this->assertDatabaseHas('proxy_audit_logs', ['proxy_account_id' => $usedUp->id, 'action' => 'LIMIT_REACHED', 'performed_by' => null]);
        // Sessions are always closed when the package ends.
        $this->gateway->assertPublished('account.changed', fn ($m) => $m['account_id'] === $usedUp->id
            && $m['status'] === 'LIMIT_REACHED' && $m['terminate_sessions'] === true);

        // Final and idempotent: nothing moves it again.
        $this->gateway->messages = [];
        $this->artisan('proxy:enforce')->assertSuccessful();
        $this->gateway->assertNothingPublished();
    }

    public function test_accounts_have_no_time_validity(): void
    {
        $account = ProxyAccount::factory()->create(['max_total_bytes' => 1024 ** 3]);

        $this->travel(3)->years();
        $this->artisan('proxy:enforce')->assertSuccessful();

        $this->assertSame(ProxyAccountStatus::Active, $account->fresh()->status);
        $this->gateway->assertNothingPublished();
    }

    public function test_fixed_account_follows_its_device_when_the_policy_is_suspend(): void
    {
        $device = Device::factory()->online()->create();
        $suspend = ProxyAccount::factory()->fixed($device)->create(['offline_policy' => OfflinePolicy::Suspend]);
        $reject = ProxyAccount::factory()->fixed($device)->create(['offline_policy' => OfflinePolicy::Reject]);

        $device->forceFill(['status' => DeviceStatus::Offline])->save();
        $this->artisan('proxy:enforce')->assertSuccessful();

        $fresh = $suspend->fresh();
        $this->assertSame(ProxyAccountStatus::Suspended, $fresh->status);
        $this->assertSame('DEVICE', $fresh->suspension_source->value);
        $this->assertSame(ProxyAccountStatus::Active, $reject->fresh()->status, 'REJECT keeps the account active; the gateway refuses logins.');
        $this->assertDatabaseHas('proxy_audit_logs', ['proxy_account_id' => $suspend->id, 'action' => 'DEVICE_UNAVAILABLE']);

        // No migration to another device: the account waits for its own device.
        Device::factory()->online()->create();
        $this->artisan('proxy:enforce')->assertSuccessful();
        $this->assertSame(ProxyAccountStatus::Suspended, $suspend->fresh()->status);

        $device->forceFill(['status' => DeviceStatus::Online])->save();
        $this->artisan('proxy:enforce')->assertSuccessful();
        $this->assertSame(ProxyAccountStatus::Active, $suspend->fresh()->status);
        $this->assertNull($suspend->fresh()->suspension_source);
        $this->assertDatabaseHas('proxy_audit_logs', ['proxy_account_id' => $suspend->id, 'action' => 'DEVICE_AVAILABLE']);
    }

    public function test_blocked_device_or_deleted_device_suspends_the_fixed_account(): void
    {
        $blocked = Device::factory()->online()->create();
        $deleted = Device::factory()->online()->create();
        $a = ProxyAccount::factory()->fixed($blocked)->create(['offline_policy' => OfflinePolicy::Suspend]);
        $b = ProxyAccount::factory()->fixed($deleted)->create(['offline_policy' => OfflinePolicy::Suspend]);

        $blocked->forceFill(['status' => DeviceStatus::Blocked])->save();
        $deleted->delete();
        $this->artisan('proxy:enforce')->assertSuccessful();

        $this->assertSame(ProxyAccountStatus::Suspended, $a->fresh()->status);
        $this->assertSame(ProxyAccountStatus::Suspended, $b->fresh()->status);
    }

    public function test_leaves_revoked_and_manually_suspended_accounts_alone(): void
    {
        $revoked = ProxyAccount::factory()->status(ProxyAccountStatus::Revoked)->used(['used_upload_bytes' => 2 * 1024 ** 3])->create();
        $suspended = ProxyAccount::factory()->status(ProxyAccountStatus::Suspended)->create();

        $this->artisan('proxy:enforce')->assertSuccessful();

        $this->assertSame(ProxyAccountStatus::Revoked, $revoked->fresh()->status);
        $this->assertSame(ProxyAccountStatus::Suspended, $suspended->fresh()->status);
        $this->gateway->assertNothingPublished();
    }
}
