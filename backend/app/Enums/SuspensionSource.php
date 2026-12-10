<?php

namespace App\Enums;

enum SuspensionSource: string
{
    /** Suspended by an operator; only an operator reactivates it. */
    case Manual = 'MANUAL';

    /** FIXED account whose device is unavailable (offline policy SUSPEND); lifted automatically. */
    case Device = 'DEVICE';
}
