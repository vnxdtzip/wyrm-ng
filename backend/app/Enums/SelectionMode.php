<?php

namespace App\Enums;

/**
 * How the gateway picks the exit device of a proxy account (spec §5.3, §5.4, §11.1).
 */
enum SelectionMode: string
{
    /** Always the same device; no migration to another one when it is offline. */
    case Fixed = 'FIXED';

    /** Random eligible device, chosen by the VPS for each new session. */
    case RandomPool = 'RANDOM_POOL';
}
