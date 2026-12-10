<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A logged-in client's request for a proxy: how much data (bytes) and how the
 * traffic should exit (FIXED or ROTATING). It is PENDING until an operator
 * approves it (by allocating a proxy account) or denies it. No payment.
 */
#[Fillable(['requested_bytes', 'exit_mode', 'status', 'reason'])]
class ProxyRequest extends Model
{
    public const STATUS_PENDING = 'PENDING';

    public const STATUS_APPROVED = 'APPROVED';

    public const STATUS_DENIED = 'DENIED';

    protected function casts(): array
    {
        return [
            'requested_bytes' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
