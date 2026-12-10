<?php

namespace App\Services\Geo;

interface GeoLocator
{
    /**
     * Approximate location of a public IP. Never throws: unknown, private or
     * reserved addresses return GeoLocation::unknown().
     */
    public function locate(string $ip): GeoLocation;
}
