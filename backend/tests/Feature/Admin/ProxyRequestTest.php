<?php

namespace Tests\Feature\Admin;

use App\Models\Client;
use App\Models\Device;
use App\Models\ProxyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin side of the proxy-request flow: a client's request shows up for
 * operators, who approve it by allocating a proxy (which marks it approved) or
 * deny it.
 */
class ProxyRequestTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    /** @return array{client: Client, uuid: string} */
    private function registerAndRequest(int $gb = 100, string $mode = 'FIXED'): array
    {
        $uuid = $this->postJson('/api/v1/client/register')->assertCreated()->json('data.uuid');
        $client = Client::firstOrFail();
        $this->withToken($uuid)->postJson('/api/v1/client/proxy-request', ['gb' => $gb, 'exit_mode' => $mode])->assertCreated();

        return ['client' => $client, 'uuid' => $uuid];
    }

    public function test_pending_request_is_listed_for_operators(): void
    {
        ['client' => $client] = $this->registerAndRequest(100, 'FIXED');
        Sanctum::actingAs(User::factory()->operator()->create());

        $this->getJson('/api/v1/admin/clients')->assertOk()
            ->assertJsonPath('data.0.pending_request.gb', 100)
            ->assertJsonPath('data.0.pending_request.exit_mode', 'FIXED');
    }

    public function test_operator_denies_a_request_with_a_reason(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->registerAndRequest();
        $operator = User::factory()->operator()->create();
        $request = $client->proxyRequests()->firstOrFail();

        Sanctum::actingAs($operator);
        $this->postJson("/api/v1/admin/proxy-requests/{$request->id}/deny", ['reason' => 'Out of capacity'])
            ->assertOk()->assertJsonPath('data.status', 'DENIED');

        $request->refresh();
        $this->assertSame(ProxyRequest::STATUS_DENIED, $request->status);
        $this->assertSame('Out of capacity', $request->reason);
        $this->assertSame($operator->id, $request->decided_by);

        // The client sees the decision and may request again.
        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.request.can_request', true)
            ->assertJsonPath('data.request.denied.reason', 'Out of capacity');
    }

    public function test_denying_an_already_decided_request_conflicts(): void
    {
        ['client' => $client] = $this->registerAndRequest();
        $request = $client->proxyRequests()->firstOrFail();
        $request->update(['status' => ProxyRequest::STATUS_DENIED]);

        Sanctum::actingAs(User::factory()->operator()->create());
        $this->postJson("/api/v1/admin/proxy-requests/{$request->id}/deny")->assertStatus(409);
    }

    public function test_allocating_a_proxy_approves_the_pending_request(): void
    {
        ['client' => $client, 'uuid' => $uuid] = $this->registerAndRequest(5, 'FIXED');
        $device = Device::factory()->online()->create();

        Sanctum::actingAs(User::factory()->operator()->create());
        $this->postJson('/api/v1/admin/proxy-accounts', [
            'description' => 'Approved request',
            'client_id' => $client->id,
            'selection_mode' => 'FIXED',
            'fixed_device_id' => $device->id,
            'max_total_bytes' => self::GB,
        ])->assertCreated();

        $this->assertSame(ProxyRequest::STATUS_APPROVED, $client->proxyRequests()->firstOrFail()->status);

        // The client now has a usable proxy and cannot request another.
        $this->withToken($uuid)->getJson('/api/v1/client/me')->assertOk()
            ->assertJsonPath('data.allocated', true)
            ->assertJsonPath('data.request.can_request', false);
    }
}
