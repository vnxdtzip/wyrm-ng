<?php

namespace App\Enums;

/**
 * Device choice for new sessions of a RANDOM_POOL account (spec §5.5). An
 * established session always stays on its device until it ends.
 */
enum RotationMode: string
{
    /** Random eligible device for each new session (may repeat). */
    case Random = 'RANDOM';

    /** A device different from the one of the previous session, when possible. */
    case Rotate = 'ROTATE';

    /** Persistent session: new connections from the same client IP keep the device for sticky_session_seconds. */
    case Sticky = 'STICKY';
}
