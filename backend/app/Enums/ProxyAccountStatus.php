<?php

namespace App\Enums;

/**
 * Proxy account states. An account is a data package: it has no time
 * validity and ends for good when the package is used up.
 */
enum ProxyAccountStatus: string
{
    /** May open new sessions while the data package lasts. */
    case Active = 'ACTIVE';

    /** Temporarily blocked: by an operator or, for FIXED accounts, while the device is unavailable. */
    case Suspended = 'SUSPENDED';

    /** Data package used up: sessions are closed and the account never works again. */
    case LimitReached = 'LIMIT_REACHED';

    /** Cancelled permanently (credential revoked). */
    case Revoked = 'REVOKED';

    /** No action brings the account back from these states. */
    public function isFinal(): bool
    {
        return $this === self::LimitReached || $this === self::Revoked;
    }
}
