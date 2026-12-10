package proxy

import (
	"context"
	"sync"
	"time"

	"github.com/wyrm-ng/gateway/internal/store"
)

// acctCtx is the gateway's live view of one proxy account. Fields in the first
// group are guarded by Manager.mu; the byte-accounting group has its own mutex
// so the hot path never contends with the account map.
type acctCtx struct {
	username string
	id       int64

	// Manager.mu guards these.
	acct       *store.Account
	loadedAt   time.Time
	count      int           // live sessions (this account)
	perDevice  map[int64]int // live sessions per device (this account)
	lastDevice int64         // for ROTATE
	sticky     map[string]stickyPin
	sessions   map[string]*Session

	// bmu guards the usage accounting.
	bmu         sync.Mutex
	maxTotal    int64 // data package in bytes; 0 = none
	baseUsed    int64 // used bytes read from the DB when this context was seeded
	localUsed   int64 // bytes accounted since the seed (flushed or pending)
	pendingUp   int64
	pendingDown int64
	pendingSecs int64
	buckets     map[bucketKey]*bucketAgg
}

type bucketKey struct {
	deviceID int64
	hour     int64 // unix seconds at the top of the hour (UTC)
}

type bucketAgg struct {
	up       int64
	down     int64
	sessions int64
	duration int64
}

func hourStart(t time.Time) int64 {
	return t.UTC().Truncate(time.Hour).Unix()
}

func (ac *acctCtx) setMax(v int64) {
	ac.bmu.Lock()
	ac.maxTotal = v
	ac.bmu.Unlock()
}

// remaining is the data left in the package. It can be zero or negative.
func (ac *acctCtx) remaining() int64 {
	ac.bmu.Lock()
	defer ac.bmu.Unlock()
	return ac.maxTotal - ac.baseUsed - ac.localUsed
}

// account adds transferred bytes and reports whether this pushed the account
// to (or past) its package. exhausted is reported only on the transition, so
// the caller triggers termination exactly once.
func (ac *acctCtx) account(deviceID int64, up, down int64, now time.Time) (exhausted bool) {
	ac.bmu.Lock()
	defer ac.bmu.Unlock()
	before := ac.baseUsed + ac.localUsed
	ac.localUsed += up + down
	ac.pendingUp += up
	ac.pendingDown += down

	b := ac.bucketLocked(deviceID, now)
	b.up += up
	b.down += down

	if ac.maxTotal > 0 {
		after := ac.baseUsed + ac.localUsed
		if before < ac.maxTotal && after >= ac.maxTotal {
			return true
		}
	}
	return false
}

func (ac *acctCtx) openBucket(deviceID int64, now time.Time) {
	ac.bmu.Lock()
	ac.bucketLocked(deviceID, now).sessions++
	ac.bmu.Unlock()
}

func (ac *acctCtx) closeBucket(deviceID int64, now time.Time, durationSecs int64) {
	ac.bmu.Lock()
	ac.bucketLocked(deviceID, now).duration += durationSecs
	ac.pendingSecs += durationSecs
	ac.bmu.Unlock()
}

func (ac *acctCtx) bucketLocked(deviceID int64, now time.Time) *bucketAgg {
	k := bucketKey{deviceID: deviceID, hour: hourStart(now)}
	b := ac.buckets[k]
	if b == nil {
		b = &bucketAgg{}
		ac.buckets[k] = b
	}
	return b
}

func (ac *acctCtx) hasPending() bool {
	ac.bmu.Lock()
	defer ac.bmu.Unlock()
	if ac.pendingUp != 0 || ac.pendingDown != 0 || ac.pendingSecs != 0 {
		return true
	}
	return len(ac.buckets) > 0
}

// flushAccount writes an account's pending usage to the database, then clears
// it. Both the proxy_accounts counters and the per-hour proxy_usage rows are
// updated (docs/PROXY-ACCOUNTS.md §6).
func (m *Manager) flushAccount(ac *acctCtx) {
	ac.bmu.Lock()
	up, down, secs := ac.pendingUp, ac.pendingDown, ac.pendingSecs
	ac.pendingUp, ac.pendingDown, ac.pendingSecs = 0, 0, 0

	type flushed struct {
		key bucketKey
		agg bucketAgg
	}
	var buckets []flushed
	for k, b := range ac.buckets {
		if b.up != 0 || b.down != 0 || b.sessions != 0 || b.duration != 0 {
			buckets = append(buckets, flushed{key: k, agg: *b})
		}
		delete(ac.buckets, k)
	}
	ac.bmu.Unlock()

	if up == 0 && down == 0 && secs == 0 && len(buckets) == 0 {
		return
	}

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()

	if up != 0 || down != 0 || secs != 0 {
		if err := m.store.AddAccountUsage(ctx, ac.id, up, down, secs); err != nil {
			m.log.Warn("could not flush account usage", "err", err, "account", ac.id)
		}
	}
	for _, b := range buckets {
		ps := time.Unix(b.key.hour, 0).UTC()
		if err := m.store.RecordUsageBucket(ctx, ac.id, b.key.deviceID, ps, b.agg.up, b.agg.down, b.agg.sessions, b.agg.duration); err != nil {
			m.log.Warn("could not flush usage bucket", "err", err, "account", ac.id, "device", b.key.deviceID)
		}
	}
}
