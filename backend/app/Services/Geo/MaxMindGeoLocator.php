<?php

namespace App\Services\Geo;

use GeoIp2\Database\Reader;
use GeoIp2\Exception\AddressNotFoundException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Offline lookup in MaxMind GeoLite2/GeoIP2 databases (.mmdb). No IP ever
 * leaves the server, unlike HTTP geolocation APIs.
 */
final class MaxMindGeoLocator implements GeoLocator
{
    private ?Reader $cityReader = null;

    private ?Reader $asnReader = null;

    /**
     * @param  list<string>  $locales
     */
    public function __construct(
        private readonly ?string $cityDatabase,
        private readonly ?string $asnDatabase,
        private readonly array $locales = ['en'],
    ) {}

    public function locate(string $ip): GeoLocation
    {
        if (! self::isPublicIp($ip)) {
            return GeoLocation::unknown();
        }

        $country = $region = $city = $asnOrg = null;
        $latitude = $longitude = null;

        try {
            if ($reader = $this->cityReader()) {
                $record = $reader->city($ip);
                $country = $record->country->isoCode;
                $region = $record->mostSpecificSubdivision->name;
                $city = $record->city->name;
                $latitude = $record->location->latitude;
                $longitude = $record->location->longitude;
            }
        } catch (Throwable $e) {
            $this->report('city', $ip, $e);
        }

        try {
            if ($reader = $this->asnReader()) {
                $asnOrg = $reader->asn($ip)->autonomousSystemOrganization;
            }
        } catch (Throwable $e) {
            $this->report('asn', $ip, $e);
        }

        return new GeoLocation($country, $region, $city, $latitude, $longitude, $asnOrg);
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function cityReader(): ?Reader
    {
        return $this->cityReader ??= $this->cityDatabase ? new Reader($this->cityDatabase, $this->locales) : null;
    }

    private function asnReader(): ?Reader
    {
        return $this->asnReader ??= $this->asnDatabase ? new Reader($this->asnDatabase, $this->locales) : null;
    }

    private function report(string $database, string $ip, Throwable $e): void
    {
        // AddressNotFoundException is routine (address missing from the database).
        if ($e instanceof AddressNotFoundException) {
            return;
        }
        Log::warning('GeoIP lookup failed', ['database' => $database, 'ip' => $ip, 'error' => $e->getMessage()]);
    }
}
