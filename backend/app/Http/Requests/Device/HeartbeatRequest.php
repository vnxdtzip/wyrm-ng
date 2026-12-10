<?php

namespace App\Http\Requests\Device;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/device/heartbeat — docs/DEVICE-API.md
 */
class HeartbeatRequest extends FormRequest
{
    private const UINT32_MAX = 4294967295;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $uint32 = ['nullable', 'integer', 'min:0', 'max:'.self::UINT32_MAX];

        return [
            'seq' => $uint32,
            'boot_id' => ['nullable', 'string', 'regex:/^[0-9a-f]{32}$/'],
            'uptime_seconds' => ['nullable', 'integer', 'min:0'],
            'firmware_version' => ['nullable', 'string', 'max:32'],
            'reset_reason' => ['nullable', 'string', 'max:32'],

            // The device's own public (egress) IP, learned by querying an
            // IP-echo service through its link. Preferred over the request
            // source, which is the CDN edge when the API is behind Cloudflare.
            'public_ip' => ['nullable', 'ip'],

            'wifi' => ['nullable', 'array'],
            'wifi.ssid' => ['nullable', 'string', 'max:64'],
            'wifi.bssid' => ['nullable', 'string', 'regex:/^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/'],
            'wifi.channel' => ['nullable', 'integer', 'min:0', 'max:255'],
            'wifi.rssi' => ['nullable', 'integer', 'min:-127', 'max:0'],
            'wifi.local_ip' => ['nullable', 'ip'],
            'wifi.gateway_ip' => ['nullable', 'ip'],
            'wifi.subnet_mask' => ['nullable', 'ip'],

            'system' => ['nullable', 'array'],
            'system.free_heap' => $uint32,
            'system.min_free_heap' => $uint32,
            'system.max_alloc_heap' => $uint32,
            'system.free_psram' => $uint32,
            'system.cpu_freq_mhz' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'system.temperature_c' => ['nullable', 'numeric', 'min:-60', 'max:200'],
        ];
    }
}
