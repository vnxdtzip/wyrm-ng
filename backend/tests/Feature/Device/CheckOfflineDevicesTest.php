<?php

namespace Tests\Feature\Device;

use App\Enums\DeviceStatus;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * devices:check-offline — ONLINE → OFFLINE after 3 missed heartbeats.
 */
class CheckOfflineDevicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_marks_a_silent_device_offline_and_logs_the_reason(): void
    {
        $device = Device::factory()->online()->create(); // interval 30 s => offline after 90 s

        $this->travel(91)->seconds();
        $this->artisan('devices:check-offline')->expectsOutputToContain('1 device(s) marked OFFLINE')->assertSuccessful();

        $device->refresh();
        $this->assertSame(DeviceStatus::Offline, $device->status);
        $event = $device->events()->where('type', 'STATUS_CHANGED')->firstOrFail();
        $this->assertSame(['ONLINE', 'OFFLINE', 'missed_heartbeats'], [$event->data['from'], $event->data['to'], $event->data['reason']]);
    }

    public function test_keeps_a_reporting_device_online(): void
    {
        $device = Device::factory()->online()->create();

        $this->travel(60)->seconds();
        $this->artisan('devices:check-offline')->assertSuccessful();

        $this->assertSame(DeviceStatus::Online, $device->fresh()->status);
    }

    public function test_respects_each_device_interval(): void
    {
        $slow = Device::factory()->online()->create(['heartbeat_interval' => 60]); // offline after 180 s

        $this->travel(100)->seconds();
        $this->artisan('devices:check-offline')->assertSuccessful();

        $this->assertSame(DeviceStatus::Online, $slow->fresh()->status);
    }

    public function test_ignores_devices_that_are_not_online(): void
    {
        $maintenance = Device::factory()->online()->withStatus(DeviceStatus::Maintenance)->create();

        $this->travel(1)->hours();
        $this->artisan('devices:check-offline')->assertSuccessful();

        $this->assertSame(DeviceStatus::Maintenance, $maintenance->fresh()->status);
    }
}
