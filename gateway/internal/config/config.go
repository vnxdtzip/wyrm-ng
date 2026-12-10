// Package config reads the gateway's settings from the environment.
package config

import (
	"fmt"
	"os"
	"strconv"
	"strings"
	"time"
)

type Config struct {
	DatabaseURL string // sqlite:/path or postgres://…  (required)
	RedisURL    string // redis://…  (optional; control channel off when empty)

	TunnelAddr    string // agent TLS listener, e.g. :7443
	TunnelTLSCert string // PEM cert path (required)
	TunnelTLSKey  string // PEM key path (required)

	FetchAddr string // request-forwarding REST API (POST /v1/fetch), e.g. :8090
	HTTPAddr  string // HTTP/CONNECT forward proxy, e.g. :8443 (empty disables)
	SOCKSAddr string // SOCKS5 proxy, e.g. :1080 (empty disables)

	PublicHost string // hostname clients use; informational

	LogLevel   string
	MaxStreams int
	SendWindow int
	RecvWindow int
	CacheTTL   time.Duration
}

// Load reads configuration from the environment and applies defaults.
func Load() (Config, error) {
	c := Config{
		DatabaseURL:   env("RG_DB_URL", ""),
		RedisURL:      env("RG_REDIS_URL", ""),
		TunnelAddr:    env("RG_TUNNEL_ADDR", ":7443"),
		TunnelTLSCert: env("RG_TUNNEL_TLS_CERT", ""),
		TunnelTLSKey:  env("RG_TUNNEL_TLS_KEY", ""),
		FetchAddr:     env("RG_FETCH_ADDR", ":8090"),
		HTTPAddr:      env("RG_HTTP_ADDR", ":8443"),
		SOCKSAddr:     env("RG_SOCKS_ADDR", ":1080"),
		PublicHost:    env("RG_GATEWAY_PUBLIC_HOST", ""),
		LogLevel:      env("RG_LOG_LEVEL", "info"),
		MaxStreams:    envInt("RG_MAX_STREAMS", 8),
		SendWindow:    envInt("RG_SEND_WINDOW", 16*1024),
		RecvWindow:    envInt("RG_RECV_WINDOW", 32*1024),
		CacheTTL:      time.Duration(envInt("RG_CACHE_TTL_SECONDS", 60)) * time.Second,
	}
	if c.DatabaseURL == "" {
		return c, fmt.Errorf("RG_DB_URL is required")
	}
	if c.TunnelTLSCert == "" || c.TunnelTLSKey == "" {
		return c, fmt.Errorf("RG_TUNNEL_TLS_CERT and RG_TUNNEL_TLS_KEY are required")
	}
	if c.FetchAddr == "" && c.HTTPAddr == "" && c.SOCKSAddr == "" {
		return c, fmt.Errorf("at least one client frontend must be enabled (RG_FETCH_ADDR, RG_HTTP_ADDR or RG_SOCKS_ADDR)")
	}
	return c, nil
}

func env(key, def string) string {
	if v, ok := os.LookupEnv(key); ok && strings.TrimSpace(v) != "" {
		return v
	}
	return def
}

func envInt(key string, def int) int {
	if v, ok := os.LookupEnv(key); ok {
		if n, err := strconv.Atoi(strings.TrimSpace(v)); err == nil {
			return n
		}
	}
	return def
}
