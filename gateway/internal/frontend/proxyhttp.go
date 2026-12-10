package frontend

import (
	"bufio"
	"bytes"
	"context"
	"encoding/base64"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"strings"
	"time"

	"github.com/wyrm-ng/gateway/internal/proxy"
)

// HTTPProxy is a classic forward proxy: it accepts HTTP requests in absolute
// form (GET http://host/path) and the CONNECT method for HTTPS and other TLS
// traffic. Clients authenticate with Proxy-Authorization: Basic (the proxy
// username/password of their account). Every connection goes through
// proxy.Manager.Dial, so it shares authentication, the destination policy, the
// private-IP block, per-account limits and byte accounting with the SOCKS5 and
// /v1/fetch frontends.
type HTTPProxy struct {
	mgr     *proxy.Manager
	log     *slog.Logger
	timeout time.Duration
}

func NewHTTPProxy(mgr *proxy.Manager, log *slog.Logger) *HTTPProxy {
	return &HTTPProxy{mgr: mgr, log: log, timeout: 60 * time.Second}
}

// Serve accepts connections until the context is cancelled.
func (p *HTTPProxy) Serve(ctx context.Context, ln net.Listener) error {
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

func (p *HTTPProxy) handle(ctx context.Context, conn net.Conn) {
	defer conn.Close()
	br := bufio.NewReader(conn)

	for {
		req, err := http.ReadRequest(br)
		if err != nil {
			return // client closed or sent garbage
		}

		user, pass, ok := proxyBasicAuth(req)
		if !ok {
			writeProxyStatus(conn, req.Proto, http.StatusProxyAuthRequired,
				"Proxy-Authenticate: Basic realm=\"wyrm-ng\"\r\n")
			return
		}

		sourceIP, _, _ := net.SplitHostPort(conn.RemoteAddr().String())

		if req.Method == http.MethodConnect {
			p.handleConnect(ctx, conn, br, req, user, pass, sourceIP)
			return // CONNECT takes over the whole connection
		}

		keepAlive := p.handlePlain(ctx, conn, req, user, pass, sourceIP)
		if !keepAlive {
			return
		}
	}
}

// handleConnect tunnels raw bytes to host:port after a 200 reply (HTTPS etc.).
func (p *HTTPProxy) handleConnect(ctx context.Context, conn net.Conn, br *bufio.Reader, req *http.Request, user, pass, sourceIP string) {
	host, port, err := splitHostPort(req.Host, 443)
	if err != nil {
		writeProxyStatus(conn, req.Proto, http.StatusBadRequest, "")
		return
	}

	dctx, cancel := context.WithTimeout(ctx, p.timeout)
	defer cancel()
	sess, derr := p.mgr.Dial(dctx, proxy.DialRequest{
		Protocol: "CONNECT", Username: user, Password: pass,
		Host: host, Port: port, SourceIP: sourceIP,
	})
	if derr != nil {
		writeProxyStatus(conn, req.Proto, connectStatusFor(derr), proxyAuthHeader(derr))
		return
	}

	if _, err := io.WriteString(conn, req.Proto+" 200 Connection established\r\n\r\n"); err != nil {
		sess.Abort("CLIENT_CLOSED")
		return
	}

	// Hand over the raw connection, including any bytes the client already
	// pipelined into the reader's buffer before the tunnel opened.
	sess.Pipe(drainedConn{Conn: conn, r: prefixedReader(br, conn)})
}

// handlePlain forwards one absolute-form HTTP request and writes the response
// back. It returns whether the client connection may be reused for another
// request (HTTP keep-alive).
func (p *HTTPProxy) handlePlain(ctx context.Context, conn net.Conn, req *http.Request, user, pass, sourceIP string) bool {
	if req.URL == nil || !req.URL.IsAbs() || req.URL.Host == "" {
		writeProxyStatus(conn, req.Proto, http.StatusBadRequest, "")
		return false
	}
	host, port := splitHostPortDefault(req.URL.Host, req.URL.Scheme)

	dctx, cancel := context.WithTimeout(ctx, p.timeout)
	defer cancel()
	sess, derr := p.mgr.Dial(dctx, proxy.DialRequest{
		Protocol: "HTTP", Username: user, Password: pass,
		Host: host, Port: port, SourceIP: sourceIP,
	})
	if derr != nil {
		writeProxyStatus(conn, req.Proto, connectStatusFor(derr), proxyAuthHeader(derr))
		return false
	}

	// Wire the session into a pipe so Session.Pipe keeps counting bytes while
	// the standard library writes the request and parses the response.
	clientConn, myConn := net.Pipe()
	go sess.Pipe(clientConn)
	defer myConn.Close()

	// Strip proxy-only and hop-by-hop headers before forwarding origin-form.
	req.RequestURI = ""
	req.Header.Del("Proxy-Authorization")
	req.Header.Del("Proxy-Connection")
	for h := range hopByHop {
		req.Header.Del(h)
	}
	writeErr := make(chan error, 1)
	go func() { writeErr <- req.Write(myConn) }()

	resp, err := http.ReadResponse(bufio.NewReader(myConn), req)
	if err != nil {
		sess.Abort("PEER_CLOSED")
		writeProxyStatus(conn, req.Proto, http.StatusBadGateway, "")
		return false
	}
	// A fresh session is dialed per request, so we never reuse the upstream;
	// tell the client this response closes the connection and stop after it.
	resp.Close = true
	_ = resp.Write(conn)
	_ = resp.Body.Close()
	<-writeErr
	return false
}

// proxyBasicAuth reads Basic credentials from the Proxy-Authorization header.
func proxyBasicAuth(req *http.Request) (string, string, bool) {
	h := req.Header.Get("Proxy-Authorization")
	const prefix = "Basic "
	if len(h) < len(prefix) || !strings.EqualFold(h[:len(prefix)], prefix) {
		return "", "", false
	}
	raw, err := base64.StdEncoding.DecodeString(strings.TrimSpace(h[len(prefix):]))
	if err != nil {
		return "", "", false
	}
	user, pass, found := strings.Cut(string(raw), ":")
	if !found || user == "" {
		return "", "", false
	}
	return user, pass, true
}

func writeProxyStatus(w io.Writer, proto string, code int, extraHeaders string) {
	if proto == "" {
		proto = "HTTP/1.1"
	}
	body := fmt.Sprintf("%d %s", code, http.StatusText(code))
	fmt.Fprintf(w, "%s %d %s\r\n%sContent-Length: %d\r\nConnection: close\r\n\r\n%s",
		proto, code, http.StatusText(code), extraHeaders, len(body), body)
}

func proxyAuthHeader(derr *proxy.DialError) string {
	if derr.Reason == proxy.DenyAuth {
		return "Proxy-Authenticate: Basic realm=\"wyrm-ng\"\r\n"
	}
	return ""
}

// connectStatusFor maps a dial refusal to an HTTP status for the proxy reply.
func connectStatusFor(derr *proxy.DialError) int {
	switch derr.Reason {
	case proxy.DenyAuth:
		return http.StatusProxyAuthRequired
	case proxy.DenyForbidden, proxy.DenyLimit:
		return http.StatusForbidden
	default:
		return http.StatusBadGateway
	}
}

// drainedConn presents a net.Conn whose reads start with bytes already buffered
// by a bufio.Reader, then continue from the socket.
type drainedConn struct {
	net.Conn
	r io.Reader
}

func (d drainedConn) Read(p []byte) (int, error) { return d.r.Read(p) }

func prefixedReader(br *bufio.Reader, conn net.Conn) io.Reader {
	if n := br.Buffered(); n > 0 {
		buf, _ := br.Peek(n)
		pre := make([]byte, len(buf))
		copy(pre, buf)
		return io.MultiReader(bytes.NewReader(pre), conn)
	}
	return conn
}
