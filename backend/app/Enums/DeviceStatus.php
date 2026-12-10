<?php

namespace App\Enums;

/**
 * Device lifecycle states (spec §4).
 */
enum DeviceStatus: string
{
    /** Heartbeat received within the expected window. */
    case Online = 'ONLINE';

    /** Missed too many heartbeats. */
    case Offline = 'OFFLINE';

    /** Enrolled, waiting for the first heartbeat. */
    case Connecting = 'CONNECTING';

    /** Registered (or credential revoked), waiting for enrollment. */
    case Provisioning = 'PROVISIONING';

    /** Taken out of service by an administrator; keeps reporting. */
    case Maintenance = 'MAINTENANCE';

    /** Blocked by an administrator; heartbeats are refused. */
    case Blocked = 'BLOCKED';

    /** The agent reported a failure. */
    case Error = 'ERROR';
}
