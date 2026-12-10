<?php

namespace App\Enums;

enum DeviceEventType: string
{
    /** Legacy: devices were pre-registered before automatic enrollment existed. */
    case PreRegistered = 'PRE_REGISTERED';
    case Enrolled = 'ENROLLED';
    /** Tried to enroll while its credential was still valid (refused). */
    case EnrollConflict = 'ENROLL_CONFLICT';
    case StatusChanged = 'STATUS_CHANGED';
    case IpChanged = 'IP_CHANGED';
    case Rebooted = 'REBOOTED';
    case FirmwareChanged = 'FIRMWARE_CHANGED';
    case WifiChanged = 'WIFI_CHANGED';
    case Updated = 'UPDATED';
    case Blocked = 'BLOCKED';
    case Unblocked = 'UNBLOCKED';
    case MaintenanceStarted = 'MAINTENANCE_STARTED';
    case MaintenanceEnded = 'MAINTENANCE_ENDED';
    case CredentialsRevoked = 'CREDENTIALS_REVOKED';
    case Deleted = 'DELETED';
}
