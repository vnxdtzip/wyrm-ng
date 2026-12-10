<?php

namespace App\Providers;

use App\Services\Gateway\GatewayControl;
use App\Services\Gateway\LogGatewayControl;
use App\Services\Gateway\NullGatewayControl;
use App\Services\Gateway\RedisGatewayControl;
use App\Services\Geo\ApiGeoLocator;
use App\Services\Geo\GeoLocator;
use App\Services\Geo\MaxMindGeoLocator;
use App\Services\Geo\NullGeoLocator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GeoLocator::class, function (): GeoLocator {
            $existing = fn (?string $path): ?string => is_string($path) && $path !== '' && is_file($path) ? $path : null;
            $city = $existing(config('rg.geoip.city_database'));
            $asn = $existing(config('rg.geoip.asn_database'));

            if ($city !== null || $asn !== null) {
                return new MaxMindGeoLocator($city, $asn, config('rg.geoip.locales', ['en']));
            }

            $apiUrl = (string) config('rg.geoip.api_url', '');
            if ($apiUrl !== '') {
                return new ApiGeoLocator(
                    $apiUrl,
                    (int) config('rg.geoip.api_timeout', 3),
                    (int) config('rg.geoip.cache_ttl', 86400),
                );
            }

            return new NullGeoLocator;
        });

        $this->app->singleton(GatewayControl::class, fn (): GatewayControl => match (config('rg.gateway.control_driver')) {
            'redis' => new RedisGatewayControl((string) config('rg.gateway.control_channel')),
            'null' => new NullGatewayControl,
            default => new LogGatewayControl,
        });
    }

    public function boot(): void
    {
        // Agents: a burst of failed enrollments from one address is suspicious.
        RateLimiter::for('device-enroll', fn (Request $request) => Limit::perMinute(10)->by('enroll|'.$request->ip()));

        // Keyed by UID *and* source IP, so spoofing another device's UID cannot
        // exhaust that device's quota.
        RateLimiter::for('device-heartbeat', fn (Request $request) => Limit::perMinute(30)->by(
            'heartbeat|'.$request->header('X-Device-Uid', '-').'|'.$request->ip()
        ));

        RateLimiter::for('admin-login', fn (Request $request) => Limit::perMinute(5)->by(
            'login|'.mb_strtolower((string) $request->input('email')).'|'.$request->ip()
        ));
    }
}
