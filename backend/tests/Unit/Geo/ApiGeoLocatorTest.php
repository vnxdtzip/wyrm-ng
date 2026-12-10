<?php

namespace Tests\Unit\Geo;

use App\Services\Geo\ApiGeoLocator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiGeoLocatorTest extends TestCase
{
    private const ENDPOINT = 'https://geo.wp-statistics.com/{ip}?format=json';

    private const IP = '187.84.241.140';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function locator(): ApiGeoLocator
    {
        return new ApiGeoLocator(self::ENDPOINT, 3, 86400);
    }

    /** A real wp-statistics geo response (no success flag, no ASN). */
    private function wpResponse(array $override = []): array
    {
        return array_merge([
            'ip' => self::IP,
            'city' => 'Oliveira',
            'region' => 'Minas Gerais',
            'region_code' => 'MG',
            'country' => 'Brazil',
            'country_code' => 'BR',
            'continent' => 'South America',
            'latitude' => -20.741,
            'longitude' => -44.7185,
            'timezone' => 'America/Sao_Paulo',
            'database' => 'GeoLite2-City',
        ], $override);
    }

    public function test_maps_a_successful_lookup(): void
    {
        Http::fake(['geo.wp-statistics.com/*' => Http::response($this->wpResponse())]);

        $loc = $this->locator()->locate(self::IP);

        $this->assertSame('BR', $loc->country);
        $this->assertSame('Minas Gerais', $loc->region);
        $this->assertSame('Oliveira', $loc->city);
        $this->assertEqualsWithDelta(-20.741, $loc->latitude, 0.0001);
        $this->assertEqualsWithDelta(-44.7185, $loc->longitude, 0.0001);
        // This service exposes no ASN/organisation.
        $this->assertNull($loc->asnOrg);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/'.self::IP) && str_contains($request->url(), 'format=json'));
    }

    public function test_caches_per_ip_and_queries_the_service_once(): void
    {
        Http::fake(['geo.wp-statistics.com/*' => Http::response($this->wpResponse())]);

        $this->locator()->locate(self::IP);
        $second = $this->locator()->locate(self::IP);

        $this->assertSame('Oliveira', $second->city);
        Http::assertSentCount(1);
    }

    public function test_a_private_ip_is_never_queried(): void
    {
        Http::fake();

        $loc = $this->locator()->locate('192.168.0.50');

        $this->assertNull($loc->country);
        $this->assertNull($loc->city);
        Http::assertNothingSent();
    }

    public function test_a_404_lookup_is_unknown_and_not_cached(): void
    {
        // The service answers private/unknown IPs with an HTTP 404; a later
        // success must still win (a transient failure never poisons the cache).
        Http::fake(['geo.wp-statistics.com/*' => Http::sequence()
            ->push(['error' => 'Not found', 'ip' => self::IP], 404)
            ->push($this->wpResponse(), 200),
        ]);

        $first = $this->locator()->locate(self::IP);
        $this->assertNull($first->country);
        $this->assertNull($first->city);

        $second = $this->locator()->locate(self::IP);
        $this->assertSame('Oliveira', $second->city);
        Http::assertSentCount(2);
    }
}
