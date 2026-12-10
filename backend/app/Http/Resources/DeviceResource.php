<?php

namespace App\Http\Resources;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Device
 */
class DeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'device_uid' => $this->device_uid,
            'name' => $this->name,
            'status' => $this->status->value,
            'auth_state' => $this->auth_state->value,
            'hardware' => [
                'mac_address' => $this->mac_address,
                'chip_model' => $this->chip_model,
                'chip_revision' => $this->chip_revision,
                'firmware_version' => $this->firmware_version,
            ],
            'wifi' => [
                'ssid' => $this->ssid,
                'bssid' => $this->bssid,
                'channel' => $this->wifi_channel,
                'rssi' => $this->rssi,
                'local_ip' => $this->local_ip,
                'gateway_ip' => $this->gateway_ip,
                'subnet_mask' => $this->subnet_mask,
            ],
            'network' => [
                'public_ip' => $this->public_ip,
                'location' => [
                    'country' => $this->geo_country,
                    'region' => $this->geo_region,
                    'city' => $this->geo_city,
                    'latitude' => $this->geo_latitude,
                    'longitude' => $this->geo_longitude,
                    'asn_org' => $this->geo_asn_org,
                ],
            ],
            'system' => [
                'uptime_seconds' => $this->uptime_seconds,
                'free_heap' => $this->free_heap,
                'min_free_heap' => $this->min_free_heap,
                'max_alloc_heap' => $this->max_alloc_heap,
                'free_psram' => $this->free_psram,
                'cpu_freq_mhz' => $this->cpu_freq_mhz,
                'temperature_c' => $this->temperature_c,
                'reset_reason' => $this->reset_reason,
            ],
            'heartbeat' => [
                'interval' => $this->heartbeat_interval,
                'last_at' => $this->last_heartbeat_at,
                'seq' => $this->heartbeat_seq,
                'boot_id' => $this->boot_id,
            ],
            'service' => [
                'max_sessions' => $this->max_sessions,
                'pool_enabled' => $this->pool_enabled,
            ],
            'notes' => $this->notes,
            'last_boot_at' => $this->last_boot_at,
            'enrolled_at' => $this->enrolled_at,
            'secret_issued_at' => $this->secret_issued_at,
            'status_changed_at' => $this->status_changed_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
