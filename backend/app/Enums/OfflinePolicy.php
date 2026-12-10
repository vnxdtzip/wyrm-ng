<?php

namespace App\Enums;

/**
 * FIXED accounts when their device is unavailable (spec §5.3).
 */
enum OfflinePolicy: string
{
    /** Account stays ACTIVE but new connections are refused until the device is back. */
    case Reject = 'REJECT';

    /** Account is SUSPENDED automatically and reactivated when the device is back ONLINE. */
    case Suspend = 'SUSPEND';
}
