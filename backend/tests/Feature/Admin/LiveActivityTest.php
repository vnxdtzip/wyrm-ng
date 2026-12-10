<?php

namespace Tests\Feature\Admin;

use App\Models\Device;
use App\Models\ProxySession;
use App\Models\User;
use App\Services\Geo\GeoLocation;
use App\Services\Geo\GeoLocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LiveActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // Geolocate any destination IP deterministically (no DNS, no network).
        $this->app->instance(GeoLocator::class, new class implements GeoLocator
        {
            public function locate(string $ip): GeoLocation
            {
                return new GeoLocation('US', 'California', 'Mountain View', 37.42, -122.08, 'Example Net');
            }
        });

        Sanctum::actingAs(User::factory()->viewer()->create());
    }

    private function locatedDevice(): Device
    {
        $device = Device::factory()->online()->create(['name' => 'Sala']);
        $device->forceFill(['geo_latitude' => -22.9, 'geo_longitude' => -47.06, 'geo_country' => 'BR'])->save();

        return $device;
    }

    public function test_it_returns_recent_sessions_as_origin_destination_pairs(): void
    {
        $device = $this->locatedDevice();
        ProxySession::factory()->create([
            'device_id' => $device->id,
            'destination_host' => '8.8.8.8',
            'destination_port' => 443,
            'started_at' => now()->subSeconds(5),
        ]);

        $res = $this->getJson('/api/v1/admin/activity/live')->assertOk();

        $res->assertJsonCount(1, 'data.events');
        $res->assertJsonPath('data.events.0.origin.country', 'BR');
        $res->assertJsonPath('data.events.0.origin.lat', -22.9);
        $res->assertJsonPath('data.events.0.dest.host', '8.8.8.8');
        $res->assertJsonPath('data.events.0.dest.country', 'US');
        $res->assertJsonPath('data.events.0.dest.lat', 37.42);
        $this->assertNotNull($res->json('data.server_time'));
    }

    public function test_it_excludes_sessions_older_than_the_window(): void
    {
        $device = $this->locatedDevice();
        ProxySession::factory()->create([
            'device_id' => $device->id,
            'destination_host' => '8.8.8.8',
            'started_at' => now()->subHour(),
        ]);

        $this->getJson('/api/v1/admin/activity/live')->assertOk()->assertJsonCount(0, 'data.events');
    }

    public function test_it_honours_the_since_cursor(): void
    {
        $device = $this->locatedDevice();
        ProxySession::factory()->create([
            'device_id' => $device->id,
            'destination_host' => '8.8.8.8',
            'started_at' => now()->subSeconds(30),
        ]);

        // A cursor 10 s ago excludes the 30 s-old session.
        $cursor = now()->subSeconds(10)->utc()->toIso8601ZuluString();
        $this->getJson('/api/v1/admin/activity/live?since='.$cursor)
            ->assertOk()
            ->assertJsonCount(0, 'data.events');
    }
}
