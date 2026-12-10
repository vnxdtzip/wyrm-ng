<?php

namespace App\Services\Proxy;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who performs an action on a proxy account, for proxy_audit_logs.
 */
final class AuditContext
{
    public function __construct(
        public readonly ?User $user = null,
        public readonly ?string $ip = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $user = $request->user();

        return new self($user instanceof User ? $user : null, $request->ip());
    }

    /** Automatic changes (scheduler). */
    public static function system(): self
    {
        return new self;
    }
}
