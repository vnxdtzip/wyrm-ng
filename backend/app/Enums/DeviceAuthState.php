<?php

namespace App\Enums;

/**
 * State of the device's individual credential ("authentication state", spec §4).
 */
enum DeviceAuthState: string
{
    /** No credential issued yet. */
    case Pending = 'PENDING';

    /** Holds a valid credential. */
    case Authenticated = 'AUTHENTICATED';

    /** Credential revoked; the agent must enroll again with a new token. */
    case Revoked = 'REVOKED';
}
