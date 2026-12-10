<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProxySession;
use App\Services\Geo\DestinationLocator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Live feed for the activity map: proxy sessions that started since the client's
 * last poll, each as an origin (the exit device's location) → destination (the
 * geolocated target host) pair. The panel polls this every couple of seconds and
 * animates an arc per new session (spec §7, threat-map view).
 */
class LiveActivityController extends Controller
{
    /** Never return more than this many events per poll. */
    private const MAX_EVENTS = 300;

    /**
     * Look-back on the first poll (no cursor): replay the recent requests so the
     * map shows activity the moment it opens, instead of only brand-new sessions
     * the viewer happens to catch live. After that the client sends a cursor and
     * gets only what started since.
     */
    private const DEFAULT_WINDOW_SECONDS = 120;

    public function __invoke(Request $request, DestinationLocator $destinations): JsonResponse
    {
        $request->validate(['since' => ['nullable', 'date']]);

        $now = now();
        $since = $request->filled('since')
            ? $request->date('since')
            : $now->copy()->subSeconds(self::DEFAULT_WINDOW_SECONDS);

        // Guard against a stale/huge window after the tab was hidden.
        if ($since->lt($now->copy()->subMinutes(5))) {
            $since = $now->copy()->subMinutes(5);
        }

        $sessions = ProxySession::query()
            ->with('device:id,name,device_uid,status,geo_country,geo_city,geo_latitude,geo_longitude')
            ->where('started_at', '>', $since)
            ->where('started_at', '<=', $now)
            ->orderBy('started_at')
            ->limit(self::MAX_EVENTS)
            ->get();

        $destGeo = $destinations->locateMany(
            $sessions->pluck('destination_host')->filter()->values()->all()
        );

        $events = $sessions->map(function (ProxySession $s) use ($destGeo): array {
            $device = $s->device;
            $dest = $destGeo[strtolower((string) $s->destination_host)] ?? null;

            return [
                'id' => $s->id,
                'started_at' => $s->started_at?->utc()->toIso8601ZuluString(),
                'protocol' => $s->protocol->value,
                'status' => $s->status->value,
                'bytes' => (int) $s->total_bytes,
                'origin' => $device && $device->geo_latitude !== null && $device->geo_longitude !== null ? [
                    'device_id' => $device->id,
                    'name' => $device->name ?: $device->device_uid,
                    'status' => $device->status->value,
                    'lat' => (float) $device->geo_latitude,
                    'lon' => (float) $device->geo_longitude,
                    'country' => $device->geo_country,
                ] : null,
                'dest' => $dest ? [
                    'host' => $s->destination_host,
                    'port' => $s->destination_port,
                    'lat' => $dest['lat'],
                    'lon' => $dest['lon'],
                    'country' => $dest['country'],
                    'city' => $dest['city'],
                ] : [
                    'host' => $s->destination_host,
                    'port' => $s->destination_port,
                    'lat' => null,
                    'lon' => null,
                    'country' => null,
                    'city' => null,
                ],
            ];
        })->all();

        return response()->json(['data' => [
            'server_time' => $now->utc()->toIso8601ZuluString(),
            'events' => $events,
        ]]);
    }
}
