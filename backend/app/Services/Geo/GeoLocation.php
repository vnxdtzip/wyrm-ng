<?php

namespace App\Services\Geo;

/**
 * Approximate location of a public IP address. Every field may be null.
 */
final readonly class GeoLocation
{
    public function __construct(
        public ?string $country = null,
        public ?string $region = null,
        public ?string $city = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?string $asnOrg = null,
    ) {}

    public static function unknown(): self
    {
        return new self;
    }

    /**
     * @return array<string, mixed> columns shared by devices and device_ip_history
     */
    public function toAttributes(): array
    {
        return [
            'geo_country' => $this->country,
            'geo_region' => $this->region,
            'geo_city' => $this->city,
            'geo_latitude' => $this->latitude,
            'geo_longitude' => $this->longitude,
            'geo_asn_org' => $this->asnOrg,
        ];
    }
}
