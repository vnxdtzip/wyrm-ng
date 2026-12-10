package proxy

import (
	"bufio"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/json"
	"io"
	"log/slog"
	"math/big"
	"net"
	"net/netip"
	"strings"
	"sync"
	"testing"
	"time"

	"golang.org/x/crypto/bcrypt"

	"github.com/wyrm-ng/gateway/internal/store"
	"github.com/wyrm-ng/gateway/internal/tunnel"
)

const (
	testUID    = "ESP32-TESTDEVICE01"
	testSecret = "agent-secret-abc123"
	testUser   = "rg_tester"
	testPass   = "S3cretPass"
)

func discardLogger() *slog.Logger { return slog.New(slog.NewTextHandler(io.Discard, nil)) }

// --- schema & seed -----------------------------------------------------------

const schemaSQL = `
CREATE TABLE devices (
  id INTEGER PRIMARY KEY,
  device_uid TEXT UNIQUE,
  status TEXT, auth_state TEXT, secret_hash TEXT,
  pool_enabled INTEGER DEFAULT 1, max_sessions INTEGER DEFAULT 8,
  public_ip TEXT, deleted_at TEXT
);
CREATE TABLE proxy_accounts (
  id INTEGER PRIMARY KEY,
  username TEXT UNIQUE, password_hash TEXT, status TEXT,
  max_total_bytes INTEGER, used_upload_bytes INTEGER DEFAULT 0,
  used_download_bytes INTEGER DEFAULT 0, used_seconds INTEGER DEFAULT 0,
  max_concurrent_sessions INTEGER, max_sessions_per_device INTEGER,
  sticky_session_seconds INTEGER,
  selection_mode TEXT, fixed_device_id INTEGER,
  pool_scope TEXT, rotation_mode TEXT, destination_policy TEXT,
  status_reason TEXT, suspension_source TEXT, status_changed_at TEXT,
  last_used_at TEXT, updated_at TEXT, deleted_at TEXT
);
CREATE TABLE proxy_account_protocols (
  id INTEGER PRIMARY KEY, proxy_account_id INTEGER, protocol TEXT, enabled INTEGER
);
CREATE TABLE proxy_account_devices (
  id INTEGER PRIMARY KEY, proxy_account_id INTEGER, device_id INTEGER, enabled INTEGER
);
CREATE TABLE proxy_sessions (
  id TEXT PRIMARY KEY, proxy_account_id INTEGER, device_id INTEGER, protocol TEXT,
  source_ip TEXT, exit_ip TEXT, destination_host TEXT, destination_port INTEGER,
  started_at TEXT, ended_at TEXT, duration_seconds INTEGER,
  upload_bytes INTEGER DEFAULT 0, download_bytes INTEGER DEFAULT 0, total_bytes INTEGER DEFAULT 0,
  status TEXT, termination_reason TEXT, created_at TEXT, updated_at TEXT
);
CREATE TABLE proxy_usage (
  id INTEGER PRIMARY KEY AUTOINCREMENT, proxy_account_id INTEGER, device_id INTEGER,
  period_start TEXT, period_end TEXT,
  upload_bytes INTEGER DEFAULT 0, download_bytes INTEGER DEFAULT 0, total_bytes INTEGER DEFAULT 0,
  session_count INTEGER DEFAULT 0, duration_seconds INTEGER DEFAULT 0,
  created_at TEXT, updated_at TEXT,
  UNIQUE(proxy_account_id, device_id, period_start)
);
`

func phpBcrypt(t *testing.T, password string) string {
	t.Helper()
	h, err := bcrypt.GenerateFromPassword([]byte(password), bcrypt.DefaultCost)
	if err != nil {
		t.Fatal(err)
	}
	// Mimic Laravel, which emits the "$2y$" prefix.
	return "$2y$" + string(h)[4:]
}

type seed struct {
	maxTotalBytes int64
	protocols     []string
	selectionMode string
	fixedDeviceID int64
}

func openSeededStore(t *testing.T, s seed) *store.Store {
	t.Helper()
	st, err := store.Open(context.Background(), "sqlite::memory:")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { st.Close() })
	db := store.DB(st)
	for _, stmt := range strings.Split(schemaSQL, ";") {
		if strings.TrimSpace(stmt) == "" {
			continue
		}
		if _, err := db.Exec(stmt); err != nil {
			t.Fatalf("schema: %v\n%s", err, stmt)
		}
	}
	sum := sha256.Sum256([]byte(testSecret))
	if _, err := db.Exec(`INSERT INTO devices (id, device_uid, status, auth_state, secret_hash, pool_enabled, max_sessions, public_ip)
		VALUES (1, ?, 'ONLINE', 'AUTHENTICATED', ?, 1, 8, '198.51.100.200')`, testUID, hex.EncodeToString(sum[:])); err != nil {
		t.Fatal(err)
	}
	sel := s.selectionMode
	if sel == "" {
		sel = store.SelectionRandomPool
	}
	var fixed any
	if s.fixedDeviceID != 0 {
		fixed = s.fixedDeviceID
	}
	if _, err := db.Exec(`INSERT INTO proxy_accounts
		(id, username, password_hash, status, max_total_bytes, max_concurrent_sessions,
		 selection_mode, fixed_device_id, pool_scope, rotation_mode)
		VALUES (1, ?, ?, 'ACTIVE', ?, 4, ?, ?, 'ALL', 'RANDOM')`,
		testUser, phpBcrypt(t, testPass), s.maxTotalBytes, sel, fixed); err != nil {
		t.Fatal(err)
	}
	protocols := s.protocols
	if protocols == nil {
		protocols = []string{"HTTP", "CONNECT", "SOCKS5"}
	}
	for _, p := range protocols {
		if _, err := db.Exec(`INSERT INTO proxy_account_protocols (proxy_account_id, protocol, enabled) VALUES (1, ?, 1)`, p); err != nil {
			t.Fatal(err)
		}
	}
	return st
}

// --- TLS + tunnel server + echo agent ---------------------------------------

func selfSignedTLS(t *testing.T) *tls.Config {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	tmpl := x509.Certificate{
		SerialNumber: big.NewInt(1),
		Subject:      pkix.Name{CommonName: "rg-test"},
		NotBefore:    time.Now().Add(-time.Hour),
		NotAfter:     time.Now().Add(time.Hour),
		IPAddresses:  []net.IP{net.ParseIP("127.0.0.1")},
	}
	der, err := x509.CreateCertificate(rand.Reader, &tmpl, &tmpl, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	return &tls.Config{Certificates: []tls.Certificate{{Certificate: [][]byte{der}, PrivateKey: key}}}
}

type harness struct {
	st   *store.Store
	mgr  *Manager
	reg  *tunnel.Registry
	addr string
}

func newHarness(t *testing.T, s seed, resolveTo string) *harness {
	t.Helper()
	st := openSeededStore(t, s)
	reg := tunnel.NewRegistry()
	mgr := NewManager(st, reg, discardLogger(), ManagerConfig{FlushInterval: 20 * time.Millisecond})
	mgr.resolve = func(ctx context.Context, host string) ([]netip.Addr, error) {
		return []netip.Addr{netip.MustParseAddr(resolveTo)}, nil
	}

	ctx, cancel := context.WithCancel(context.Background())
	t.Cleanup(cancel)
	go mgr.Run(ctx)

	srv := tunnel.NewServer(selfSignedTLS(t), authAdapter{st}, reg, discardLogger(), tunnel.Config{}, mgr.InvalidateDeviceCache)
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { ln.Close() })
	go srv.Serve(ctx, ln)

	return &harness{st: st, mgr: mgr, reg: reg, addr: ln.Addr().String()}
}

type authAdapter struct{ st *store.Store }

func (a authAdapter) Authenticate(ctx context.Context, uid, secret, ip string) tunnel.AuthResult {
	r := a.st.AuthenticateDevice(ctx, uid, secret)
	return tunnel.AuthResult{DeviceID: r.DeviceID, OK: r.OK, Reason: r.Reason}
}

// startEchoAgent dials the tunnel, authenticates and echoes every stream's
// data back, replenishing windows in both directions.
func startEchoAgent(t *testing.T, addr, uid, secret string) {
	t.Helper()
	conn, err := tls.Dial("tcp", addr, &tls.Config{InsecureSkipVerify: true})
	if err != nil {
		t.Fatal(err)
	}
	authPayload, _ := json.Marshal(map[string]string{"device_uid": uid, "device_secret": secret, "firmware_version": "test"})
	buf, _ := tunnel.AppendFrame(nil, tunnel.Frame{Type: tunnel.FrameAuth, Payload: authPayload})
	if _, err := conn.Write(buf); err != nil {
		t.Fatal(err)
	}
	r := bufio.NewReader(conn)
	f, err := tunnel.ReadFrame(r)
	if err != nil || f.Type != tunnel.FrameAuthOK {
		t.Fatalf("agent auth: frame=%#v err=%v", f, err)
	}
	t.Cleanup(func() { conn.Close() })

	go func() {
		var wmu sync.Mutex
		send := func(fr tunnel.Frame) {
			b, e := tunnel.AppendFrame(nil, fr)
			if e != nil {
				return
			}
			wmu.Lock()
			conn.Write(b)
			wmu.Unlock()
		}
		for {
			fr, err := tunnel.ReadFrame(r)
			if err != nil {
				return
			}
			switch fr.Type {
			case tunnel.FrameOpen:
				send(tunnel.Frame{Type: tunnel.FrameOpenOK, Stream: fr.Stream})
			case tunnel.FrameData:
				// Replenish the gateway's send window and echo the bytes back.
				send(tunnel.Frame{Type: tunnel.FrameWindow, Stream: fr.Stream, Payload: windowBytes(len(fr.Payload))})
				send(tunnel.Frame{Type: tunnel.FrameData, Stream: fr.Stream, Payload: append([]byte(nil), fr.Payload...)})
			case tunnel.FrameFin:
				send(tunnel.Frame{Type: tunnel.FrameFin, Stream: fr.Stream})
			case tunnel.FramePing:
				send(tunnel.Frame{Type: tunnel.FramePong, Payload: fr.Payload})
			}
		}
	}()
}

func windowBytes(n int) []byte {
	return []byte{byte(n >> 24), byte(n >> 16), byte(n >> 8), byte(n)}
}

func waitDeviceOnline(t *testing.T, reg *tunnel.Registry, id int64) {
	t.Helper()
	for i := 0; i < 200; i++ {
		if reg.Get(id) != nil {
			return
		}
		time.Sleep(5 * time.Millisecond)
	}
	t.Fatal("device did not register a tunnel in time")
}

// --- tests -------------------------------------------------------------------

func TestProxyEndToEndEcho(t *testing.T) {
	h := newHarness(t, seed{maxTotalBytes: 1 << 20}, "93.184.216.34")
	startEchoAgent(t, h.addr, testUID, testSecret)
	waitDeviceOnline(t, h.reg, 1)

	sess, derr := h.mgr.Dial(context.Background(), DialRequest{
		Protocol: "CONNECT", Username: testUser, Password: testPass,
		Host: "example.com", Port: 443, SourceIP: "203.0.113.9",
	})
	if derr != nil {
		t.Fatalf("Dial: %v", derr)
	}

	appSide, proxySide := net.Pipe()
	go sess.Pipe(proxySide)

	if _, err := appSide.Write([]byte("ping123")); err != nil {
		t.Fatal(err)
	}
	got := make([]byte, 7)
	appSide.SetReadDeadline(time.Now().Add(2 * time.Second))
	if _, err := io.ReadFull(appSide, got); err != nil {
		t.Fatalf("read echo: %v", err)
	}
	if string(got) != "ping123" {
		t.Fatalf("echo = %q, want ping123", got)
	}
	appSide.Close()

	// The session row should land as CLOSED with the exit IP recorded.
	var status, exitIP string
	var up int64
	deadline := time.Now().Add(2 * time.Second)
	for time.Now().Before(deadline) {
		row := store.DB(h.st).QueryRow(`SELECT status, exit_ip, upload_bytes FROM proxy_sessions WHERE id = ?`, sess.ID())
		if err := row.Scan(&status, &exitIP, &up); err == nil && status == "CLOSED" {
			break
		}
		time.Sleep(10 * time.Millisecond)
	}
	if status != "CLOSED" {
		t.Fatalf("session status = %q, want CLOSED", status)
	}
	if exitIP != "198.51.100.200" {
		t.Fatalf("exit_ip = %q, want the device public IP", exitIP)
	}
	if up < 7 {
		t.Fatalf("upload_bytes = %d, want >= 7", up)
	}
}

func TestProxyDataCapExhausts(t *testing.T) {
	h := newHarness(t, seed{maxTotalBytes: 6}, "93.184.216.34")
	startEchoAgent(t, h.addr, testUID, testSecret)
	waitDeviceOnline(t, h.reg, 1)

	sess, derr := h.mgr.Dial(context.Background(), DialRequest{
		Protocol: "CONNECT", Username: testUser, Password: testPass,
		Host: "example.com", Port: 443, SourceIP: "203.0.113.9",
	})
	if derr != nil {
		t.Fatalf("Dial: %v", derr)
	}
	appSide, proxySide := net.Pipe()
	go sess.Pipe(proxySide)

	// Push more than the 6-byte package.
	appSide.SetWriteDeadline(time.Now().Add(2 * time.Second))
	appSide.Write([]byte("abcdefghij"))
	io.Copy(io.Discard, appSide) // drain until the session is torn down

	// The account must flip to LIMIT_REACHED.
	var statusDB string
	deadline := time.Now().Add(2 * time.Second)
	for time.Now().Before(deadline) {
		if err := store.DB(h.st).QueryRow(`SELECT status FROM proxy_accounts WHERE id = 1`).Scan(&statusDB); err == nil && statusDB == "LIMIT_REACHED" {
			break
		}
		time.Sleep(10 * time.Millisecond)
	}
	if statusDB != "LIMIT_REACHED" {
		t.Fatalf("account status = %q, want LIMIT_REACHED", statusDB)
	}

	// A fresh login is now refused with the limit reason.
	_, derr = h.mgr.Dial(context.Background(), DialRequest{
		Protocol: "CONNECT", Username: testUser, Password: testPass,
		Host: "example.com", Port: 443, SourceIP: "203.0.113.9",
	})
	if derr == nil || derr.Reason != DenyLimit {
		t.Fatalf("second Dial = %v, want DenyLimit", derr)
	}
}

func TestProxyBadPassword(t *testing.T) {
	h := newHarness(t, seed{maxTotalBytes: 1 << 20}, "93.184.216.34")
	startEchoAgent(t, h.addr, testUID, testSecret)
	waitDeviceOnline(t, h.reg, 1)

	_, derr := h.mgr.Dial(context.Background(), DialRequest{
		Protocol: "CONNECT", Username: testUser, Password: "wrong",
		Host: "example.com", Port: 443, SourceIP: "203.0.113.9",
	})
	if derr == nil || derr.Reason != DenyAuth {
		t.Fatalf("Dial with bad password = %v, want DenyAuth", derr)
	}
}

func TestProxyBlocksPrivateDestination(t *testing.T) {
	h := newHarness(t, seed{maxTotalBytes: 1 << 20}, "10.0.0.5") // resolves to the resident LAN
	startEchoAgent(t, h.addr, testUID, testSecret)
	waitDeviceOnline(t, h.reg, 1)

	_, derr := h.mgr.Dial(context.Background(), DialRequest{
		Protocol: "CONNECT", Username: testUser, Password: testPass,
		Host: "router.local", Port: 443, SourceIP: "203.0.113.9",
	})
	if derr == nil || derr.Reason != DenyForbidden {
		t.Fatalf("Dial to a private destination = %v, want DenyForbidden", derr)
	}
}
