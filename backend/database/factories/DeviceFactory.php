<?php

namespace Database\Factories;

use App\Enums\DeviceAuthState;
use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Support\Secrets;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Device>
 */
class DeviceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $hex = strtoupper(bin2hex(random_bytes(6)));

        return [
            'device_uid' => 'ESP32-'.$hex,
            'heartbeat_interval' => 30,
            'max_sessions' => 8,
            'pool_enabled' => true,
        ];
    }

    /**
     * Configures the model after making it (non-fillable columns).
     */
    public function configure(): static
    {
        return $this->afterMaking(function (Device $device): void {
            $device->mac_address ??= implode(':', str_split(substr($device->device_uid, 6), 2));
        });
    }

    /**
     * Enrolled device holding the given plain secret.
     */
    public function enrolled(string $secret = 'test-device-secret-0123456789abcdefghijk'): static
    {
        return $this->afterMaking(function (Device $device) use ($secret): void {
            $device->forceFill([
                'secret_hash' => Secrets::hash($secret),
                'secret_issued_at' => now(),
                'auth_state' => DeviceAuthState::Authenticated,
                'enrolled_at' => now(),
                'status' => DeviceStatus::Connecting,
                'firmware_version' => '0.1.0',
            ]);
        });
    }

    /**
     * Enrolled and reporting (last heartbeat just now).
     */
    public function online(string $secret = 'test-device-secret-0123456789abcdefghijk'): static
    {
        return $this->enrolled($secret)->afterMaking(function (Device $device): void {
            $device->forceFill([
                'status' => DeviceStatus::Online,
                'last_heartbeat_at' => now(),
                'public_ip' => '203.0.113.10',
            ]);
        });
    }

    public function withStatus(DeviceStatus $status): static
    {
        return $this->afterMaking(fn (Device $device) => $device->forceFill(['status' => $status]));
    }
}
