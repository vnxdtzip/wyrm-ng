<?php

namespace Tests\Feature\Console;

use App\Models\Device;
use App\Services\Geo\GeoLocation;
use App\Services\Geo\GeoLocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GeoRefreshDevicesTest extends TestCase
{
    use RefreshDatabase;

    private function fakeGeo(): void
    {
        $this->app->instance(GeoLocator::class, new class implements GeoLocator
        {
            public function locate(string $ip): GeoLocation
            {
                return new GeoLocation('BR', 'São Paulo', 'Campinas', -22.9, -47.06, 'Example Telecom');
            }
        });
    }

    private function deviceAt(string $ip): Device
    {
        $device = Device::factory()->create();
        $device->forceFill([
            'public_ip' => $ip,
            'geo_country' => null, 'geo_region' => null, 'geo_city' => null,
            'geo_latitude' => null, 'geo_longitude' => null, 'geo_asn_org' => null,
        ])->save();
        $device->ipHistory()->create([
            'public_ip' => $ip,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'heartbeat_count' => 1,
        ]);

        return $device;
    }

    public function test_it_resolves_devices_missing_a_location(): void
    {
        $this->fakeGeo();
        $device = $this->deviceAt('187.84.241.140');

        $this->artisan('rg:geo-refresh')->assertSuccessful();

        $device->refresh();
        $this->assertSame('BR', $device->geo_country);
        $this->assertSame('Campinas', $device->geo_city);
        $this->assertSame('Example Telecom', $device->geo_asn_org);
        $this->assertEqualsWithDelta(-22.9, (float) $device->geo_latitude, 0.0001);
        $this->assertDatabaseHas('device_ip_history', ['device_id' => $device->id, 'geo_city' => 'Campinas']);
    }

    public function test_it_targets_a_single_device_by_uid(): void
    {
        $this->fakeGeo();
        $wanted = $this->deviceAt('187.84.241.140');
        $other = $this->deviceAt('200.100.50.25');

        $this->artisan('rg:geo-refresh', ['device_uid' => $wanted->device_uid])->assertSuccessful();

        $this->assertSame('Campinas', $wanted->refresh()->geo_city);
        $this->assertNull($other->refresh()->geo_city);
    }
}
