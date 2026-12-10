<?php

namespace App\Enums;

/**
 * Which devices a RANDOM_POOL account may use (spec §5.5).
 */
enum PoolScope: string
{
    /** Every eligible device, minus the ones excluded for the account. */
    case All = 'ALL';

    /** Only the devices selected for the account. */
    case Selected = 'SELECTED';
}
