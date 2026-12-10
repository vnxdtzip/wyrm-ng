<?php

namespace App\Services\Geo;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Looks a public IP up through a free, no-signup HTTP geolocation service
 * (ipwho.is by default). Used when no offline GeoLite2 database is configured.
 *
 * The lookup runs only when a device's public IP changes, and each IP is cached,
 * so the external service is queried rarely. Unlike the offline locator, the IP
 * is sent to a third party. Never throws (interface contract): any failure or
 * timeout yields GeoLocation::unknown(), so a heartbeat is never blocked.
 */
final class ApiGeoLocator implements GeoLocator
{
    /**
     * @param  string  $endpoint  lookup URL with a `{ip}` placeholder
     * @param  int  $timeout  per-request timeout, seconds
     * @param  int  $cacheTtl  how long a successful lookup is cached, seconds
     */
    public function __construct(
        private readonly string $endpoint,
        private readonly int $timeout = 3,
        private readonly int $cacheTtl = 86400,
    ) {}

    public function locate(string $ip): GeoLocation
    {
        if (! MaxMindGeoLocator::isPublicIp($ip)) {
            return GeoLocation::unknown();
        }

        $key = 'geoip:'.$ip;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return self::fromAttributes($cached);
        }

        $location = $this->lookup($ip);

        // Cache only a real answer, so a transient API failure stays retriable.
        if ($location->country !== null || $location->latitude !== null) {
            Cache::put($key, $location->toAttributes(), $this->cacheTtl);
        }

        return $location;
    }

    private function lookup(string $ip): GeoLocation
    {
        try {
            $response = Http::acceptJson()
                ->timeout($this->timeout)
                ->get(str_replace('{ip}', urlencode($ip), $this->endpoint));

            if (! $response->successful()) {
                return GeoLocation::unknown();
            }

            $data = $response->json();
            // ipwho.is reports failures with success=false on an HTTP 200.
            if (! is_array($data) || ($data['success'] ?? true) === false) {
                return GeoLocation::unknown();
            }

            $connection = is_array($data['connection'] ?? null) ? $data['connection'] : [];

            return new GeoLocation(
                self::str($data['country_code'] ?? $data['country'] ?? null),
                self::str($data['region'] ?? $data['region_name'] ?? null),
                self::str($data['city'] ?? null),
                self::float($data['latitude'] ?? $data['lat'] ?? null),
                self::float($data['longitude'] ?? $data['lon'] ?? null),
                self::str($connection['org'] ?? $connection['isp'] ?? $data['org'] ?? null),
            );
        } catch (Throwable) {
            return GeoLocation::unknown();
        }
    }

    /**
     * @param  array<string, mixed>  $a
     */
    private static function fromAttributes(array $a): GeoLocation
    {
        return new GeoLocation(
            $a['geo_country'] ?? null,
            $a['geo_region'] ?? null,
            $a['geo_city'] ?? null,
            $a['geo_latitude'] ?? null,
            $a['geo_longitude'] ?? null,
            $a['geo_asn_org'] ?? null,
        );
    }

    private static function str(mixed $v): ?string
    {
        $v = is_scalar($v) ? trim((string) $v) : '';

        return $v === '' ? null : $v;
    }

    private static function float(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }
}
