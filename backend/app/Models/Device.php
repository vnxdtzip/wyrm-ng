<?php

namespace App\Models;

use App\Enums\DeviceAuthState;
use App\Enums\DeviceEventType;
use App\Enums\DeviceStatus;
use App\Enums\ProxySessionStatus;
use App\Support\Secrets;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An ESP32-S3 agent. It shows up on its own the first time it enrolls with the
 * fleet key. Telemetry and credential columns are written by the
 * enrollment/heartbeat services with forceFill(); only the attributes an
 * administrator may edit are mass-assignable.
 */
#[Fillable(['device_uid', 'name', 'heartbeat_interval', 'max_sessions', 'pool_enabled', 'notes'])]
#[Hidden(['secret_hash'])]
class Device extends Model
{
    /** @use HasFactory<DeviceFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = [
        'status' => 'PROVISIONING',
        'auth_state' => 'PENDING',
        'heartbeat_interval' => 30,
        'max_sessions' => 8,
        'pool_enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'status' => DeviceStatus::class,
            'auth_state' => DeviceAuthState::class,
            'secret_issued_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
            'last_boot_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'chip_revision' => 'integer',
            'wifi_channel' => 'integer',
            'rssi' => 'integer',
            'uptime_seconds' => 'integer',
            'free_heap' => 'integer',
            'min_free_heap' => 'integer',
            'max_alloc_heap' => 'integer',
            'free_psram' => 'integer',
            'cpu_freq_mhz' => 'integer',
            'temperature_c' => 'float',
            'geo_latitude' => 'float',
            'geo_longitude' => 'float',
            'heartbeat_seq' => 'integer',
            'heartbeat_interval' => 'integer',
            'max_sessions' => 'integer',
            'pool_enabled' => 'boolean',
        ];
    }

    /** @return HasMany<DeviceIpHistory, $this> */
    public function ipHistory(): HasMany
    {
        return $this->hasMany(DeviceIpHistory::class);
    }

    /** @return HasMany<DeviceEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(DeviceEvent::class);
    }

    /** @return HasMany<ProxySession, $this> */
    public function proxySessions(): HasMany
    {
        return $this->hasMany(ProxySession::class);
    }

    /**
     * Devices that can carry proxy traffic right now (spec §5.4): ONLINE and
     * holding a valid credential. A device that just enrolled qualifies as soon
     * as its first heartbeat arrives. BLOCKED and MAINTENANCE devices are not
     * ONLINE, so they are excluded.
     *
     * @param  Builder<Device>  $query
     */
    public function scopeServiceable(Builder $query): void
    {
        $query->where('status', DeviceStatus::Online->value)
            ->where('auth_state', DeviceAuthState::Authenticated->value);
    }

    /**
     * Devices with a free session slot (active sessions < max_sessions).
     *
     * @param  Builder<Device>  $query
     */
    public function scopeWithCapacity(Builder $query): void
    {
        $query->whereRaw(
            'max_sessions > (select count(*) from proxy_sessions where proxy_sessions.device_id = devices.id and proxy_sessions.status = ?)',
            [ProxySessionStatus::Active->value],
        );
    }

    /**
     * Candidates for RANDOM_POOL accounts: serviceable, in the pool, with capacity.
     *
     * @param  Builder<Device>  $query
     */
    public function scopeEligibleForPool(Builder $query): void
    {
        $query->serviceable()->withCapacity()->where('pool_enabled', true);
    }

    public function isServiceable(): bool
    {
        return static::query()->whereKey($this->getKey())->serviceable()->exists();
    }

    /**
     * Constant-time check of a presented device secret.
     */
    public function verifySecret(string $presentedHash): bool
    {
        return $this->secret_hash !== null && hash_equals($this->secret_hash, $presentedHash);
    }

    public function issueSecret(): string
    {
        $secret = Secrets::deviceSecret();
        $this->forceFill([
            'secret_hash' => Secrets::hash($secret),
            'secret_issued_at' => now(),
            'auth_state' => DeviceAuthState::Authenticated,
        ]);

        return $secret;
    }

    public function revokeSecret(): void
    {
        $this->forceFill([
            'secret_hash' => null,
            'auth_state' => DeviceAuthState::Revoked,
        ]);
    }

    /**
     * Seconds without a heartbeat after which an ONLINE device is OFFLINE.
     */
    public function offlineAfterSeconds(): int
    {
        return $this->heartbeat_interval * max(1, (int) config('rg.devices.offline_after_missed_heartbeats'));
    }

    public function isHeartbeatFresh(): bool
    {
        return $this->last_heartbeat_at !== null
            && $this->last_heartbeat_at->greaterThan(now()->subSeconds($this->offlineAfterSeconds()));
    }

    /**
     * Status to resume after a block or maintenance ends: PROVISIONING without
     * a credential, CONNECTING if it never reported, ONLINE if it is still
     * reporting, otherwise OFFLINE until its next heartbeat.
     */
    public function resumeStatus(): DeviceStatus
    {
        return match (true) {
            $this->auth_state !== DeviceAuthState::Authenticated => DeviceStatus::Provisioning,
            $this->last_heartbeat_at === null => DeviceStatus::Connecting,
            $this->isHeartbeatFresh() => DeviceStatus::Online,
            default => DeviceStatus::Offline,
        };
    }

    /**
     * Sets the status without saving. Returns the previous status when it
     * changed, null otherwise.
     */
    public function moveTo(DeviceStatus $status): ?DeviceStatus
    {
        $previous = $this->status;
        if ($previous === $status) {
            return null;
        }
        $this->status = $status;
        $this->status_changed_at = now();

        return $previous;
    }

    /**
     * Changes the status, saves and logs a STATUS_CHANGED event.
     *
     * @param  array<string, mixed>  $data
     */
    public function transitionTo(DeviceStatus $status, ?User $by = null, array $data = []): bool
    {
        $previous = $this->moveTo($status);
        if ($previous === null) {
            return false;
        }
        $this->save();
        $this->recordStatusChange($previous, $by, $data);

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordStatusChange(DeviceStatus $from, ?User $by = null, array $data = []): DeviceEvent
    {
        return $this->recordEvent(
            DeviceEventType::StatusChanged,
            ['from' => $from->value, 'to' => $this->status->value] + $data,
            $by,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordEvent(DeviceEventType $type, array $data = [], ?User $by = null): DeviceEvent
    {
        return $this->events()->create([
            'type' => $type,
            'data' => $data === [] ? null : $data,
            'performed_by' => $by?->id,
        ]);
    }
}
