package frontend

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/wyrm-ng/gateway/internal/proxy"
)

// FetchAPI is a request-forwarding REST endpoint. A client POSTs a JSON
// description of one HTTP(S) request (method, url, headers, body) plus its
// proxy-account credentials; the gateway performs that request through a
// chosen residential device and returns the response as JSON. It exists so the
// client-facing surface is a single HTTPS endpoint (easy to put behind a CDN
// such as Cloudflare for DDoS protection) instead of raw proxy ports.
//
// It reuses proxy.Manager.Dial for authentication, protocol/destination policy,
// per-account limits and the private-IP block, and Session.Pipe for byte
// accounting — exactly the same rules as the HTTP/CONNECT and SOCKS5 proxies.
type FetchAPI struct {
	mgr         *proxy.Manager
	log         *slog.Logger
	maxReqBody  int64         // cap on the client's JSON request body
	maxRespBody int64         // cap on the fetched response body kept in memory
	timeout     time.Duration // overall deadline for one forwarded request
}

func NewFetchAPI(mgr *proxy.Manager, log *slog.Logger) *FetchAPI {
	return &FetchAPI{
		mgr:         mgr,
		log:         log,
		maxReqBody:  1 << 20,  // 1 MiB
		maxRespBody: 16 << 20, // 16 MiB
		timeout:     60 * time.Second,
	}
}

// Handler returns the HTTP router for the API.
func (f *FetchAPI) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /healthz", func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte("ok\n"))
	})
	mux.HandleFunc("POST /v1/fetch", f.handleFetch)
	return mux
}

type fetchRequest struct {
	Method     string            `json:"method"`
	URL        string            `json:"url"`
	Headers    map[string]string `json:"headers"`
	Body       string            `json:"body"`
	BodyBase64 bool              `json:"body_base64"`
	Username   string            `json:"username"`
	Password   string            `json:"password"`
}

type fetchResponse struct {
	Status     int                 `json:"status"`
	Headers    map[string][]string `json:"headers"`
	Body       string              `json:"body"`
	BodyBase64 bool                `json:"body_base64"`
	Truncated  bool                `json:"truncated,omitempty"`
}

// hop-by-hop headers must never be forwarded in either direction.
var hopByHop = map[string]bool{
	"connection": true, "proxy-connection": true, "keep-alive": true,
	"proxy-authenticate": true, "proxy-authorization": true, "te": true,
	"trailer": true, "transfer-encoding": true, "upgrade": true,
}

var allowedMethods = map[string]bool{
	http.MethodGet: true, http.MethodPost: true, http.MethodPut: true,
	http.MethodPatch: true, http.MethodDelete: true, http.MethodHead: true,
	http.MethodOptions: true,
}

func (f *FetchAPI) handleFetch(w http.ResponseWriter, r *http.Request) {
	var req fetchRequest
	dec := json.NewDecoder(http.MaxBytesReader(w, r.Body, f.maxReqBody))
	if err := dec.Decode(&req); err != nil {
		writeJSONError(w, http.StatusBadRequest, "bad_request", "invalid JSON body")
		return
	}

	// Credentials: Authorization: Basic header takes precedence (keeps the
	// password out of request bodies/logs), otherwise the body fields.
	user, pass := req.Username, req.Password
	if u, p, ok := r.BasicAuth(); ok {
		user, pass = u, p
	}
	if user == "" || pass == "" {
		writeJSONError(w, http.StatusUnauthorized, "auth_required", "missing credentials")
		return
	}

	method := strings.ToUpper(strings.TrimSpace(req.Method))
	if method == "" {
		method = http.MethodGet
	}
	if !allowedMethods[method] {
		writeJSONError(w, http.StatusBadRequest, "bad_method", "method not allowed")
		return
	}

	target, err := url.Parse(strings.TrimSpace(req.URL))
	if err != nil || target.Host == "" || (target.Scheme != "http" && target.Scheme != "https") {
		writeJSONError(w, http.StatusBadRequest, "bad_url", "url must be an absolute http(s) URL")
		return
	}
	host, port := splitHostPortDefault(target.Host, target.Scheme)
	protocol := "HTTP"
	if target.Scheme == "https" {
		protocol = "CONNECT" // raw TLS tunnel to :443, same as a CONNECT proxy
	}

	sourceIP, _, _ := net.SplitHostPort(r.RemoteAddr)

	ctx, cancel := context.WithTimeout(r.Context(), f.timeout)
	defer cancel()

	sess, derr := f.mgr.Dial(ctx, proxy.DialRequest{
		Protocol: protocol, Username: user, Password: pass,
		Host: host, Port: port, SourceIP: sourceIP,
	})
	if derr != nil {
		code, slug := restStatusFor(derr)
		writeJSONError(w, code, slug, "request refused")
		return
	}

	resp, truncated, err := f.forward(ctx, sess, method, target, req)
	if err != nil {
		writeJSONError(w, http.StatusBadGateway, "upstream_error", "could not complete the request")
		return
	}
	writeJSON(w, http.StatusOK, fetchResponse{
		Status:     resp.status,
		Headers:    resp.headers,
		Body:       base64.StdEncoding.EncodeToString(resp.body),
		BodyBase64: true,
		Truncated:  truncated,
	})
}

type forwardResult struct {
	status  int
	headers map[string][]string
	body    []byte
}

// forward performs the client's request through the session's tunnel stream.
// It wires the session into an http.Transport through an in-memory pipe so that
// Session.Pipe keeps counting the bytes against the account, and the standard
// library handles TLS to the destination, chunking and header parsing.
func (f *FetchAPI) forward(ctx context.Context, sess *proxy.Session, method string, target *url.URL, in fetchRequest) (*forwardResult, bool, error) {
	var bodyReader io.Reader
	if in.Body != "" {
		if in.BodyBase64 {
			raw, err := base64.StdEncoding.DecodeString(in.Body)
			if err != nil {
				sess.Abort("CLIENT_CLOSED")
				return nil, false, errors.New("bad base64 body")
			}
			bodyReader = strings.NewReader(string(raw))
		} else {
			bodyReader = strings.NewReader(in.Body)
		}
	}

	outReq, err := http.NewRequestWithContext(ctx, method, target.String(), bodyReader)
	if err != nil {
		sess.Abort("CLIENT_CLOSED")
		return nil, false, err
	}
	// Apply client headers, dropping hop-by-hop and headers we control.
	for k, v := range in.Headers {
		lk := strings.ToLower(k)
		if hopByHop[lk] || lk == "host" || lk == "content-length" {
			continue
		}
		outReq.Header.Set(k, v)
	}
	outReq.Host = target.Host // never honour a client-supplied Host (no domain fronting)
	outReq.Close = true

	clientConn, myConn := net.Pipe()
	go sess.Pipe(clientConn)
	defer myConn.Close() // ensure the pipe (and the session) ends

	var dialed bool
	tr := &http.Transport{
		DialContext: func(context.Context, string, string) (net.Conn, error) {
			if dialed {
				return nil, errors.New("fetch transport is single-use")
			}
			dialed = true
			return myConn, nil
		},
		DisableKeepAlives:     true,
		ResponseHeaderTimeout: f.timeout,
	}
	client := &http.Client{
		Transport:     tr,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}

	resp, err := client.Do(outReq)
	if err != nil {
		sess.Abort("PEER_CLOSED")
		return nil, false, err
	}
	defer resp.Body.Close()

	body, rerr := io.ReadAll(io.LimitReader(resp.Body, f.maxRespBody+1))
	truncated := int64(len(body)) > f.maxRespBody
	if truncated {
		body = body[:f.maxRespBody]
	}
	if rerr != nil && !errors.Is(rerr, io.EOF) {
		return nil, false, rerr
	}

	headers := make(map[string][]string, len(resp.Header))
	for k, v := range resp.Header {
		if hopByHop[strings.ToLower(k)] {
			continue
		}
		headers[k] = v
	}
	return &forwardResult{status: resp.StatusCode, headers: headers, body: body}, truncated, nil
}

func splitHostPort(hostport string, defPort uint16) (string, uint16, error) {
	if !strings.Contains(hostport, ":") {
		return hostport, defPort, nil
	}
	host, portStr, err := net.SplitHostPort(hostport)
	if err != nil {
		return "", 0, err
	}
	var port int
	if _, err := fmt.Sscanf(portStr, "%d", &port); err != nil || port <= 0 || port > 65535 {
		return "", 0, fmt.Errorf("bad port %q", portStr)
	}
	return host, uint16(port), nil
}

func splitHostPortDefault(hostport, scheme string) (string, uint16) {
	def := uint16(80)
	if scheme == "https" {
		def = 443
	}
	host, port, err := splitHostPort(hostport, def)
	if err != nil {
		return hostport, def
	}
	return host, port
}

// restStatusFor maps a dial refusal to a REST status + short machine code,
// without leaking the underlying reason.
func restStatusFor(derr *proxy.DialError) (int, string) {
	switch derr.Reason {
	case proxy.DenyAuth:
		return http.StatusUnauthorized, "auth_failed"
	case proxy.DenyForbidden:
		return http.StatusForbidden, "destination_forbidden"
	case proxy.DenyLimit:
		return http.StatusForbidden, "account_limit"
	default:
		return http.StatusBadGateway, "unavailable"
	}
}

func writeJSON(w http.ResponseWriter, code int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(v)
}

func writeJSONError(w http.ResponseWriter, code int, slug, message string) {
	writeJSON(w, code, map[string]string{"error": slug, "message": message})
}
