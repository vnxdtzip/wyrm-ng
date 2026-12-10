package proxy

import (
	"math/rand/v2"
	"time"

	"github.com/wyrm-ng/gateway/internal/store"
)

// candidate is a device that could serve a given account right now: it is
// serviceable, has a live tunnel, is allowed by the account's pool rules, and
// still has free capacity.
type candidate struct {
	deviceID int64
	exitIP   string
}

// selectDevice chooses an exit device for one connection, following
// docs/PROXY-ACCOUNTS.md §3. It returns the chosen candidate, or ok=false when
// none can serve. sticky maps a client source IP to the device it is pinned
// to; selectDevice reads and updates it for STICKY accounts.
func selectDevice(a *store.Account, cands []candidate, lastDevice int64, sourceIP string, sticky map[string]stickyPin, now time.Time, stickyTTL time.Duration) (candidate, bool) {
	if len(cands) == 0 {
		return candidate{}, false
	}
	if a.SelectionMode == store.SelectionFixed {
		// FIXED never switches: the one device or nothing.
		for _, c := range cands {
			if c.deviceID == a.FixedDeviceID {
				return c, true
			}
		}
		return candidate{}, false
	}

	switch a.RotationMode {
	case store.RotationSticky:
		if pin, ok := sticky[sourceIP]; ok && now.Before(pin.expires) {
			for _, c := range cands {
				if c.deviceID == pin.deviceID {
					sticky[sourceIP] = stickyPin{deviceID: c.deviceID, expires: now.Add(stickyTTL)}
					return c, true
				}
			}
		}
		c := cands[rand.IntN(len(cands))]
		sticky[sourceIP] = stickyPin{deviceID: c.deviceID, expires: now.Add(stickyTTL)}
		return c, true

	case store.RotationRotate:
		// Avoid the account's previous device when another is available.
		if lastDevice != 0 && len(cands) > 1 {
			filtered := make([]candidate, 0, len(cands))
			for _, c := range cands {
				if c.deviceID != lastDevice {
					filtered = append(filtered, c)
				}
			}
			if len(filtered) > 0 {
				return filtered[rand.IntN(len(filtered))], true
			}
		}
		return cands[rand.IntN(len(cands))], true

	default: // RANDOM
		return cands[rand.IntN(len(cands))], true
	}
}

type stickyPin struct {
	deviceID int64
	expires  time.Time
}
