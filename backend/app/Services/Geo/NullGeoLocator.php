<?php

namespace App\Services\Geo;

/**
 * Used when no GeoIP database is configured.
 */
final class NullGeoLocator implements GeoLocator
{
    public function locate(string $ip): GeoLocation
    {
        return GeoLocation::unknown();
    }
}
