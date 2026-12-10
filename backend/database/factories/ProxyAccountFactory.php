<?php

namespace Database\Factories;

use App\Enums\ProxyAccountStatus;
use App\Enums\SelectionMode;
use App\Enums\SuspensionSource;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Support\Secrets;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * Pool account by default, valid for a day, 1 GiB total limit, every protocol.
 *
 * @extends Factory<ProxyAccount>
 */
class ProxyAccountFactory extends Factory
{
    public const PASSWORD = 'FactoryProxyPassword2345';

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'description' => fake()->sentence(3),
            'selection_mode' => SelectionMode::RandomPool,
            'max_total_bytes' => 1024 ** 3,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ProxyAccount $account): void {
            $account->forceFill([
                'username' => $account->username ?? Secrets::proxyUsername('rg_', 10),
                'password_hash' => $account->password_hash ?? Hash::driver('bcrypt')->make(self::PASSWORD, ['rounds' => 4]),
                'status' => $account->status ?? ProxyAccountStatus::Active,
                'status_changed_at' => now(),
            ]);
        })->afterCreating(function (ProxyAccount $account): void {
            if (! $account->protocols()->exists()) {
                foreach (['HTTP', 'CONNECT', 'SOCKS5'] as $protocol) {
                    $account->protocols()->create(['protocol' => $protocol, 'enabled' => true]);
                }
            }
        });
    }

    public function fixed(?Device $device = null): static
    {
        return $this->state(fn () => [
            'selection_mode' => SelectionMode::Fixed,
            'fixed_device_id' => $device?->id ?? Device::factory()->online(),
        ]);
    }

    public function status(ProxyAccountStatus $status, ?SuspensionSource $source = null): static
    {
        return $this->afterMaking(fn (ProxyAccount $account) => $account->forceFill([
            'status' => $status,
            'suspension_source' => $source ?? ($status === ProxyAccountStatus::Suspended ? SuspensionSource::Manual : null),
            'revoked_at' => $status === ProxyAccountStatus::Revoked ? now() : null,
        ]));
    }

    /**
     * @param  array<string, int>  $counters  used_upload_bytes, used_download_bytes, used_seconds
     */
    public function used(array $counters): static
    {
        return $this->afterMaking(fn (ProxyAccount $account) => $account->forceFill($counters));
    }
}
