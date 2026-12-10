<?php

namespace App\Models;

use App\Enums\ProxyAuditAction;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit trail of proxy accounts (spec §11.6).
 */
#[Fillable(['proxy_account_id', 'action', 'performed_by', 'description', 'metadata', 'ip_address'])]
class ProxyAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'action' => ProxyAuditAction::class,
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
