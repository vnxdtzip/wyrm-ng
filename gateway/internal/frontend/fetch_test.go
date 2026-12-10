package frontend

import (
	"context"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/wyrm-ng/gateway/internal/proxy"
	"github.com/wyrm-ng/gateway/internal/store"
	"github.com/wyrm-ng/gateway/internal/tunnel"
)

// newFetchHandler builds a FetchAPI over an empty in-memory store. These tests
// exercise the request-validation and auth-extraction branches, which all
// return before any account lookup or tunnel dial.
func newFetchHandler(t *testing.T) http.Handler {
	t.Helper()
	st, err := store.Open(context.Background(), "sqlite::memory:")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { st.Close() })
	mgr := proxy.NewManager(st, tunnel.NewRegistry(), slog.New(slog.NewTextHandler(io.Discard, nil)), proxy.ManagerConfig{})
	return NewFetchAPI(mgr, slog.New(slog.NewTextHandler(io.Discard, nil))).Handler()
}

func TestFetchValidation(t *testing.T) {
	h := newFetchHandler(t)
	cred := `"username":"rg_x","password":"p"`

	cases := []struct {
		name string
		body string
		auth bool // send a (valid-format) credential
		want int
	}{
		{"missing credentials", `{"url":"http://93.184.216.34/"}`, false, http.StatusUnauthorized},
		{"invalid json", `{not-json`, true, http.StatusBadRequest},
		{"method not allowed", `{` + cred + `,"method":"TRACE","url":"http://93.184.216.34/"}`, false, http.StatusBadRequest},
		{"non-http url", `{` + cred + `,"url":"ftp://host/x"}`, false, http.StatusBadRequest},
		{"missing url", `{` + cred + `}`, false, http.StatusBadRequest},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			req := httptest.NewRequest(http.MethodPost, "/v1/fetch", strings.NewReader(c.body))
			if c.auth {
				req.SetBasicAuth("rg_x", "p")
			}
			rec := httptest.NewRecorder()
			h.ServeHTTP(rec, req)
			if rec.Code != c.want {
				t.Fatalf("status = %d, want %d (body: %s)", rec.Code, c.want, rec.Body.String())
			}
		})
	}
}

func TestFetchHealthz(t *testing.T) {
	h := newFetchHandler(t)
	req := httptest.NewRequest(http.MethodGet, "/healthz", nil)
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, req)
	if rec.Code != http.StatusOK {
		t.Fatalf("healthz status = %d, want 200", rec.Code)
	}
}
