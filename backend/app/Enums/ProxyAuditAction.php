<?php

namespace App\Enums;

/**
 * Entries of proxy_audit_logs (spec §11.6).
 */
enum ProxyAuditAction: string
{
    case Created = 'CREATED';
    case Updated = 'UPDATED';
    case Suspended = 'SUSPENDED';
    case Reactivated = 'REACTIVATED';
    case Revoked = 'REVOKED';
    case Deleted = 'DELETED';
    case CredentialsRotated = 'CREDENTIALS_ROTATED';
    case SessionsTerminated = 'SESSIONS_TERMINATED';
    case LimitReached = 'LIMIT_REACHED';
    case DeviceUnavailable = 'DEVICE_UNAVAILABLE';
    case DeviceAvailable = 'DEVICE_AVAILABLE';
}
