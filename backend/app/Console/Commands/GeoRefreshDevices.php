<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\Geo\GeoLocator;
use Illuminate\Console\Command;

/**
 * Re-runs IP geolocation (coordinates + ASN) for devices using their stored
 * public IP. Normally the location is resolved automatically when a device's
 * IP changes; this command re-resolves it on demand — e.g. after enabling the
 * geolocation backend, or when a lookup failed transiently (the IP has not
 * changed since, so a heartbeat would not retry on its own).
 */
class GeoRefreshDevices extends Command
{
    protected $signature = 'rg:geo-refresh
        {device_uid? : Only this device (default: every device still missing a location)}
        {--all : Include devices that already have a location}';

    protected $description = 'Re-resolve coordinates and ASN for devices from their stored public IP';

    public function handle(GeoLocator $geo): int
    {
        $query = Device::query()->whereNotNull('public_ip');

        if ($uid = $this->argument('device_uid')) {
            $query->where('device_uid', $uid);
        } elseif (! $this->option('all')) {
            $query->whereNull('geo_country')->whereNull('geo_latitude');
        }

        $devices = $query->get();

        if ($devices->isEmpty()) {
            $this->info('No matching devices.');

            return self::SUCCESS;
        }

        $resolved = 0;

        foreach ($devices as $device) {
            $ip = (string) $device->public_ip;
            $location = $geo->locate($ip);

            $device->forceFill($location->toAttributes())->save();

            // Keep the current IP period in sync with the device row.
            $period = $device->ipHistory()->where('public_ip', $ip)->orderByDesc('id')->first();
            $period?->forceFill($location->toAttributes())->save();

            $known = $location->country !== null || $location->latitude !== null;
            $resolved += $known ? 1 : 0;

            $this->line(sprintf(
                '%-22s %-16s -> %s',
                $device->device_uid,
                $ip,
                $known
                    ? trim(($location->country ?? '?').' / '.($location->city ?? '?').' / '.($location->asnOrg ?? '?'))
                    : '<no location>',
            ));
        }

        $this->info(sprintf('Resolved %d of %d device(s).', $resolved, $devices->count()));

        return self::SUCCESS;
    }
}
