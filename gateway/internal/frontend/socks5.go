package frontend

import (
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"time"

	"github.com/wyrm-ng/gateway/internal/proxy"
)

// SOCKS5Proxy implements a SOCKS5 server (RFC 1928) with username/password
// authentication (RFC 1929). The username/password are the proxy-account
// credentials; the CONNECT command goes through proxy.Manager.Dial, sharing
// authentication, destination policy, limits and accounting with the HTTP and
// /v1/fetch frontends. Only the CONNECT command is supported (no BIND/UDP).
type SOCKS5Proxy struct {
	mgr     *proxy.Manager
	log     *slog.Logger
	timeout time.Duration
}

func NewSOCKS5Proxy(mgr *proxy.Manager, log *slog.Logger) *SOCKS5Proxy {
	return &SOCKS5Proxy{mgr: mgr, log: log, timeout: 60 * time.Second}
}

func (p *SOCKS5Proxy) Serve(ctx context.Context, ln net.Listener) error {
	go func() { <-ctx.Done(); _ = ln.Close() }()
	for {
		conn, err := ln.Accept()
		if err != nil {
			if ctx.Err() != nil {
				return nil
			}
			return err
		}
		go p.handle(ctx, conn)
	}
}

const (
	socksVer5     = 0x05
	authVerUserPw = 0x01
	methodUserPw  = 0x02
	methodNone    = 0xFF
	cmdConnect    = 0x01
	atypIPv4      = 0x01
	atypDomain    = 0x03
	atypIPv6      = 0x04
)

func (p *SOCKS5Proxy) handle(ctx context.Context, conn net.Conn) {
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(30 * time.Second)) // handshake deadline

	user, pass, err := socksAuth(conn)
	if err != nil {
		return
	}
	// Validate the login before we know the destination (RFC 1929 wants a
	// yes/no at this step).
	if derr := p.mgr.CheckLogin(ctx, user, pass); derr != nil {
		_, _ = conn.Write([]byte{authVerUserPw, 0x01}) // auth failure
		return
	}
	if _, err := conn.Write([]byte{authVerUserPw, 0x00}); err != nil { // auth success
		return
	}

	host, port, err := socksReadConnect(conn)
	if err != nil {
		if errors.Is(err, errCmdUnsupported) {
			socksReply(conn, 0x07, nil) // command not supported
		} else {
			socksReply(conn, 0x01, nil) // general failure
		}
		return
	}

	_ = conn.SetDeadline(time.Time{}) // clear handshake deadline before the tunnel
	sourceIP, _, _ := net.SplitHostPort(conn.RemoteAddr().String())

	dctx, cancel := context.WithTimeout(ctx, p.timeout)
	sess, derr := p.mgr.Dial(dctx, proxy.DialRequest{
		Protocol: "SOCKS5", Username: user, Password: pass,
		Host: host, Port: port, SourceIP: sourceIP,
	})
	cancel()
	if derr != nil {
		socksReply(conn, socksReplyFor(derr), nil)
		return
	}

	if err := socksReply(conn, 0x00, nil); err != nil { // success
		sess.Abort("CLIENT_CLOSED")
		return
	}
	sess.Pipe(conn)
}

// socksAuth performs the method negotiation and username/password
// sub-negotiation, returning the credentials.
func socksAuth(conn net.Conn) (string, string, error) {
	// VER, NMETHODS, METHODS...
	head := make([]byte, 2)
	if _, err := io.ReadFull(conn, head); err != nil {
		return "", "", err
	}
	if head[0] != socksVer5 {
		return "", "", errors.New("not SOCKS5")
	}
	methods := make([]byte, int(head[1]))
	if _, err := io.ReadFull(conn, methods); err != nil {
		return "", "", err
	}
	offersUserPw := false
	for _, m := range methods {
		if m == methodUserPw {
			offersUserPw = true
		}
	}
	if !offersUserPw {
		_, _ = conn.Write([]byte{socksVer5, methodNone})
		return "", "", errors.New("username/password auth not offered")
	}
	if _, err := conn.Write([]byte{socksVer5, methodUserPw}); err != nil {
		return "", "", err
	}

	// Sub-negotiation: VER(1), ULEN(1), UNAME, PLEN(1), PASSWD.
	v := make([]byte, 2)
	if _, err := io.ReadFull(conn, v); err != nil {
		return "", "", err
	}
	if v[0] != authVerUserPw {
		return "", "", errors.New("bad auth version")
	}
	uname := make([]byte, int(v[1]))
	if _, err := io.ReadFull(conn, uname); err != nil {
		return "", "", err
	}
	pl := make([]byte, 1)
	if _, err := io.ReadFull(conn, pl); err != nil {
		return "", "", err
	}
	passwd := make([]byte, int(pl[0]))
	if _, err := io.ReadFull(conn, passwd); err != nil {
		return "", "", err
	}
	return string(uname), string(passwd), nil
}

var errCmdUnsupported = errors.New("socks command not supported")

// socksReadConnect reads the request and returns the destination host and port.
func socksReadConnect(conn net.Conn) (string, uint16, error) {
	// VER, CMD, RSV, ATYP.
	head := make([]byte, 4)
	if _, err := io.ReadFull(conn, head); err != nil {
		return "", 0, err
	}
	if head[0] != socksVer5 {
		return "", 0, errors.New("not SOCKS5")
	}
	if head[1] != cmdConnect {
		return "", 0, errCmdUnsupported
	}

	var host string
	switch head[3] {
	case atypIPv4:
		b := make([]byte, 4)
		if _, err := io.ReadFull(conn, b); err != nil {
			return "", 0, err
		}
		host = net.IP(b).String()
	case atypDomain:
		l := make([]byte, 1)
		if _, err := io.ReadFull(conn, l); err != nil {
			return "", 0, err
		}
		b := make([]byte, int(l[0]))
		if _, err := io.ReadFull(conn, b); err != nil {
			return "", 0, err
		}
		host = string(b)
	case atypIPv6:
		b := make([]byte, 16)
		if _, err := io.ReadFull(conn, b); err != nil {
			return "", 0, err
		}
		host = net.IP(b).String()
	default:
		return "", 0, fmt.Errorf("unknown atyp %d", head[3])
	}

	pb := make([]byte, 2)
	if _, err := io.ReadFull(conn, pb); err != nil {
		return "", 0, err
	}
	return host, binary.BigEndian.Uint16(pb), nil
}

// socksReply writes a reply with the given status and a zero bound address.
func socksReply(conn net.Conn, status byte, _ net.Addr) error {
	// VER, REP, RSV, ATYP=IPv4, BND.ADDR=0.0.0.0, BND.PORT=0.
	_, err := conn.Write([]byte{socksVer5, status, 0x00, atypIPv4, 0, 0, 0, 0, 0, 0})
	return err
}

// socksReplyFor maps a dial refusal to a SOCKS5 reply code.
func socksReplyFor(derr *proxy.DialError) byte {
	switch derr.Reason {
	case proxy.DenyForbidden, proxy.DenyLimit:
		return 0x02 // connection not allowed by ruleset
	case proxy.DenyAuth:
		return 0x02
	default:
		return 0x05 // connection refused
	}
}
