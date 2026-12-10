<?php

namespace App\Services\Geo;

use Illuminate\Support\Facades\Cache;

/**
 * Resolves a proxy session's destination host to an approximate location, for
 * the live activity map. A host may be a hostname or a literal IP; hostnames
 * are resolved to an IP first. Results (including misses) are cached per host,
 * so DNS and the GeoIP lookup run at most once per host for a while.
 *
 * Accuracy and volume headroom come from the offline GeoLite2 databases (see
 * MaxMindGeoLocator); the free HTTP fallback is rate-limited and not suited to
 * per-request destination lookups.
 */
final class DestinationLocator
{
    public function __construct(private readonly GeoLocator $geo) {}

    /**
     * @return array{lat: float, lon: float, country: ?string, city: ?string}|null
     */
    public function locate(string $host): ?array
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return null;
        }

        return Cache::remember('destgeo:'.$host, now()->addHours(6), function () use ($host): ?array {
            $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : $this->resolve($host);
            if ($ip === null) {
                return null;
            }

            $loc = $this->geo->locate($ip);
            if ($loc->latitude === null || $loc->longitude === null) {
                return null;
            }

            return [
                'lat' => $loc->latitude,
                'lon' => $loc->longitude,
                'country' => $loc->country,
                'city' => $loc->city,
            ];
        });
    }

    /**
     * @param  list<string>  $hosts
     * @return array<string, array{lat: float, lon: float, country: ?string, city: ?string}|null>
     */
    public function locateMany(array $hosts): array
    {
        $out = [];
        foreach (array_unique($hosts) as $host) {
            $out[$host] = $this->locate($host);
        }

        return $out;
    }

    private function resolve(string $host): ?string
    {
        $ip = gethostbyname($host); // returns the input unchanged on failure
        if ($ip === $host || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        return $ip;
    }
}
