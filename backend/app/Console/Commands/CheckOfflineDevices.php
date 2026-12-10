<?php

namespace App\Console\Commands;

use App\Enums\DeviceStatus;
use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Marks ONLINE devices that missed `offline_after_missed_heartbeats` heartbeats
 * as OFFLINE. Scheduled every 30 s (routes/console.php).
 */
class CheckOfflineDevices extends Command
{
    protected $signature = 'devices:check-offline';

    protected $description = 'Mark ONLINE devices that stopped sending heartbeats as OFFLINE';

    public function handle(): int
    {
        // Cheap pre-filter with the smallest possible window (10 s interval);
        // each candidate is then checked against its own interval.
        $minWindow = 10 * max(1, (int) config('rg.devices.offline_after_missed_heartbeats'));
        $marked = 0;

        Device::query()
            ->where('status', DeviceStatus::Online->value)
            ->where(fn ($q) => $q->whereNull('last_heartbeat_at')->orWhere('last_heartbeat_at', '<', now()->subSeconds($minWindow)))
            ->chunkById(200, function (Collection $devices) use (&$marked): void {
                foreach ($devices as $device) {
                    if (! $device->isHeartbeatFresh() && $this->markOffline($device)) {
                        $marked++;
                    }
                }
            });

        $this->info("{$marked} device(s) marked OFFLINE.");

        return self::SUCCESS;
    }

    /**
     * Conditional update: if a heartbeat arrived after we loaded the device,
     * last_heartbeat_at no longer matches and nothing changes.
     */
    private function markOffline(Device $device): bool
    {
        $now = now();
        $updated = Device::query()
            ->whereKey($device->id)
            ->where('status', DeviceStatus::Online->value)
            ->where('last_heartbeat_at', $device->last_heartbeat_at)
            ->update([
                'status' => DeviceStatus::Offline->value,
                'status_changed_at' => $now,
                'updated_at' => $now,
            ]);

        if ($updated === 0) {
            return false;
        }

        $device->status = DeviceStatus::Offline;
        $device->recordStatusChange(DeviceStatus::Online, data: [
            'reason' => 'missed_heartbeats',
            'last_heartbeat_at' => $device->last_heartbeat_at?->toIso8601ZuluString(),
        ]);

        return true;
    }
}
