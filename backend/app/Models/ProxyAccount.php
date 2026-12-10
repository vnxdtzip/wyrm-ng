<?php

namespace App\Models;

use App\Enums\OfflinePolicy;
use App\Enums\PoolScope;
use App\Enums\ProxyAccountStatus;
use App\Enums\ProxyProtocol;
use App\Enums\ProxySessionStatus;
use App\Enums\RotationMode;
use App\Enums\SelectionMode;
use App\Enums\SuspensionSource;
use Database\Factories\ProxyAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Proxy access credential (spec §5, §11.1), sold as a data package:
 * max_total_bytes (upload + download), no time validity.
 *
 * Credentials, status and usage counters are written by ProxyAccountManager
 * (and usage by the gateway) with forceFill(); only configuration is
 * mass-assignable.
 */
#[Fillable([
    'client_id', 'description', 'selection_mode', 'fixed_device_id', 'pool_scope', 'rotation_mode',
    'max_sessions_per_device', 'sticky_session_seconds', 'offline_policy', 'max_total_bytes',
    'max_concurrent_sessions', 'destination_policy',
])]
#[Hidden(['password_hash'])]
class ProxyAccount extends Model
{
    /** @use HasFactory<ProxyAccountFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = [
        'status' => 'ACTIVE',
        'pool_scope' => 'ALL',
        'rotation_mode' => 'RANDOM',
        'offline_policy' => 'REJECT',
        'used_upload_bytes' => 0,
        'used_download_bytes' => 0,
        'used_seconds' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => ProxyAccountStatus::class,
            'selection_mode' => SelectionMode::class,
            'pool_scope' => PoolScope::class,
            'rotation_mode' => RotationMode::class,
            'offline_policy' => OfflinePolicy::class,
            'suspension_source' => SuspensionSource::class,
            'status_changed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'credentials_rotated_at' => 'datetime',
            'last_used_at' => 'datetime',
            'max_total_bytes' => 'integer',
            'max_concurrent_sessions' => 'integer',
            'max_sessions_per_device' => 'integer',
            'sticky_session_seconds' => 'integer',
            'used_upload_bytes' => 'integer',
            'used_download_bytes' => 'integer',
            'used_seconds' => 'integer',
            'destination_policy' => 'array',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /** @return BelongsTo<Device, $this> */
    public function fixedDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'fixed_device_id')->withTrashed();
    }

    /** @return HasMany<ProxyAccountDevice, $this> */
    public function deviceRules(): HasMany
    {
        return $this->hasMany(ProxyAccountDevice::class);
    }

    /** @return HasMany<ProxyAccountProtocol, $this> */
    public function protocols(): HasMany
    {
        return $this->hasMany(ProxyAccountProtocol::class);
    }

    /** @return HasMany<ProxySession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(ProxySession::class);
    }

    /** @return HasMany<ProxyUsage, $this> */
    public function usage(): HasMany
    {
        return $this->hasMany(ProxyUsage::class);
    }

    /** @return HasMany<ProxyAuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(ProxyAuditLog::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return list<string> protocol values enabled for the account
     */
    public function enabledProtocols(): array
    {
        $protocols = $this->relationLoaded('protocols') ? $this->protocols : $this->protocols()->get();

        return $protocols->where('enabled', true)
            ->map(fn (ProxyAccountProtocol $p) => $p->protocol->value)
            ->sortBy(fn (string $value) => array_search($value, array_column(ProxyProtocol::cases(), 'value'), true))
            ->values()
            ->all();
    }

    public function usedTotalBytes(): int
    {
        return $this->used_upload_bytes + $this->used_download_bytes;
    }

    /** Whether the data package is used up (upload + download). */
    public function isDataExhausted(): bool
    {
        return $this->max_total_bytes !== null && $this->usedTotalBytes() >= $this->max_total_bytes;
    }

    public function remainingBytes(): ?int
    {
        return $this->max_total_bytes === null ? null : max(0, $this->max_total_bytes - $this->usedTotalBytes());
    }

    public function activeSessionCount(): int
    {
        return $this->sessions()->where('status', ProxySessionStatus::Active->value)->count();
    }
}
