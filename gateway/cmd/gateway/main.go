// Command gateway is the Wyrm-ng proxy edge. It accepts agent tunnels from
// ESP32 devices over TLS and serves the client frontends — the HTTP/CONNECT
// forward proxy, the SOCKS5 proxy and the request-forwarding API
// (POST /v1/fetch) — validating proxy accounts against the shared database and
// recording sessions and usage. See docs/PROXY-ACCOUNTS.md and docs/TUNNEL.md.
package main

import (
	"context"
	"crypto/tls"
	"errors"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/redis/go-redis/v9"

	"github.com/wyrm-ng/gateway/internal/config"
	"github.com/wyrm-ng/gateway/internal/control"
	"github.com/wyrm-ng/gateway/internal/frontend"
	"github.com/wyrm-ng/gateway/internal/proxy"
	"github.com/wyrm-ng/gateway/internal/store"
	"github.com/wyrm-ng/gateway/internal/tunnel"
)

func main() {
	cfg, err := config.Load()
	logger := newLogger(cfg.LogLevel)
	if err != nil {
		logger.Error("configuration error", "err", err)
		os.Exit(1)
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	st, err := store.Open(ctx, cfg.DatabaseURL)
	if err != nil {
		logger.Error("cannot open database", "err", err)
		os.Exit(1)
	}
	defer st.Close()

	// Close sessions left ACTIVE by a previous run (docs/PROXY-ACCOUNTS.md §6).
	if n, err := st.CloseStaleSessions(ctx, "GATEWAY_RESTART"); err != nil {
		logger.Warn("could not close stale sessions", "err", err)
	} else if n > 0 {
		logger.Info("closed stale sessions from a previous run", "count", n)
	}

	reg := tunnel.NewRegistry()
	mgr := proxy.NewManager(st, reg, logger, proxy.ManagerConfig{CacheTTL: cfg.CacheTTL})
	go mgr.Run(ctx)

	// Optional Redis control channel.
	if cfg.RedisURL != "" {
		opt, err := redis.ParseURL(cfg.RedisURL)
		if err != nil {
			logger.Error("bad RG_REDIS_URL", "err", err)
			os.Exit(1)
		}
		rdb := redis.NewClient(opt)
		defer rdb.Close()
		go control.New(rdb, mgr, logger).Run(ctx)
	} else {
		logger.Warn("RG_REDIS_URL not set; account/session changes apply only after the cache TTL")
	}

	// Agent tunnel server (TLS).
	cert, err := tls.LoadX509KeyPair(cfg.TunnelTLSCert, cfg.TunnelTLSKey)
	if err != nil {
		logger.Error("cannot load TLS certificate", "err", err)
		os.Exit(1)
	}
	tlsCfg := &tls.Config{Certificates: []tls.Certificate{cert}, MinVersion: tls.VersionTLS12}

	tunCfg := tunnel.Config{
		SendWindow: cfg.SendWindow,
		RecvWindow: cfg.RecvWindow,
		MaxStreams: cfg.MaxStreams,
	}
	tunSrv := tunnel.NewServer(tlsCfg, authAdapter{st}, reg, logger, tunCfg, mgr.InvalidateDeviceCache)

	tunLn, err := net.Listen("tcp", cfg.TunnelAddr)
	if err != nil {
		logger.Error("cannot listen for tunnels", "addr", cfg.TunnelAddr, "err", err)
		os.Exit(1)
	}
	go func() {
		logger.Info("tunnel server listening", "addr", cfg.TunnelAddr)
		if err := tunSrv.Serve(ctx, tunLn); err != nil && ctx.Err() == nil {
			logger.Error("tunnel server stopped", "err", err)
		}
	}()

	// Request-forwarding REST API (POST /v1/fetch) — the only client frontend.
	// A single HTTP endpoint, meant to sit behind a CDN/Cloudflare for DDoS
	// protection on the ingress.
	if cfg.FetchAddr != "" {
		ln, err := net.Listen("tcp", cfg.FetchAddr)
		if err != nil {
			logger.Error("cannot listen for fetch API", "addr", cfg.FetchAddr, "err", err)
			os.Exit(1)
		}
		srv := &http.Server{Handler: frontend.NewFetchAPI(mgr, logger).Handler()}
		go func() {
			logger.Info("fetch API listening", "addr", cfg.FetchAddr)
			if err := srv.Serve(ln); err != nil && !errors.Is(err, http.ErrServerClosed) && ctx.Err() == nil {
				logger.Error("fetch API stopped", "err", err)
			}
		}()
		go func() { <-ctx.Done(); _ = srv.Close() }()
	}

	// HTTP/CONNECT forward proxy.
	if cfg.HTTPAddr != "" {
		ln, err := net.Listen("tcp", cfg.HTTPAddr)
		if err != nil {
			logger.Error("cannot listen for HTTP proxy", "addr", cfg.HTTPAddr, "err", err)
			os.Exit(1)
		}
		httpProxy := frontend.NewHTTPProxy(mgr, logger)
		go func() {
			logger.Info("HTTP/CONNECT proxy listening", "addr", cfg.HTTPAddr)
			if err := httpProxy.Serve(ctx, ln); err != nil && ctx.Err() == nil {
				logger.Error("HTTP proxy stopped", "err", err)
			}
		}()
	}

	// SOCKS5 proxy.
	if cfg.SOCKSAddr != "" {
		ln, err := net.Listen("tcp", cfg.SOCKSAddr)
		if err != nil {
			logger.Error("cannot listen for SOCKS5 proxy", "addr", cfg.SOCKSAddr, "err", err)
			os.Exit(1)
		}
		socksProxy := frontend.NewSOCKS5Proxy(mgr, logger)
		go func() {
			logger.Info("SOCKS5 proxy listening", "addr", cfg.SOCKSAddr)
			if err := socksProxy.Serve(ctx, ln); err != nil && ctx.Err() == nil {
				logger.Error("SOCKS5 proxy stopped", "err", err)
			}
		}()
	}

	<-ctx.Done()
	logger.Info("shutting down")
	// Give the usage flush a moment to persist on the way out.
	time.Sleep(200 * time.Millisecond)
}

// authAdapter lets the store satisfy tunnel.Authenticator.
type authAdapter struct{ st *store.Store }

func (a authAdapter) Authenticate(ctx context.Context, uid, secret, remoteIP string) tunnel.AuthResult {
	r := a.st.AuthenticateDevice(ctx, uid, secret)
	return tunnel.AuthResult{DeviceID: r.DeviceID, OK: r.OK, Reason: r.Reason}
}

func newLogger(level string) *slog.Logger {
	var lv slog.Level
	switch level {
	case "debug":
		lv = slog.LevelDebug
	case "warn":
		lv = slog.LevelWarn
	case "error":
		lv = slog.LevelError
	default:
		lv = slog.LevelInfo
	}
	return slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: lv}))
}
