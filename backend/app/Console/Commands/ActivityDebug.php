<?php

namespace App\Console\Commands;

use App\Models\ProxySession;
use App\Services\Geo\DestinationLocator;
use App\Services\Geo\GeoLocator;
use Illuminate\Console\Command;

/**
 * Explains, from the server, why the live map is or is not drawing arcs: it
 * mirrors LiveActivityController's logic and prints, per recent session, the
 * origin (device) and destination geo — and whether each would become an arc.
 */
class ActivityDebug extends Command
{
    protected $signature = 'rg:activity-debug {--minutes=10 : how far back to look}';

    protected $description = 'Diagnose the live activity map: recent sessions, origin/destination geo, arc count';

    public function handle(GeoLocator $geo, DestinationLocator $destinations): int
    {
        // 1. Can the backend reach the geolocation service at all?
        $probe = $geo->locate('8.8.8.8');
        $this->line('geo provider: '.(get_class($geo)));
        $this->line('outbound geo probe (8.8.8.8): '.($probe->latitude !== null
            ? "OK {$probe->latitude},{$probe->longitude} ({$probe->country})"
            : 'FAILED — the backend container cannot reach the geo API; destinations will not resolve'));

        // 2. Recent sessions (the window the map replays).
        $minutes = max(1, (int) $this->option('minutes'));
        $since = now()->subMinutes($minutes);
        $sessions = ProxySession::with('device')
            ->where('started_at', '>', $since)
            ->orderBy('started_at')
            ->limit(50)
            ->get();

        $this->newLine();
        $this->info("proxy_sessions started since {$since} UTC: {$sessions->count()}");
        if ($sessions->isEmpty()) {
            $this->warn('No recent sessions — generate proxy traffic while the map is open (an arc is a request as it happens).');

            return self::SUCCESS;
        }

        // 3. Per session, resolve origin + destination exactly as the endpoint does.
        $arcs = 0;
        foreach ($sessions as $s) {
            $d = $s->device;
            $hasOrigin = $d && $d->geo_latitude !== null && $d->geo_longitude !== null;
            $origin = $hasOrigin ? "{$d->geo_latitude},{$d->geo_longitude}" : 'MISSING (device has no geo)';

            $g = $destinations->locate((string) $s->destination_host);
            $dest = $g ? "{$g['lat']},{$g['lon']} ({$g['country']})" : 'MISSING (did not geolocate)';

            if ($hasOrigin && $g) {
                $arcs++;
            }

            $this->line(sprintf('  %s  origin=%s  ->  %s  dest=%s',
                $s->started_at->format('H:i:s'), $origin, $s->destination_host, $dest));
        }

        $this->newLine();
        $this->info("would draw {$arcs} arc(s) of {$sessions->count()} session(s)");

        return self::SUCCESS;
    }
}
