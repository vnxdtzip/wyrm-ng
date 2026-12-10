<?php

namespace App\Services\Proxy;

use App\Models\ProxyAccount;

/**
 * An account together with its plaintext password, which exists only in this
 * response: the database keeps the bcrypt hash (spec §6.1).
 */
final class IssuedAccount
{
    public function __construct(
        public readonly ProxyAccount $account,
        #[\SensitiveParameter] public readonly string $password,
    ) {}
}
