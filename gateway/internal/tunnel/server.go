package tunnel

import (
	"bufio"
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"log/slog"
	"net"
	"sync"
	"time"
)

// AuthResult is what the Authenticator returns for a presented credential.
type AuthResult struct {
	DeviceID int64 // devices.id
	OK       bool
	Reason   string // for the log and the AUTH_FAIL payload; never shown to proxy clients
}

// Authenticator validates a device credential during the handshake. The DB
// package implements it; the tunnel package stays storage-agnostic.
type Authenticator interface {
	Authenticate(ctx context.Context, deviceUID, deviceSecret, remoteIP string) AuthResult
}

type authRequest struct {
	DeviceUID    string `json:"device_uid"`
	DeviceSecret string `json:"device_secret"`
	Firmware     string `json:"firmware_version"`
}

type authOK struct {
	RecvWindow   int `json:"recv_window"`   // bytes the agent may send per stream before WINDOW
	MaxStreams   int `json:"max_streams"`   // streams the gateway may open at once
	PingInterval int `json:"ping_interval"` // seconds
}

// Config tunes the tunnel server. Zero values fall back to the constants.
type Config struct {
	SendWindow   int           // initial credit per stream (the agent's receive buffer)
	RecvWindow   int           // window granted to the agent per stream
	MaxStreams   int           // max concurrent streams per device
	PingInterval time.Duration // how often the gateway pings an idle tunnel
	IdleTimeout  time.Duration // drop a tunnel silent for this long
	AuthTimeout  time.Duration // deadline for the AUTH handshake
}

func (c Config) withDefaults() Config {
	if c.SendWindow <= 0 {
		c.SendWindow = 16 * 1024
	}
	if c.RecvWindow <= 0 {
		c.RecvWindow = 32 * 1024
	}
	if c.MaxStreams <= 0 {
		c.MaxStreams = 8
	}
	if c.PingInterval <= 0 {
		c.PingInterval = 20 * time.Second
	}
	if c.IdleTimeout <= 0 {
		c.IdleTimeout = 75 * time.Second
	}
	if c.AuthTimeout <= 0 {
		c.AuthTimeout = 10 * time.Second
	}
	return c
}

// Registry holds the devices with a live tunnel, keyed by devices.id. A device
// that reconnects replaces its old entry, and the old tunnel is closed.
type Registry struct {
	mu  sync.RWMutex
	dev map[int64]*Device
}

func NewRegistry() *Registry { return &Registry{dev: make(map[int64]*Device)} }

// Get returns the live tunnel for a device, or nil.
func (r *Registry) Get(id int64) *Device {
	r.mu.RLock()
	defer r.mu.RUnlock()
	return r.dev[id]
}

// Online reports the device ids with a live tunnel.
func (r *Registry) Online() []int64 {
	r.mu.RLock()
	defer r.mu.RUnlock()
	ids := make([]int64, 0, len(r.dev))
	for id := range r.dev {
		ids = append(ids, id)
	}
	return ids
}

func (r *Registry) add(d *Device) (old *Device) {
	r.mu.Lock()
	old = r.dev[d.ID]
	r.dev[d.ID] = d
	r.mu.Unlock()
	return old
}

func (r *Registry) remove(d *Device) {
	r.mu.Lock()
	if r.dev[d.ID] == d {
		delete(r.dev, d.ID)
	}
	r.mu.Unlock()
}

// Server accepts agent tunnels over TLS.
type Server struct {
	cfg      Config
	tls      *tls.Config
	auth     Authenticator
	reg      *Registry
	log      *slog.Logger
	onChange func() // called when a device connects or disconnects (may be nil)
}

func NewServer(tlsCfg *tls.Config, auth Authenticator, reg *Registry, log *slog.Logger, cfg Config, onChange func()) *Server {
	return &Server{cfg: cfg.withDefaults(), tls: tlsCfg, auth: auth, reg: reg, log: log, onChange: onChange}
}

// Serve accepts connections until ln fails or ctx is cancelled.
func (s *Server) Serve(ctx context.Context, ln net.Listener) error {
	go func() {
		<-ctx.Done()
		_ = ln.Close()
	}()
	for {
		conn, err := ln.Accept()
		if err != nil {
			if ctx.Err() != nil {
				return ctx.Err()
			}
			var ne net.Error
			if errors.As(err, &ne) && ne.Timeout() {
				continue
			}
			return err
		}
		go s.handle(ctx, conn)
	}
}

func (s *Server) handle(parent context.Context, raw net.Conn) {
	conn := tls.Server(raw, s.tls)
	_ = conn.SetDeadline(time.Now().Add(s.cfg.AuthTimeout))
	if err := conn.HandshakeContext(parent); err != nil {
		_ = conn.Close()
		return
	}
	br := bufio.NewReaderSize(conn, 8*1024)

	f, err := ReadFrame(br)
	if err != nil || f.Type != FrameAuth {
		_ = conn.Close()
		return
	}
	var req authRequest
	if err := json.Unmarshal(f.Payload, &req); err != nil {
		s.sendAuthFail(conn, "bad auth payload")
		return
	}
	remoteIP := ""
	if addr, ok := raw.RemoteAddr().(*net.TCPAddr); ok {
		remoteIP = addr.IP.String()
	}

	ctx, cancel := context.WithTimeout(parent, s.cfg.AuthTimeout)
	res := s.auth.Authenticate(ctx, req.DeviceUID, req.DeviceSecret, remoteIP)
	cancel()
	if !res.OK {
		s.log.Info("tunnel auth rejected", "uid", req.DeviceUID, "ip", remoteIP, "reason", res.Reason)
		s.sendAuthFail(conn, res.Reason)
		return
	}

	okPayload, _ := json.Marshal(authOK{
		RecvWindow:   s.cfg.RecvWindow,
		MaxStreams:   s.cfg.MaxStreams,
		PingInterval: int(s.cfg.PingInterval / time.Second),
	})
	if buf, err := AppendFrame(nil, Frame{Type: FrameAuthOK, Payload: okPayload}); err != nil {
		_ = conn.Close()
		return
	} else if _, err := conn.Write(buf); err != nil {
		_ = conn.Close()
		return
	}
	_ = conn.SetDeadline(time.Time{}) // clear; the read loop sets its own per-frame deadline

	d := newDevice(conn, s.log.With("device_id", res.DeviceID, "uid", req.DeviceUID), s.cfg.SendWindow, s.cfg.RecvWindow, s.cfg.MaxStreams)
	d.ID = res.DeviceID
	d.UID = req.DeviceUID
	d.Firmware = req.Firmware
	d.RemoteIP = remoteIP

	if old := s.reg.add(d); old != nil {
		old.Close()
	}
	s.log.Info("tunnel up", "device_id", d.ID, "uid", d.UID, "ip", remoteIP)
	if s.onChange != nil {
		s.onChange()
	}

	go d.pingLoop(s.cfg.PingInterval)
	err = d.readLoop(br, s.cfg.IdleTimeout)
	d.Close()
	s.reg.remove(d)
	s.log.Info("tunnel down", "device_id", d.ID, "uid", d.UID, "err", err)
	if s.onChange != nil {
		s.onChange()
	}
}

func (s *Server) sendAuthFail(conn net.Conn, reason string) {
	if buf, err := AppendFrame(nil, Frame{Type: FrameAuthFail, Payload: []byte(reason)}); err == nil {
		_ = conn.SetWriteDeadline(time.Now().Add(2 * time.Second))
		_, _ = conn.Write(buf)
	}
	_ = conn.Close()
}
