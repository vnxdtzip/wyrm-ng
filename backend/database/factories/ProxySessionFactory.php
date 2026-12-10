<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxySession;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Active session by default.
 *
 * @extends Factory<ProxySession>
 */
class ProxySessionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'proxy_account_id' => ProxyAccount::factory(),
            'device_id' => Device::factory()->online(),
            'protocol' => 'CONNECT',
            'source_ip' => '198.51.100.7',
            'exit_ip' => '203.0.113.10',
            'destination_host' => 'example.com',
            'destination_port' => 443,
            'started_at' => now()->subMinutes(5),
            'status' => 'ACTIVE',
        ];
    }

    public function closed(int $upload = 1000, int $download = 5000): static
    {
        return $this->state(fn () => [
            'status' => 'CLOSED',
            'ended_at' => now(),
            'duration_seconds' => 300,
            'upload_bytes' => $upload,
            'download_bytes' => $download,
            'total_bytes' => $upload + $download,
            'termination_reason' => 'CLIENT_CLOSED',
        ]);
    }
}
