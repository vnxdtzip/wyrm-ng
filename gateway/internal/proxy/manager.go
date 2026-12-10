// Package proxy ties the proxy frontends (HTTP/CONNECT, SOCKS5) to the device
// tunnels. It validates a login against the shared database (docs/PROXY-
// ACCOUNTS.md §2), picks an exit device (§3), enforces the destination rules
// (§4), and records sessions and usage while counting bytes so an account
// stops the moment its data package runs out (§6).
package proxy

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/netip"
	"strings"
	"sync"
	"time"

	"github.com/google/uuid"
	"golang.org/x/crypto/bcrypt"

	"github.com/wyrm-ng/gateway/internal/netguard"
	"github.com/wyrm-ng/gateway/internal/store"
	"github.com/wyrm-ng/gateway/internal/tunnel"
)

// DenyReason classifies why a connection was refused, so each frontend can map
// it to the right wire response without leaking the real reason to the client.
type DenyReason int

const (
	DenyAuth        DenyReason = iota // bad username/password
	DenyForbidden                     // policy or destination rule
	DenyUnavailable                   // no device, no capacity, resolution failed
	DenyLimit                         // data package exhausted / account not active
)

type DialError struct {
	Reason DenyReason
	Err    error
}

func (e *DialError) Error() string { return e.Err.Error() }
func (e *DialError) Unwrap() error { return e.Err }

func deny(r DenyReason, format string, a ...any) *DialError {
	return &DialError{Reason: r, Err: fmt.Errorf(format, a...)}
}

// ManagerConfig tunes caching and usage flushing.
type ManagerConfig struct {
	CacheTTL       time.Duration // how long a loaded account / verified password stays trusted
	DeviceListTTL  time.Duration // how long the serviceable-device list is cached
	FlushInterval  time.Duration // how often pending usage is written to the DB
	StickyFallback time.Duration // sticky TTL when the account leaves sticky_session_seconds unset
	DialTimeout    time.Duration // deadline for opening a stream on the agent
}

func (c ManagerConfig) withDefaults() ManagerConfig {
	if c.CacheTTL <= 0 {
		c.CacheTTL = 60 * time.Second
	}
	if c.DeviceListTTL <= 0 {
		c.DeviceListTTL = 2 * time.Second
	}
	if c.FlushInterval <= 0 {
		c.FlushInterval = 5 * time.Second
	}
	if c.StickyFallback <= 0 {
		c.StickyFallback = 10 * time.Minute
	}
	if c.DialTimeout <= 0 {
		c.DialTimeout = 30 * time.Second
	}
	return c
}

// Manager is safe for concurrent use by all frontends.
type Manager struct {
	store   *store.Store
	reg     *tunnel.Registry
	log     *slog.Logger
	cfg     ManagerConfig
	now     func() time.Time
	resolve func(ctx context.Context, host string) ([]netip.Addr, error)

	mu       sync.Mutex
	accounts map[string]*acctCtx // by username
	byID     map[int64]*acctCtx  // by account id (for control-channel lookups)
	devSess  map[int64]int       // global live session count per device id
	pwCache  map[string]pwEntry  // username|sha(pass) -> verified + expiry

	devMu     sync.Mutex
	devCache  []store.Device
	devCached time.Time
}

type pwEntry struct {
	ok      bool
	expires time.Time
}

func NewManager(st *store.Store, reg *tunnel.Registry, log *slog.Logger, cfg ManagerConfig) *Manager {
	m := &Manager{
		store:    st,
		reg:      reg,
		log:      log,
		cfg:      cfg.withDefaults(),
		now:      time.Now,
		accounts: make(map[string]*acctCtx),
		byID:     make(map[int64]*acctCtx),
		devSess:  make(map[int64]int),
		pwCache:  make(map[string]pwEntry),
	}
	m.resolve = m.defaultResolve
	return m
}

func (m *Manager) defaultResolve(ctx context.Context, host string) ([]netip.Addr, error) {
	if ip, err := netip.ParseAddr(host); err == nil {
		return []netip.Addr{ip}, nil
	}
	return net.DefaultResolver.LookupNetIP(ctx, "ip4", host)
}

// Run flushes pending usage until the context is cancelled, then flushes a
// final time.
func (m *Manager) Run(ctx context.Context) {
	t := time.NewTicker(m.cfg.FlushInterval)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			m.flushAll()
			return
		case <-t.C:
			m.flushAll()
		}
	}
}

// DialRequest is one proxy connection a frontend wants to open.
type DialRequest struct {
	Protocol string // HTTP | CONNECT | SOCKS5
	Username string
	Password string
	Host     string
	Port     uint16
	SourceIP string
}

// Dial validates the request, opens a stream on a chosen device and returns a
// live Session ready to pipe. On refusal it returns a *DialError.
func (m *Manager) Dial(ctx context.Context, req DialRequest) (*Session, *DialError) {
	protocol := strings.ToUpper(req.Protocol)

	ac, err := m.account(ctx, req.Username)
	if err != nil {
		return nil, err
	}
	if !m.verifyPassword(ac, req.Password) {
		return nil, deny(DenyAuth, "bad password")
	}

	m.mu.Lock()
	snap := ac.acct
	m.mu.Unlock()

	switch snap.Status {
	case store.StatusActive:
	case store.StatusLimitReached, store.StatusExpired:
		return nil, deny(DenyLimit, "account %s", snap.Status)
	default:
		return nil, deny(DenyAuth, "account %s", snap.Status)
	}
	if ac.remaining() <= 0 {
		m.exhaust(ac.id, "LIMIT_REACHED")
		return nil, deny(DenyLimit, "data package exhausted")
	}

	if err := netguard.CheckPort(req.Port, snap.Policy); err != nil {
		return nil, deny(DenyForbidden, "%v", err)
	}
	if err := netguard.CheckHostname(req.Host, snap.Policy); err != nil {
		return nil, deny(DenyForbidden, "%v", err)
	}

	ip, err := m.resolveAllowed(ctx, req.Host)
	if err != nil {
		return nil, err
	}

	// Choose a device and reserve a slot in one critical section so the
	// capacity counts cannot race.
	chosen, reserveErr := m.reserve(ctx, ac, snap, req.SourceIP)
	if reserveErr != nil {
		return nil, reserveErr
	}

	dev := m.reg.Get(chosen.deviceID)
	if dev == nil {
		m.release(ac, chosen.deviceID)
		return nil, deny(DenyUnavailable, "device tunnel gone")
	}

	openCtx, cancel := context.WithTimeout(ctx, m.cfg.DialTimeout)
	stream, oerr := dev.Open(openCtx, ip, req.Port)
	cancel()
	if oerr != nil {
		m.release(ac, chosen.deviceID)
		var oe *tunnel.OpenError
		if errors.As(oerr, &oe) {
			switch oe.Reason {
			case tunnel.OpenFailForbidden:
				return nil, deny(DenyForbidden, "agent refused destination")
			default:
				return nil, deny(DenyUnavailable, "agent could not connect: %v", oe)
			}
		}
		return nil, deny(DenyUnavailable, "open failed: %v", oerr)
	}

	sess := &Session{
		id:        uuid.NewString(),
		protocol:  protocol,
		accountID: ac.id,
		deviceID:  chosen.deviceID,
		stream:    stream,
		mgr:       m,
		ac:        ac,
		startedAt: m.now(),
		destHost:  req.Host,
		destPort:  req.Port,
	}

	m.mu.Lock()
	ac.sessions[sess.id] = sess
	ac.lastDevice = chosen.deviceID
	m.mu.Unlock()

	ac.openBucket(chosen.deviceID, sess.startedAt)

	if err := m.store.OpenSession(ctx, store.Session{
		ID: sess.id, AccountID: ac.id, DeviceID: chosen.deviceID, Protocol: protocol,
		SourceIP: req.SourceIP, ExitIP: chosen.exitIP, DestHost: req.Host, DestPort: req.Port,
		StartedAt: sess.startedAt,
	}); err != nil {
		m.log.Warn("could not record session open", "err", err, "session", sess.id)
	}
	return sess, nil
}

// CheckLogin validates a username/password and that the account may carry
// traffic, without opening a connection. Frontends that authenticate before
// they know the destination (SOCKS5's user/pass sub-negotiation) use it; it
// applies exactly the same account checks as the start of Dial.
func (m *Manager) CheckLogin(ctx context.Context, username, password string) *DialError {
	ac, err := m.account(ctx, username)
	if err != nil {
		return err
	}
	if !m.verifyPassword(ac, password) {
		return deny(DenyAuth, "bad password")
	}
	m.mu.Lock()
	snap := ac.acct
	m.mu.Unlock()
	switch snap.Status {
	case store.StatusActive:
	case store.StatusLimitReached, store.StatusExpired:
		return deny(DenyLimit, "account %s", snap.Status)
	default:
		return deny(DenyAuth, "account %s", snap.Status)
	}
	if ac.remaining() <= 0 {
		m.exhaust(ac.id, "LIMIT_REACHED")
		return deny(DenyLimit, "data package exhausted")
	}
	return nil
}

// resolveAllowed resolves a host to the first public IPv4 the policy permits.
func (m *Manager) resolveAllowed(ctx context.Context, host string) (netip.Addr, *DialError) {
	addrs, err := m.resolve(ctx, host)
	if err != nil || len(addrs) == 0 {
		return netip.Addr{}, deny(DenyUnavailable, "cannot resolve %q", host)
	}
	var lastForbidden error
	for _, ip := range addrs {
		ip = ip.Unmap()
		if !ip.Is4() {
			continue // the agent dials IPv4 only
		}
		if err := netguard.CheckResolvedIP(ip); err != nil {
			lastForbidden = err
			continue
		}
		return ip, nil
	}
	if lastForbidden != nil {
		return netip.Addr{}, deny(DenyForbidden, "%v", lastForbidden)
	}
	return netip.Addr{}, deny(DenyUnavailable, "no usable IPv4 for %q", host)
}

// reserve picks a device under the lock and increments its live counters.
func (m *Manager) reserve(ctx context.Context, ac *acctCtx, snap *store.Account, sourceIP string) (candidate, *DialError) {
	devices, err := m.serviceableDevices(ctx)
	if err != nil {
		return candidate{}, deny(DenyUnavailable, "device lookup: %v", err)
	}

	m.mu.Lock()
	defer m.mu.Unlock()

	if snap.MaxConcurrent > 0 && ac.count >= snap.MaxConcurrent {
		return candidate{}, deny(DenyUnavailable, "account at max concurrent sessions")
	}

	var cands []candidate
	for i := range devices {
		d := &devices[i]
		if m.reg.Get(d.ID) == nil {
			continue // no live tunnel
		}
		if snap.SelectionMode == store.SelectionRandomPool {
			if !d.PoolEnabled || !snap.PoolAllows(d.ID) {
				continue
			}
		}
		if d.MaxSessions > 0 && m.devSess[d.ID] >= d.MaxSessions {
			continue // device full (all accounts)
		}
		if snap.MaxSessionsPerDev > 0 && ac.perDevice[d.ID] >= snap.MaxSessionsPerDev {
			continue // this account's per-device cap
		}
		cands = append(cands, candidate{deviceID: d.ID, exitIP: d.PublicIP})
	}

	stickyTTL := m.cfg.StickyFallback
	if snap.StickySeconds > 0 {
		stickyTTL = time.Duration(snap.StickySeconds) * time.Second
	}
	chosen, ok := selectDevice(snap, cands, ac.lastDevice, sourceIP, ac.sticky, m.now(), stickyTTL)
	if !ok {
		return candidate{}, deny(DenyUnavailable, "no device available")
	}
	m.devSess[chosen.deviceID]++
	ac.perDevice[chosen.deviceID]++
	ac.count++
	return chosen, nil
}

func (m *Manager) release(ac *acctCtx, deviceID int64) {
	m.mu.Lock()
	defer m.mu.Unlock()
	m.releaseLocked(ac, deviceID)
}

func (m *Manager) releaseLocked(ac *acctCtx, deviceID int64) {
	if m.devSess[deviceID] > 0 {
		m.devSess[deviceID]--
	}
	if ac.perDevice[deviceID] > 0 {
		ac.perDevice[deviceID]--
	}
	if ac.count > 0 {
		ac.count--
	}
}

// account returns the cached account context, loading it from the DB when it
// is missing or (while idle) stale. A context with live sessions is reused and
// its snapshot refreshed, never rebuilt, so the byte accounting is kept.
func (m *Manager) account(ctx context.Context, username string) (*acctCtx, *DialError) {
	m.mu.Lock()
	ac, ok := m.accounts[username]
	fresh := ok && m.now().Sub(ac.loadedAt) < m.cfg.CacheTTL
	m.mu.Unlock()
	if ok && fresh {
		return ac, nil
	}

	loaded, err := m.store.LoadAccount(ctx, username)
	if err != nil {
		if errors.Is(err, store.ErrNoAccount) {
			return nil, deny(DenyAuth, "no such account")
		}
		return nil, deny(DenyUnavailable, "account lookup: %v", err)
	}

	m.mu.Lock()
	defer m.mu.Unlock()
	if ac, ok := m.accounts[username]; ok {
		ac.acct = loaded
		ac.loadedAt = m.now()
		ac.setMax(loaded.MaxTotalBytes)
		m.byID[loaded.ID] = ac
		return ac, nil
	}
	ac = &acctCtx{
		username:  username,
		id:        loaded.ID,
		acct:      loaded,
		loadedAt:  m.now(),
		perDevice: make(map[int64]int),
		sticky:    make(map[string]stickyPin),
		sessions:  make(map[string]*Session),
		buckets:   make(map[bucketKey]*bucketAgg),
	}
	ac.maxTotal = loaded.MaxTotalBytes
	ac.baseUsed = loaded.UsedUploadBytes + loaded.UsedDownloadBytes
	m.accounts[username] = ac
	m.byID[loaded.ID] = ac
	return ac, nil
}

func (m *Manager) verifyPassword(ac *acctCtx, password string) bool {
	sum := sha256.Sum256([]byte(password))
	key := ac.username + "|" + hex.EncodeToString(sum[:])

	m.mu.Lock()
	if e, ok := m.pwCache[key]; ok && m.now().Before(e.expires) {
		m.mu.Unlock()
		return e.ok
	}
	hash := ac.acct.PasswordHash
	m.mu.Unlock()

	ok := bcrypt.CompareHashAndPassword([]byte(normalizeBcrypt(hash)), []byte(password)) == nil

	m.mu.Lock()
	m.pwCache[key] = pwEntry{ok: ok, expires: m.now().Add(m.cfg.CacheTTL)}
	m.mu.Unlock()
	return ok
}

// normalizeBcrypt rewrites PHP's "$2y$" prefix to "$2b$", which Go's bcrypt
// accepts; the two are the same algorithm and the hashes are interchangeable.
func normalizeBcrypt(hash string) string {
	if strings.HasPrefix(hash, "$2y$") {
		return "$2b$" + hash[4:]
	}
	return hash
}

func (m *Manager) serviceableDevices(ctx context.Context) ([]store.Device, error) {
	m.devMu.Lock()
	defer m.devMu.Unlock()
	if m.devCache != nil && m.now().Sub(m.devCached) < m.cfg.DeviceListTTL {
		return m.devCache, nil
	}
	devices, err := m.store.ServiceableDevices(ctx)
	if err != nil {
		return nil, err
	}
	m.devCache = devices
	m.devCached = m.now()
	return devices, nil
}

// endSession is called once per session when its pipes finish. It releases the
// capacity slot, removes the session, and persists the final totals.
func (m *Manager) endSession(sess *Session, reason string) {
	m.mu.Lock()
	if _, ok := sess.ac.sessions[sess.id]; !ok {
		m.mu.Unlock()
		return // already ended
	}
	delete(sess.ac.sessions, sess.id)
	m.releaseLocked(sess.ac, sess.deviceID)
	m.mu.Unlock()

	up, down := sess.bytes()
	ended := m.now()
	dur := int64(ended.Sub(sess.startedAt).Seconds())
	sess.ac.closeBucket(sess.deviceID, ended, dur)
	m.flushAccount(sess.ac)

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	if err := m.store.CloseSession(ctx, sess.id, ended, up, down, dur, reason); err != nil {
		m.log.Warn("could not record session close", "err", err, "session", sess.id)
	}
}

// exhaust terminates every live session of an account and marks it out of data
// in the database. Safe to call more than once.
func (m *Manager) exhaust(accountID int64, reason string) {
	m.mu.Lock()
	ac := m.byID[accountID]
	if ac == nil {
		m.mu.Unlock()
		return
	}
	sessions := make([]*Session, 0, len(ac.sessions))
	for _, s := range ac.sessions {
		sessions = append(sessions, s)
	}
	m.mu.Unlock()

	for _, s := range sessions {
		s.terminate(reason)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	if err := m.store.ExhaustAccount(ctx, accountID); err != nil {
		m.log.Warn("could not mark account exhausted", "err", err, "account", accountID)
	}
}

// --- control-channel reactions (docs/PROXY-ACCOUNTS.md §5) -------------------

// InvalidateAccounts drops cached state for the given usernames and, when
// terminate is set, closes their live sessions. Called by the Redis listener.
func (m *Manager) InvalidateAccounts(usernames []string, terminate bool, reason string) {
	var toClose []*Session
	m.mu.Lock()
	for _, u := range usernames {
		ac := m.accounts[u]
		if ac == nil {
			continue
		}
		ac.loadedAt = time.Time{} // force a reload on the next connection
		for k := range m.pwCache {
			if strings.HasPrefix(k, u+"|") {
				delete(m.pwCache, k)
			}
		}
		if terminate {
			for _, s := range ac.sessions {
				toClose = append(toClose, s)
			}
		}
	}
	m.mu.Unlock()
	for _, s := range toClose {
		s.terminate(reason)
	}
}

// DropAllCache forces every account to reload and clears the verified-password
// cache. Live sessions and their accounting are kept. Called when the control
// channel (re)subscribes, since a missed message may have changed anything.
func (m *Manager) DropAllCache() {
	m.mu.Lock()
	for _, ac := range m.accounts {
		ac.loadedAt = time.Time{}
	}
	m.pwCache = make(map[string]pwEntry)
	m.mu.Unlock()

	m.devMu.Lock()
	m.devCache = nil
	m.devMu.Unlock()
}

// InvalidateDeviceCache clears the serviceable-device list so the next
// connection re-reads it. Called when a device tunnel connects or drops.
func (m *Manager) InvalidateDeviceCache() {
	m.devMu.Lock()
	m.devCache = nil
	m.devMu.Unlock()
}

// TerminateSession closes one session by id.
func (m *Manager) TerminateSession(sessionID, reason string) {
	m.mu.Lock()
	var found *Session
	for _, ac := range m.accounts {
		if s, ok := ac.sessions[sessionID]; ok {
			found = s
			break
		}
	}
	m.mu.Unlock()
	if found != nil {
		found.terminate(reason)
	}
}

func (m *Manager) flushAll() {
	m.mu.Lock()
	accs := make([]*acctCtx, 0, len(m.accounts))
	for _, ac := range m.accounts {
		accs = append(accs, ac)
	}
	// Evict idle, fully-flushed accounts so a reload later re-reads fresh use.
	for name, ac := range m.accounts {
		if len(ac.sessions) == 0 && m.now().Sub(ac.loadedAt) > m.cfg.CacheTTL && !ac.hasPending() {
			delete(m.accounts, name)
			delete(m.byID, ac.id)
		}
	}
	m.mu.Unlock()
	for _, ac := range accs {
		m.flushAccount(ac)
	}
}
