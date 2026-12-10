<?php

namespace App\Enums;

/**
 * How a client's traffic exits: pinned to a single device IP, or spread across
 * the whole pool. Maps to the proxy account's selection mode on allocation.
 */
enum ClientExitMode: string
{
    case Fixed = 'FIXED';
    case Rotating = 'ROTATING';
}
