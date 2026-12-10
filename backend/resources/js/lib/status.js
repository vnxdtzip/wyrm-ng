import {
    AlertTriangle,
    Ban,
    CheckCircle2,
    CircleDashed,
    KeyRound,
    Lock,
    RefreshCw,
    Wrench,
    WifiOff,
    XCircle,
    CheckCheck,
    Gauge,
    PauseCircle,
} from 'lucide-vue-next';

// Device states. Order and colors were validated for color-vision deficiency
// (adjacent ΔE ≥ 13.5); every use pairs the color with an icon and a label.
export const DEVICE_STATUS = {
    ONLINE: { label: 'Online', color: '#22d35e', icon: CheckCircle2, hint: 'Sending heartbeats within the interval' },
    CONNECTING: { label: 'Connecting', color: '#54a2ff', icon: RefreshCw, hint: 'Enrolled, awaiting the first heartbeat' },
    MAINTENANCE: { label: 'Maintenance', color: '#fcbb00', icon: Wrench, hint: 'Out of service by operator decision' },
    PROVISIONING: { label: 'Awaiting enrollment', color: '#ac4bff', icon: KeyRound, hint: 'Credential revoked; the ESP32 re-enrolls on its own' },
    OFFLINE: { label: 'Offline', color: '#ff5a5a', icon: WifiOff, hint: 'No heartbeat for more than 3 intervals' },
    ERROR: { label: 'Error', color: '#ff8a4c', icon: AlertTriangle, hint: 'The agent reported a failure' },
    BLOCKED: { label: 'Blocked', color: '#8c8c98', icon: Lock, hint: 'Blocked by the operator; heartbeat rejected' },
};

export const DEVICE_STATUS_ORDER = ['ONLINE', 'CONNECTING', 'MAINTENANCE', 'PROVISIONING', 'OFFLINE', 'ERROR', 'BLOCKED'];

export const AUTH_STATE = {
    AUTHENTICATED: { label: 'Authenticated', color: '#22d35e', icon: CheckCircle2 },
    PENDING: { label: 'Pending', color: '#ac4bff', icon: CircleDashed },
    REVOKED: { label: 'Revoked', color: '#ff5a5a', icon: XCircle },
};

export const EVENT_LABELS = {
    PRE_REGISTERED: 'Pre-registered',
    ENROLLED: 'Auto-enrollment',
    ENROLL_CONFLICT: 'Tried to re-enroll',
    STATUS_CHANGED: 'State change',
    IP_CHANGED: 'Public IP changed',
    REBOOTED: 'Rebooted',
    FIRMWARE_CHANGED: 'Firmware changed',
    WIFI_CHANGED: 'Wi-Fi network changed',
    UPDATED: 'Settings changed',
    BLOCKED: 'Blocked',
    UNBLOCKED: 'Unblocked',
    MAINTENANCE_STARTED: 'Entered maintenance',
    MAINTENANCE_ENDED: 'Left maintenance',
    CREDENTIALS_REVOKED: 'Credential revoked',
    DELETED: 'Removed',
};

const REASONS = {
    heartbeat: 'heartbeat received',
    missed_heartbeats: 'missed heartbeats',
    enrollment: 'enroll',
};

const FIELD_LABELS = {
    name: 'name',
    heartbeat_interval: 'heartbeat interval',
    max_sessions: 'max sessions',
    pool_enabled: 'pool',
    notes: 'notes',
};

const statusLabel = (value) => DEVICE_STATUS[value]?.label ?? value;

/** Human summary of an event's data payload. */
export function describeEvent(event) {
    const d = event.data ?? {};
    switch (event.type) {
        case 'STATUS_CHANGED':
            return `${statusLabel(d.from)} → ${statusLabel(d.to)}${d.reason ? ` (${REASONS[d.reason] ?? d.reason})` : ''}`;
        case 'IP_CHANGED':
            return `${d.from ?? '—'} → ${d.to ?? '—'}`;
        case 'REBOOTED':
            return d.reset_reason ? `Reason: ${d.reset_reason}` : '';
        case 'FIRMWARE_CHANGED':
            return `${d.from ?? '—'} → ${d.to ?? '—'}`;
        case 'WIFI_CHANGED':
            return `${d.from?.ssid ?? d.from ?? '—'} → ${d.to?.ssid ?? d.to ?? '—'}`;
        case 'ENROLLED':
            return [
                d.returned_after_removal ? 'Returned after removal' : d.re_enrollment ? 'New credential' : 'Appeared on its own',
                d.firmware_version ? `firmware ${d.firmware_version}` : null,
                d.source_ip ? `from ${d.source_ip}` : null,
            ]
                .filter(Boolean)
                .join(' · ');
        case 'ENROLL_CONFLICT':
            return 'Rejected: the current credential is still valid. If the ESP32 was reset, revoke the credential so it can enroll again.';
        case 'UPDATED':
            return d.fields ? `Fields: ${d.fields.map((f) => FIELD_LABELS[f] ?? f).join(', ')}` : '';
        case 'BLOCKED':
            return d.reason ? `Reason: ${d.reason}` : '';
        case 'UNBLOCKED':
        case 'MAINTENANCE_ENDED':
            return d.to ? `New state: ${statusLabel(d.to)}` : '';
        default:
            return '';
    }
}

/** RSSI (dBm) → 0..4 bars and a severity color. */
export function rssiLevel(rssi) {
    if (rssi === null || rssi === undefined) return { bars: 0, color: '#8c8c98', label: 'No data' };
    if (rssi >= -60) return { bars: 4, color: '#22d35e', label: 'Excellent' };
    if (rssi >= -67) return { bars: 3, color: '#22d35e', label: 'Good' };
    if (rssi >= -75) return { bars: 2, color: '#fcbb00', label: 'Weak' };
    return { bars: 1, color: '#ff5a5a', label: 'Very weak' };
}

// ---- Proxy accounts (Phase 4) ----------------------------------------------
// Same validated hues as the device states; icon + label always.
export const PROXY_STATUS = {
    ACTIVE: { label: 'Active', color: '#22d35e', icon: CheckCircle2, hint: 'Can open new sessions' },
    SUSPENDED: { label: 'Suspended', color: '#fcbb00', icon: PauseCircle, hint: 'New connections temporarily blocked' },
    LIMIT_REACHED: { label: 'Exhausted', color: '#ff8a4c', icon: Gauge, hint: 'The data allowance ran out; the account can no longer be used' },
    REVOKED: { label: 'Revoked', color: '#ff5a5a', icon: Ban, hint: 'Credential permanently revoked' },
};

export const PROXY_STATUS_ORDER = ['ACTIVE', 'SUSPENDED', 'LIMIT_REACHED', 'REVOKED'];

/** States no action brings back. */
export const PROXY_FINAL_STATUSES = ['LIMIT_REACHED', 'REVOKED'];

export const CLIENT_STATUS = {
    ACTIVE: { label: 'Active', color: '#22d35e', icon: CheckCircle2 },
    INACTIVE: { label: 'Inactive', color: '#8c8c98', icon: CircleDashed },
};

export const SESSION_STATUS = {
    ACTIVE: { label: 'Active', color: '#22d35e', icon: CheckCircle2 },
    CLOSED: { label: 'Closed', color: '#8c8c98', icon: CheckCheck },
};

export const SELECTION_MODES = {
    FIXED: { label: 'Fixed device', short: 'Fixed' },
    RANDOM_POOL: { label: 'Random pool', short: 'Pool' },
};

export const ROTATION_MODES = {
    RANDOM: { label: 'Random on each new session', hint: 'Any eligible device; may repeat.' },
    ROTATE: { label: 'A different device on each new session', hint: 'Avoids repeating the device from the previous session.' },
    STICKY: { label: 'Sticky session', hint: 'New connections from the same source IP keep the device for a period.' },
};

export const OFFLINE_POLICIES = {
    REJECT: { label: 'Reject connections', hint: 'The account stays active; the gateway rejects until the device returns.' },
    SUSPEND: { label: 'Suspend automatically', hint: 'The account is suspended and reactivated when the device returns.' },
};

export const PROTOCOLS = {
    HTTP: { label: 'HTTP', hint: 'Proxy for HTTP requests' },
    CONNECT: { label: 'HTTPS CONNECT', hint: 'TCP tunnel for HTTPS connections' },
    SOCKS5: { label: 'SOCKS5', hint: 'SOCKS version 5 with username and password' },
};

export const LIMIT_LABELS = {
    data_exhausted: 'data allowance exhausted',
    device_unavailable: 'device unavailable',
};

export const PROXY_AUDIT_LABELS = {
    CREATED: 'Account created',
    UPDATED: 'Settings changed',
    SUSPENDED: 'Suspended',
    REACTIVATED: 'Reactivated',
    REVOKED: 'Revoked',
    DELETED: 'Deleted',
    CREDENTIALS_ROTATED: 'New credentials generated',
    SESSIONS_TERMINATED: 'Sessions terminated',
    LIMIT_REACHED: 'Allowance exhausted',
    DEVICE_UNAVAILABLE: 'Device unavailable',
    DEVICE_AVAILABLE: 'Device returned',
};

const ACCOUNT_FIELD_LABELS = {
    client_id: 'client',
    description: 'description',
    selection_mode: 'mode',
    fixed_device_id: 'device',
    pool_scope: 'pool scope',
    rotation_mode: 'rotation',
    max_sessions_per_device: 'sessions per device',
    sticky_session_seconds: 'sticky session',
    offline_policy: 'offline policy',
    max_total_bytes: 'data allowance',
    max_concurrent_sessions: 'concurrent sessions',
    destination_policy: 'destinations',
    protocols: 'protocols',
    devices: 'pool devices',
};

/** One-line description of an audit entry. */
export function describeAudit(entry) {
    const m = entry.metadata ?? {};
    switch (entry.action) {
        case 'UPDATED':
            return (m.fields ?? []).map((f) => ACCOUNT_FIELD_LABELS[f] ?? f).join(', ');
        case 'SUSPENDED':
            return [m.reason, m.terminate_sessions ? 'sessions terminated' : null].filter(Boolean).join(' · ');
        case 'REVOKED':
            return m.reason ?? '';
        case 'REACTIVATED':
            return m.to && m.to !== 'ACTIVE' ? `still ${PROXY_STATUS[m.to]?.label.toLowerCase() ?? m.to}` : '';
        case 'CREDENTIALS_ROTATED':
            return m.old_username && m.new_username && m.old_username !== m.new_username
                ? `${m.old_username} → ${m.new_username}`
                : 'same username, new password';
        case 'SESSIONS_TERMINATED':
            return m.session_id ? `session ${String(m.session_id).slice(0, 8)}` : `${m.active_sessions ?? 0} active session(s)`;
        case 'LIMIT_REACHED':
        case 'DEVICE_UNAVAILABLE':
            return LIMIT_LABELS[m.reason] ?? '';
        default:
            return '';
    }
}
