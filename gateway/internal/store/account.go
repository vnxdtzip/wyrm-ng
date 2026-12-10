package store

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"strings"

	"github.com/wyrm-ng/gateway/internal/netguard"
)

// ErrNoAccount means no account has that username (soft-deleted ones excluded).
var ErrNoAccount = errors.New("store: no such account")

// LoadAccount reads the account, its enabled protocols and (for RANDOM_POOL)
// its device overrides. It does not verify the password or status; the proxy
// layer does that so a failure reason can be logged without an extra query.
func (s *Store) LoadAccount(ctx context.Context, username string) (*Account, error) {
	const q = `SELECT id, username, password_hash, status,
		max_total_bytes, used_upload_bytes, used_download_bytes,
		max_concurrent_sessions, max_sessions_per_device, sticky_session_seconds,
		selection_mode, fixed_device_id, pool_scope, rotation_mode,
		destination_policy
	FROM proxy_accounts
	WHERE username = ? AND deleted_at IS NULL`

	var (
		a          Account
		maxTotal   sql.NullInt64
		maxConc    sql.NullInt64
		maxPerDev  sql.NullInt64
		sticky     sql.NullInt64
		fixedDev   sql.NullInt64
		poolScope  sql.NullString
		rotation   sql.NullString
		policyJSON sql.NullString
	)
	err := s.queryRow(ctx, q, username).Scan(
		&a.ID, &a.Username, &a.PasswordHash, &a.Status,
		&maxTotal, &a.UsedUploadBytes, &a.UsedDownloadBytes,
		&maxConc, &maxPerDev, &sticky,
		&a.SelectionMode, &fixedDev, &poolScope, &rotation,
		&policyJSON,
	)
	if errors.Is(err, sql.ErrNoRows) {
		return nil, ErrNoAccount
	}
	if err != nil {
		return nil, err
	}

	a.MaxTotalBytes = maxTotal.Int64
	a.MaxConcurrent = int(maxConc.Int64)
	a.MaxSessionsPerDev = int(maxPerDev.Int64)
	a.StickySeconds = int(sticky.Int64)
	a.FixedDeviceID = fixedDev.Int64
	a.PoolScope = strings.ToUpper(poolScope.String)
	a.RotationMode = strings.ToUpper(rotation.String)
	if a.PoolScope == "" {
		a.PoolScope = PoolScopeAll
	}
	if a.RotationMode == "" {
		a.RotationMode = RotationRandom
	}

	if policyJSON.Valid && strings.TrimSpace(policyJSON.String) != "" {
		if err := json.Unmarshal([]byte(policyJSON.String), &a.Policy); err != nil {
			// A malformed policy must not widen access: fall back to the
			// safe default (ports 80/443, any public host).
			a.Policy = netguard.Policy{}
		}
	}

	if err := s.loadProtocols(ctx, &a); err != nil {
		return nil, err
	}
	if a.SelectionMode == SelectionRandomPool {
		if err := s.loadDeviceOverrides(ctx, &a); err != nil {
			return nil, err
		}
	}
	return &a, nil
}

func (s *Store) loadProtocols(ctx context.Context, a *Account) error {
	rows, err := s.query(ctx, `SELECT protocol, enabled FROM proxy_account_protocols WHERE proxy_account_id = ?`, a.ID)
	if err != nil {
		return err
	}
	defer rows.Close()
	a.Protocols = make(map[string]bool)
	for rows.Next() {
		var proto string
		var enabled boolish
		if err := rows.Scan(&proto, &enabled); err != nil {
			return err
		}
		if bool(enabled) {
			a.Protocols[strings.ToUpper(proto)] = true
		}
	}
	return rows.Err()
}

func (s *Store) loadDeviceOverrides(ctx context.Context, a *Account) error {
	rows, err := s.query(ctx, `SELECT device_id, enabled FROM proxy_account_devices WHERE proxy_account_id = ?`, a.ID)
	if err != nil {
		return err
	}
	defer rows.Close()
	a.deviceEnabled = make(map[int64]bool)
	for rows.Next() {
		var id int64
		var enabled boolish
		if err := rows.Scan(&id, &enabled); err != nil {
			return err
		}
		a.deviceEnabled[id] = bool(enabled)
	}
	return rows.Err()
}

// ServiceableDevices lists devices that may currently carry traffic:
// ONLINE, AUTHENTICATED and not removed. The caller still has to confirm each
// one has a live tunnel and apply the account's pool rules.
func (s *Store) ServiceableDevices(ctx context.Context) ([]Device, error) {
	const q = `SELECT id, device_uid, status, auth_state, pool_enabled, max_sessions, public_ip
		FROM devices
		WHERE status = 'ONLINE' AND auth_state = 'AUTHENTICATED' AND deleted_at IS NULL`
	rows, err := s.query(ctx, q)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	var out []Device
	for rows.Next() {
		var d Device
		var ip sql.NullString
		var pool boolish
		if err := rows.Scan(&d.ID, &d.UID, &d.Status, &d.AuthState, &pool, &d.MaxSessions, &ip); err != nil {
			return nil, err
		}
		d.PoolEnabled = bool(pool)
		d.PublicIP = ip.String
		out = append(out, d)
	}
	return out, rows.Err()
}

// GetDevice loads one device by id (for FIXED selection), or nil if it is not
// serviceable or does not exist.
func (s *Store) GetDevice(ctx context.Context, id int64) (*Device, error) {
	const q = `SELECT id, device_uid, status, auth_state, pool_enabled, max_sessions, public_ip
		FROM devices WHERE id = ? AND deleted_at IS NULL`
	var d Device
	var ip sql.NullString
	var pool boolish
	err := s.queryRow(ctx, q, id).Scan(&d.ID, &d.UID, &d.Status, &d.AuthState, &pool, &d.MaxSessions, &ip)
	if errors.Is(err, sql.ErrNoRows) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	d.PoolEnabled = bool(pool)
	d.PublicIP = ip.String
	return &d, nil
}

// PoolAllows reports whether a RANDOM_POOL account may use a given device,
// applying pool_scope and the proxy_account_devices overrides.
func (a *Account) PoolAllows(deviceID int64) bool {
	switch a.PoolScope {
	case PoolScopeSelected:
		return a.deviceEnabled[deviceID] // must be explicitly enabled
	default: // ALL: every eligible device except those explicitly excluded
		en, ok := a.deviceEnabled[deviceID]
		return !ok || en
	}
}
