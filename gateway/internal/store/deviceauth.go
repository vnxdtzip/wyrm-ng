package store

import (
	"context"
	"crypto/sha256"
	"crypto/subtle"
	"database/sql"
	"encoding/hex"
	"errors"
)

// DeviceAuth is the outcome of validating a tunnel credential.
type DeviceAuth struct {
	DeviceID int64
	OK       bool
	Reason   string
}

// AuthenticateDevice checks a device_uid + device_secret against the stored
// SHA-256 hash (App\Support\Secrets::hash). It refuses removed, blocked or
// not-yet-authenticated devices. The reason is for the log only.
func (s *Store) AuthenticateDevice(ctx context.Context, deviceUID, deviceSecret string) DeviceAuth {
	const q = `SELECT id, secret_hash, status, auth_state FROM devices
		WHERE device_uid = ? AND deleted_at IS NULL`
	var (
		id        int64
		hash      sql.NullString
		status    string
		authState string
	)
	err := s.queryRow(ctx, q, deviceUID).Scan(&id, &hash, &status, &authState)
	if errors.Is(err, sql.ErrNoRows) {
		return DeviceAuth{Reason: "unknown device"}
	}
	if err != nil {
		return DeviceAuth{Reason: "lookup error"}
	}
	if status == "BLOCKED" {
		return DeviceAuth{Reason: "device blocked"}
	}
	if authState != "AUTHENTICATED" || !hash.Valid {
		return DeviceAuth{Reason: "no valid credential"}
	}
	sum := sha256.Sum256([]byte(deviceSecret))
	presented := hex.EncodeToString(sum[:])
	if subtle.ConstantTimeCompare([]byte(presented), []byte(hash.String)) != 1 {
		return DeviceAuth{Reason: "secret mismatch"}
	}
	return DeviceAuth{DeviceID: id, OK: true}
}
