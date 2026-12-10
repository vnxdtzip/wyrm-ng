<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ProxySessionStatus;
use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Data the panel needs to build the proxy account form.
 */
class ProxySettingsController extends Controller
{
    public function settings(): JsonResponse
    {
        return response()->json(['data' => [
            'gateway' => [
                'host' => config('rg.gateway.public_host'),
                'fetch_url' => $this->fetchUrl(),
                'http_port' => (int) config('rg.gateway.http_port'),
                'socks_port' => (int) config('rg.gateway.socks_port'),
            ],
            'password' => [
                'default_length' => (int) config('rg.proxy.password_length'),
                'min_length' => (int) config('rg.proxy.password_min_length'),
                'max_length' => (int) config('rg.proxy.password_max_length'),
                'symbols' => (string) config('rg.proxy.password_symbols'),
            ],
            'data_presets_bytes' => config('rg.proxy.data_presets'),
            'default_ports' => config('rg.proxy.default_ports'),
            'blocked_ports' => config('rg.proxy.blocked_ports'),
        ]]);
    }

    /**
     * Base URL of the gateway's request-forwarding API (POST /v1/fetch).
     * Uses the configured full URL when set, otherwise host:fetch_port.
     */
    private function fetchUrl(): string
    {
        $configured = trim((string) config('rg.gateway.fetch_url'));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $host = (string) config('rg.gateway.public_host');
        $port = (int) config('rg.gateway.fetch_port');

        return $host === '' ? '' : "http://{$host}:{$port}";
    }

    /**
     * Devices that can serve a FIXED account now (spec §5.3), with their
     * current load.
     */
    public function eligibleDevices(): JsonResponse
    {
        $devices = Device::query()->serviceable()
            ->withCount(['proxySessions as active_sessions' => fn (Builder $q) => $q->where('status', ProxySessionStatus::Active->value)])
            ->orderBy('device_uid')
            ->get()
            ->map(fn (Device $device) => [
                'id' => $device->id,
                'device_uid' => $device->device_uid,
                'name' => $device->name,
                'public_ip' => $device->public_ip,
                'isp' => $device->geo_asn_org,
                'city' => $device->geo_city,
                'pool_enabled' => $device->pool_enabled,
                'active_sessions' => $device->active_sessions,
                'max_sessions' => $device->max_sessions,
            ]);

        return response()->json(['data' => $devices]);
    }
}
