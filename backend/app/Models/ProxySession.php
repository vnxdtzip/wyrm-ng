<?php

namespace App\Models;

use App\Enums\ProxyProtocol;
use App\Enums\ProxySessionStatus;
use Database\Factories\ProxySessionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A proxied connection (spec §11.4). Written by the gateway (Phase 5); the
 * backend only reads it.
 */
class ProxySession extends Model
{
    /** @use HasFactory<ProxySessionFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'protocol' => ProxyProtocol::class,
            'status' => ProxySessionStatus::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'destination_port' => 'integer',
            'duration_seconds' => 'integer',
            'upload_bytes' => 'integer',
            'download_bytes' => 'integer',
            'total_bytes' => 'integer',
        ];
    }

    /** @return BelongsTo<ProxyAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ProxyAccount::class, 'proxy_account_id')->withTrashed();
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }
}
