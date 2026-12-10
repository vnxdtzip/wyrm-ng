<?php

namespace App\Models;

use App\Enums\ClientExitMode;
use App\Enums\ClientStatus;
use App\Enums\ProxyAccountStatus;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Customer that owns proxy accounts ("Clientes", spec §3). May be created by an
 * operator, or self-registered on the client portal and identified only by a
 * UUID (stored as uuid_hash) — the single login secret.
 */
#[Fillable(['name', 'email', 'document', 'phone', 'status', 'notes', 'desired_bytes', 'exit_mode'])]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory, SoftDeletes;

    protected $attributes = [
        'status' => 'ACTIVE',
    ];

    protected function casts(): array
    {
        return [
            'status' => ClientStatus::class,
            'exit_mode' => ClientExitMode::class,
            'self_registered' => 'boolean',
            'desired_bytes' => 'integer',
        ];
    }

    /** @return HasMany<ProxyAccount, $this> */
    public function proxyAccounts(): HasMany
    {
        return $this->hasMany(ProxyAccount::class);
    }

    /** @return HasMany<ProxyRequest, $this> */
    public function proxyRequests(): HasMany
    {
        return $this->hasMany(ProxyRequest::class);
    }

    /**
     * The client's open (PENDING) proxy request, if any. Eager-loadable, so the
     * admin client list can show and act on requests without an N+1.
     *
     * @return HasOne<ProxyRequest, $this>
     */
    public function pendingProxyRequest(): HasOne
    {
        return $this->hasOne(ProxyRequest::class)
            ->where('status', ProxyRequest::STATUS_PENDING)
            ->latestOfMany();
    }

    /**
     * The proxy account allocated to this client, if any (most recent that is
     * not revoked). The client portal reads its usage, sessions and credential.
     */
    public function allocatedAccount(): ?ProxyAccount
    {
        return $this->proxyAccounts()
            ->where('status', '!=', ProxyAccountStatus::Revoked->value)
            ->latest('id')
            ->first();
    }
}
