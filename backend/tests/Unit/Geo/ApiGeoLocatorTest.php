<?php

namespace Tests\Unit\Geo;

use App\Services\Geo\ApiGeoLocator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiGeoLocatorTest extends TestCase
{
    private const ENDPOINT = 'https://ipwho.is/{ip}';

    private const IP = '45.167.145.189';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function locator(): ApiGeoLocator
    {
        return new ApiGeoLocator(self::ENDPOINT, 3, 86400);
    }

    public function test_maps_a_successful_lookup(): void
    {
        Http::fake(['ipwho.is/*' => Http::response([
            'success' => true,
            'country_code' => 'BR',
            'country' => 'Brazil',
            'region' => 'São Paulo',
            'city' => 'Campinas',
            'latitude' => -22.9,
            'longitude' => -47.06,
            'connection' => ['asn' => 28000, 'org' => 'Example Telecom', 'isp' => 'Example ISP'],
        ])]);

        $loc = $this->locator()->locate(self::IP);

        $this->assertSame('BR', $loc->country);
        $this->assertSame('São Paulo', $loc->region);
        $this->assertSame('Campinas', $loc->city);
        $this->assertEqualsWithDelta(-22.9, $loc->latitude, 0.0001);
        $this->assertEqualsWithDelta(-47.06, $loc->longitude, 0.0001);
        $this->assertSame('Example Telecom', $loc->asnOrg);

        Http::assertSent(fn ($request) => $request->url() === 'https://ipwho.is/'.self::IP);
    }

    public function test_caches_per_ip_and_queries_the_service_once(): void
    {
        Http::fake(['ipwho.is/*' => Http::response([
            'success' => true, 'country_code' => 'BR', 'city' => 'Campinas',
            'latitude' => -22.9, 'longitude' => -47.06, 'connection' => ['org' => 'Example'],
        ])]);

        $this->locator()->locate(self::IP);
        $second = $this->locator()->locate(self::IP);

        $this->assertSame('Campinas', $second->city);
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

    public function test_a_failed_lookup_is_unknown_and_not_cached(): void
    {
        Http::fake(['ipwho.is/*' => Http::sequence()
            ->push(['success' => false, 'message' => 'Invalid IP address'], 200)
            ->push(['success' => true, 'country_code' => 'BR', 'city' => 'Campinas',
                'latitude' => -22.9, 'longitude' => -47.06, 'connection' => ['org' => 'Example']], 200),
        ]);

        $first = $this->locator()->locate(self::IP);
        $this->assertNull($first->country);
        $this->assertNull($first->city);

        // A transient failure must not poison the cache: a later success wins.
        $second = $this->locator()->locate(self::IP);
        $this->assertSame('Campinas', $second->city);
        Http::assertSentCount(2);
    }
}
