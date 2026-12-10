package store

import "github.com/wyrm-ng/gateway/internal/netguard"

// Account statuses the gateway cares about.
const (
	StatusActive       = "ACTIVE"
	StatusSuspended    = "SUSPENDED"
	StatusLimitReached = "LIMIT_REACHED"
	StatusRevoked      = "REVOKED"
	StatusExpired      = "EXPIRED"
)

// Selection modes.
const (
	SelectionFixed      = "FIXED"
	SelectionRandomPool = "RANDOM_POOL"
)

// Pool scopes and rotation modes.
const (
	PoolScopeAll      = "ALL"
	PoolScopeSelected = "SELECTED"

	RotationRandom = "RANDOM"
	RotationRotate = "ROTATE"
	RotationSticky = "STICKY"
)

// Account is a proxy account loaded for a login attempt. It carries only what
// the gateway needs to validate the connection and choose an exit device.
type Account struct {
	ID           int64
	Username     string
	PasswordHash string
	Status       string

	MaxTotalBytes     int64 // data package; 0 means none → always exhausted
	UsedUploadBytes   int64
	UsedDownloadBytes int64
	MaxConcurrent     int // 0 = unlimited
	MaxSessionsPerDev int // 0 = unlimited (per device, this account)
	StickySeconds     int

	SelectionMode string
	FixedDeviceID int64 // 0 if none
	PoolScope     string
	RotationMode  string

	Protocols map[string]bool // enabled protocols, upper-case: HTTP, CONNECT, SOCKS5
	Policy    netguard.Policy

	// For RANDOM_POOL: device overrides from proxy_account_devices.
	// deviceEnabled[id] present and true → included (SELECTED) / allowed (ALL);
	// present and false → excluded.
	deviceEnabled map[int64]bool
}

// RemainingBytes is the data left in the package (never negative).
func (a *Account) RemainingBytes() int64 {
	r := a.MaxTotalBytes - a.UsedUploadBytes - a.UsedDownloadBytes
	if r < 0 {
		return 0
	}
	return r
}

// Device is a candidate exit device (devices row), with just the columns the
// gateway reads.
type Device struct {
	ID          int64
	UID         string
	Status      string // ONLINE, OFFLINE, …
	AuthState   string // AUTHENTICATED, REVOKED, …
	PoolEnabled bool
	MaxSessions int
	PublicIP    string // exit_ip recorded on the session
}
