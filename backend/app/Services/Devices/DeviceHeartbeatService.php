<?php

namespace App\Services\Devices;

use App\Enums\DeviceEventType;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Services\Geo\GeoLocation;
use App\Services\Geo\GeoLocator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stores a heartbeat: telemetry, public IP (+ history and approximate
 * location), status and lifecycle events (reboot, IP/Wi-Fi/firmware change).
 */
final class DeviceHeartbeatService
{
    /** Statuses a heartbeat brings back to ONLINE. MAINTENANCE stays as is. */
    private const RESUMABLE = [
        DeviceStatus::Connecting,
        DeviceStatus::Offline,
        DeviceStatus::Provisioning,
        DeviceStatus::Error,
    ];

    public function __construct(private readonly GeoLocator $geo) {}

    /**
     * @param  array<string, mixed>  $data  validated heartbeat body (docs/DEVICE-API.md)
     * @param  string  $publicIp  source address of the request, as seen by the VPS
     */
    public function record(Device $device, array $data, string $publicIp): Device
    {
        $now = Carbon::now();
        $wifi = $data['wifi'] ?? [];
        $system = $data['system'] ?? [];

        $before = [
            'boot_id' => $device->boot_id,
            'firmware_version' => $device->firmware_version,
            'ssid' => $device->ssid,
            'bssid' => $device->bssid,
            'public_ip' => $device->public_ip,
        ];

        $bootId = $data['boot_id'] ?? null;
        $uptime = $data['uptime_seconds'] ?? null;

        $device->forceFill([
            'boot_id' => $bootId,
            'heartbeat_seq' => $data['seq'] ?? null,
            'uptime_seconds' => $uptime,
            'firmware_version' => $data['firmware_version'] ?? $device->firmware_version,
            'reset_reason' => $data['reset_reason'] ?? null,
            'ssid' => $wifi['ssid'] ?? null,
            'bssid' => isset($wifi['bssid']) ? strtoupper($wifi['bssid']) : null,
            'wifi_channel' => $wifi['channel'] ?? null,
            'rssi' => $wifi['rssi'] ?? null,
            'local_ip' => $wifi['local_ip'] ?? null,
            'gateway_ip' => $wifi['gateway_ip'] ?? null,
            'subnet_mask' => $wifi['subnet_mask'] ?? null,
            'free_heap' => $system['free_heap'] ?? null,
            'min_free_heap' => $system['min_free_heap'] ?? null,
            'max_alloc_heap' => $system['max_alloc_heap'] ?? null,
            'free_psram' => $system['free_psram'] ?? null,
            'cpu_freq_mhz' => $system['cpu_freq_mhz'] ?? null,
            'temperature_c' => $system['temperature_c'] ?? null,
            'public_ip' => $publicIp,
            'last_heartbeat_at' => $now,
        ]);

        $bootChanged = $bootId !== null && $bootId !== $before['boot_id'];
        if ($bootChanged && $uptime !== null) {
            $device->last_boot_at = $now->copy()->subSeconds((int) $uptime);
        }

        $ipChanged = $before['public_ip'] !== $publicIp;
        $location = null;
        if ($ipChanged) {
            $location = $this->geo->locate($publicIp);
            $device->forceFill($location->toAttributes());
        }

        $previousStatus = in_array($device->status, self::RESUMABLE, true)
            ? $device->moveTo(DeviceStatus::Online)
            : null;

        DB::transaction(function () use ($device, $before, $publicIp, $now, $location, $previousStatus, $bootChanged, $ipChanged, $data): void {
            $device->save();
            $this->recordIpHistory($device, $publicIp, $now, $location);

            if ($previousStatus !== null) {
                $device->recordStatusChange($previousStatus, data: ['reason' => 'heartbeat']);
            }
            if ($ipChanged && $before['public_ip'] !== null) {
                $device->recordEvent(DeviceEventType::IpChanged, [
                    'from' => $before['public_ip'],
                    'to' => $publicIp,
                    'country' => $device->geo_country,
                    'city' => $device->geo_city,
                ]);
            }
            if ($bootChanged && $before['boot_id'] !== null) {
                $device->recordEvent(DeviceEventType::Rebooted, [
                    'reset_reason' => $data['reset_reason'] ?? null,
                    'boot_id' => $device->boot_id,
                ]);
            }
            if ($before['firmware_version'] !== null && $before['firmware_version'] !== $device->firmware_version) {
                $device->recordEvent(DeviceEventType::FirmwareChanged, [
                    'from' => $before['firmware_version'],
                    'to' => $device->firmware_version,
                ]);
            }
            if ($before['ssid'] !== null && ($before['ssid'] !== $device->ssid || $before['bssid'] !== $device->bssid)) {
                $device->recordEvent(DeviceEventType::WifiChanged, [
                    'from' => ['ssid' => $before['ssid'], 'bssid' => $before['bssid']],
                    'to' => ['ssid' => $device->ssid, 'bssid' => $device->bssid],
                ]);
            }
        });

        return $device;
    }

    /**
     * Extends the current IP period, or opens a new one when the IP changed
     * (A → B → A yields three periods).
     */
    private function recordIpHistory(Device $device, string $ip, Carbon $now, ?GeoLocation $location): void
    {
        $current = $device->ipHistory()->orderByDesc('id')->first();

        if ($current !== null && $current->public_ip === $ip) {
            $current->forceFill([
                'last_seen_at' => $now,
                'heartbeat_count' => $current->heartbeat_count + 1,
            ])->save();

            return;
        }

        $device->ipHistory()->create([
            'public_ip' => $ip,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'heartbeat_count' => 1,
            ...($location ?? $this->geo->locate($ip))->toAttributes(),
        ]);
    }
}
