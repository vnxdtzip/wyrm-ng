// Spec modules (§3) that arrive in later phases.
export const UPCOMING_MODULES = {
    firmware: {
        title: 'Firmware',
        phase: 6,
        summary: 'Firmware distribution for the ESP32-S3 agents.',
        features: ['Signed OTA', 'Per-device versions and staged rollout', 'Secure Boot and Flash Encryption'],
    },
    logs: {
        title: 'Logs & audit',
        phase: 6,
        summary: 'Audit trail of administrative actions and system events.',
        features: ['Who did what and when', 'Filters by user, device and period', 'Configurable retention'],
    },
    configuracoes: {
        title: 'Settings',
        phase: 6,
        summary: 'System parameters and admin-panel user management.',
        features: ['Users and roles (ADMIN, OPERATOR and VIEWER)', 'Heartbeat intervals and default limits', 'Gateway port and destination policy'],
    },
};
