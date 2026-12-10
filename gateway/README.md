# Gateway (Phase 5)

Proxy edge in Go. It receives the ESP32 TLS tunnels and serves one client
frontend — the request-forwarding API (`POST /v1/fetch`) — validating the
accounts in the shared database, choosing the exit device, enforcing the
destination rules, and writing sessions and usage.

Contracts: [`docs/TUNNEL.md`](../docs/TUNNEL.md) (agent ↔ gateway) and
[`docs/PROXY-ACCOUNTS.md`](../docs/PROXY-ACCOUNTS.md) (validation, device
selection, control channel, and what the gateway writes).

## How it works

- **Tunnel (port 7443, TLS):** the ESP32 connects outbound and authenticates with the
  `device_secret` (SHA-256 against `devices.secret_hash`). One connection carries
  several streams, with credit-based flow control (the ESP's RAM is small).
- **Client frontends — three ways in, one account.** Each validates the account (§2),
  resolves the destination and **refuses any IP that is not public** — never the
  resident's network —, chooses the device (§3) and runs the traffic through the tunnel.
  They all go through the same `Manager.Dial`, so auth, destination policy, limits and
  byte accounting are identical:
  - **HTTP/HTTPS proxy (port 8443):** a classic forward proxy. `CONNECT host:443` tunnels
    HTTPS; absolute-form `GET http://host/path` is forwarded. Credentials in
    `Proxy-Authorization: Basic`.
  - **SOCKS5 proxy (port 1080):** RFC 1928 with username/password auth (RFC 1929), CONNECT
    command only.
  - **Request-forwarding API (port 8090, `POST /v1/fetch`):** the client POSTs one request
    described as JSON (method, url, headers, body) with its account credentials (Basic
    header or body) and gets the response as JSON. Being a single HTTP endpoint, it can sit
    behind a CDN such as Cloudflare for DDoS protection on the ingress.
- **Usage:** counts the bytes in both directions. When the allowance in GB runs out,
  it terminates the sessions immediately and marks the account as `LIMIT_REACHED` (§6).
- **Control channel (Redis `rg:gateway:control`):** the backend reports account
  changes and session-termination requests; the gateway applies them immediately.

## Configuration (environment variables)

| Variable | Required | Default | Description |
|---|---|---|---|
| `RG_DB_URL` | yes | — | `postgres://user:senha@host:5432/db?sslmode=disable` or `sqlite:/caminho.sqlite` |
| `RG_TUNNEL_TLS_CERT` / `RG_TUNNEL_TLS_KEY` | yes | — | Tunnel TLS certificate (PEM) |
| `RG_REDIS_URL` | no | — | `redis://:senha@host:6379/0`. Without it, changes only take effect after the cache TTL |
| `RG_TUNNEL_ADDR` | no | `:7443` | ESP32 tunnel port |
| `RG_FETCH_ADDR` | no | `:8090` | Request-forwarding API `POST /v1/fetch` (empty disables) |
| `RG_HTTP_ADDR` | no | `:8443` | HTTP/HTTPS (CONNECT) forward proxy (empty disables) |
| `RG_SOCKS_ADDR` | no | `:1080` | SOCKS5 proxy (empty disables). At least one client frontend must be enabled |
| `RG_MAX_STREAMS` | no | `8` | Concurrent streams per device |
| `RG_SEND_WINDOW` / `RG_RECV_WINDOW` | no | `16384` / `32768` | Flow window per stream (bytes) |
| `RG_CACHE_TTL_SECONDS` | no | `60` | Validity of the account/password cache |
| `RG_GATEWAY_PUBLIC_HOST` | no | — | Informational |
| `RG_LOG_LEVEL` | no | `info` | `debug`, `info`, `warn`, `error` |

## Run

### With Docker (production, alongside the rest)

```sh
# 1. Generate/place the tunnel certificate:
mkdir -p deploy/gateway-certs
# production: use a certificate for the proxy domain (e.g., via Let's Encrypt)
#   deploy/gateway-certs/tunnel.crt  and  deploy/gateway-certs/tunnel.key

# 2. Bring everything up (the gateway service is already in the compose):
docker compose -f deploy/docker-compose.yml up -d --build
```

Published ports: `7443` (tunnel — must be reachable by the ESP32s), `8443`
(HTTP/CONNECT proxy), `1080` (SOCKS5 proxy) and `8090` (request-forwarding API).
All adjustable in `deploy/.env`.

### Local (development)

```sh
# Development certificate (self-signed):
mkdir -p certs
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 \
  -keyout certs/tunnel.key -out certs/tunnel.crt -days 365 -nodes \
  -subj "/CN=localhost" -addext "subjectAltName=IP:127.0.0.1,DNS:localhost"

RG_DB_URL='postgres://rg:senha@127.0.0.1:5432/rg?sslmode=disable' \
RG_REDIS_URL='redis://:senha@127.0.0.1:6379/0' \
RG_TUNNEL_TLS_CERT=certs/tunnel.crt RG_TUNNEL_TLS_KEY=certs/tunnel.key \
RG_LOG_LEVEL=debug \
go run ./cmd/gateway
```

Quick test (after an ESP has its tunnel up and there is an `ACTIVE` account):

```sh
# HTTP/HTTPS (CONNECT) proxy
curl -x 'http://USUARIO:SENHA@127.0.0.1:8443' https://api.ipify.org

# SOCKS5 proxy (remote DNS)
curl -x 'socks5h://USUARIO:SENHA@127.0.0.1:1080' https://api.ipify.org

# Request-forwarding API
curl -u 'USUARIO:SENHA' http://127.0.0.1:8090/v1/fetch \
  -H 'Content-Type: application/json' \
  -d '{"method":"GET","url":"https://api.ipify.org"}'
```

The exit IP should be the ESP's residential IP, not the VPS's. The `/v1/fetch`
reply is JSON — `status`, `headers` and the body as base64 (`body`,
`body_base64: true`).

## Tests

```sh
go test ./...            # unit + integration (in-memory SQLite)
go vet ./...
```

The integration tests bring up a real TLS tunnel server with an in-memory echo
agent, exercise the proxy end to end, the data allowance cutoff, credential
refusal, and the blocking of a private destination. The race detector
(`go test -race`) requires a C compiler installed.

## Structure

```
cmd/gateway        startup and configuration
internal/tunnel    tunnel protocol: frames, streams, flow, TLS server
internal/netguard  destination validation (blocks non-public IPs, ports)
internal/store     database access (PostgreSQL and SQLite), accounts, sessions, usage
internal/proxy     account validation, device selection, accounting
internal/frontend  request-forwarding API (POST /v1/fetch)
internal/control   subscriber of the control channel on Redis
```
