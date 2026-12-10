# Architecture — Wyrm-ng

This document records the technical decisions made from the specification (`README.md`, v1.2).
The specification remains the source of the requirements; this is where the *how* and the *why* live.

## 1. Components and repository

```text
espproxy/
├── README.md            Functional specification (v1.2)
├── docs/
│   ├── ARCHITECTURE.md  This document
│   └── DEVICE-API.md    HTTP contract between the ESP32 agent and the backend
├── firmware/            ESP32-S3 agent (PlatformIO + Arduino-ESP32 3.x)          — Phase 1
├── backend/             REST API + panel + WebSocket (Laravel)                    — Phases 2, 3, 4
├── gateway/             Request-forwarding API (POST /v1/fetch) + agent tunnels (Go) — Phase 5
└── deploy/              docker-compose and VPS configuration
```

| Component | Role | Technology |
|---|---|---|
| **backend** | *Control plane*: enrollment, provisioning, heartbeat, proxy accounts, auditing, usage aggregation, panel | Laravel (PHP 8.4), PostgreSQL, Redis; panel in Vue 3 + Tailwind |
| **gateway** | *Data plane*: authenticates proxy clients, selects the device, forwards traffic through the agent's tunnel, accounts for bytes, enforces revocation | Go |
| **firmware** | Residential agent: Wi-Fi, auto-join, heartbeat, persistent tunnel initiated by the device | ESP32-S3, Arduino-ESP32 3.x (ESP-IDF 5.5) |

### Why the gateway is not Laravel

The backend follows the specification (Laravel). The gateway, however, maintains thousands of long-lived TCP connections,
multiplexes streams over each ESP32's tunnel, counts bytes in real time, and must terminate sessions in
milliseconds. PHP's request/response model is not suited for this. The gateway is a separate Go service:
restarting or scaling the panel does not bring down traffic. The two **share PostgreSQL and Redis**:

- The **backend owns the schema** (Laravel migrations). The gateway reads `proxy_accounts`, `devices`, etc., and writes `proxy_sessions` and `proxy_usage`.
- **Fast revocation** (spec §9): the backend publishes commands to Redis (`rg:gateway:control`). The gateway subscribes to the channel, invalidates the authentication cache, and drops the affected sessions, without waiting for a cache or token TTL.
- The gateway publishes events (session opened or closed, tunnel connected) that the backend relays to the panel over WebSocket.

## 2. Device lifecycle

### 2.1 Auto-enrollment

Just power on an ESP32 with the fleet firmware: it joins the Wi-Fi, enrolls itself, and appears in the panel.
There is no pre-registration, token, installation, or data to fill in.

```text
ESP32-S3                                          Backend
   |  (Wi-Fi from the setup portal or from local_config.h)  |
   |-- POST /device/enroll --------------------------->|  checks the fleet key
   |   fleet key + device_uid + MAC                     |  creates the device
   |<-- device_secret (once) ---------------------------|  stores only the SHA-256
   |   writes it to NVS                                 |
   |-- POST /device/heartbeat (every N s) ------------>|  ONLINE: appears in the list and
   |   Bearer device_secret                             |  can already serve traffic
```

- **Automatic identification:** `device_uid = "ESP32-" + MAC of the Wi-Fi STA interface` (e.g., `ESP32-A1B2C3D4E5F6`). With `RG_RANDOMIZE_MAC`, this MAC is a random *locally-administered* address generated once and persisted in NVS (it does not imitate any manufacturer); since it is stable, the `device_uid` stays stable too.
- **Individual credential:** a random 256-bit secret per device. The backend stores only the SHA-256 (the secret has high entropy, so a fast hash is enough, as with API tokens).
- **Fleet key:** a shared secret (minimum 32 characters) baked into the firmware at build time (`RG_ENROLL_KEY`) and configured in the backend (`RG_DEVICE_ENROLL_KEY`, which accepts several values separated by commas for gradual key rotation). It prevents anyone on the internet from registering a fake "device" and receiving client traffic. With no key configured in the backend, auto-enrollment is turned off.
- **No identity hijacking:** if the `device_uid` already has a valid credential, a new enrollment is refused (`409`). A factory-reset ESP32 with its factory MAC comes back when the admin clicks "Revoke credential" (the panel warns that it is trying to return). With `RG_RANDOMIZE_MAC`, a reset generates a new MAC and it appears as a different device.
- **Device:** after enrollment, the ESP32's credential does not expire. It only stops being valid if it is revoked in the panel or if the device is blocked or removed.
- **No credential, no service:** without a valid secret, the heartbeat and the tunnel are refused (401).
- **Revocation:** the admin can revoke the credential. The next heartbeat receives 401, the agent erases the secret and enrolls itself again, with a new credential.
- **Removal:** a removed device that is still powered on comes back as a new device. To keep it from coming back, block it (`403`, including at enrollment).

### 2.2 States

| State | Meaning | Who sets it |
|---|---|---|
| `PROVISIONING` | Credential revoked, waiting for the ESP32 to enroll again | backend |
| `CONNECTING` | Enrollment complete, waiting for heartbeat or tunnel | backend |
| `ONLINE` | Heartbeat within the window (`3 × interval`) | backend (heartbeat), gateway (tunnel, Phase 5) |
| `OFFLINE` | No heartbeat within the window | scheduled task in the backend |
| `MAINTENANCE` | Taken out of service by the admin; still sending heartbeats | admin |
| `BLOCKED` | Blocked by the admin; heartbeat receives 403 | admin |
| `ERROR` | Agent reported a failure | agent/backend |

From Phase 5 on, a device is eligible for traffic only when it is `ONLINE` **and** has a tunnel connected to the gateway.

## 3. Security

### 3.1 Agent (ESP32)

- HTTPS is mandatory in production builds (verified at compile time). HTTP is only allowed in the `esp32s3-dev` environment.
- The VPS certificate is validated against the CA pinned in the firmware (`firmware/include/ca_cert.h`). With no CA configured, the agent refuses the connection (fail closed).
- The backend URL is fixed in production builds; the configuration portal only allows changing it in development builds. This prevents anyone within range of the setup AP from redirecting the agent to another server and capturing the secret.
- The setup AP requires a WPA2 password (minimum 8 characters, checked at compile time), stays open for at most 10 min, and only comes up on the first boot, via the button (BOOT held for 3 s), or after a prolonged Wi-Fi failure.
- Secrets (Wi-Fi password, token, device secret) are never written to the serial log.
- Phase 6: Secure Boot v2 + Flash Encryption (protects NVS) + signed OTA.

### 3.2 Protection of the resident's network (critical requirement)

Proxy client traffic exits through the residence's network. **The agent can never be used to reach the resident's
LAN** (router, cameras, NAS) or internal services. Two layers of defense:

1. **Gateway:** resolves the destination DNS, refuses non-public IPs (RFC 1918, CGNAT 100.64/10, loopback,
   link-local, multicast, reserved, IPv6 ULA and link-local) and ports outside the policy. It sends the agent only
   an **already-validated IP + port**.
2. **Agent:** revalidates the received IP and refuses any private destination or one on its own local subnet, even if
   the gateway is compromised or buggy.

Default port policy: 80 and 443. SMTP (25/465/587) is always blocked.

### 3.3 Proxy accounts

- Passwords generated with a CSPRNG, shown only once (at creation or rotation) and stored with bcrypt (the Laravel
  default; Go verifies the `$2y$` format natively). To avoid paying the bcrypt cost on every connection, the gateway
  keeps a short cache of successful verifications, invalidated by the revocation and rotation commands.
- The default alphabet is alphanumeric (no symbols), because `@ : / # ?` break proxy URLs
  (`https://user:pass@host`) in many clients. Default length of 24 characters (~142 bits). Symbols are optional.
- Every account has a data allowance in GB; there is no unlimited account (§6).
- The gateway accepts client connections only over TLS (spec §5.2).

### 3.4 Traffic accounting (spec §8.4)

- **upload** = bytes sent by the proxy client to the destination (client → gateway → agent → destination)
- **download** = bytes received from the destination by the client
- **total** = upload + download

Each account has a single allowance (`max_total_bytes` = upload + download). When it is reached, the sessions drop and the
account stays in `LIMIT_REACHED` for good. The source of truth is the gateway; the agent's metrics are only
supplementary. `proxy_usage` has a unique key `(proxy_account_id, device_id, period_start)` and is written via
*upsert*, which avoids duplication on reconnections (spec §11).

## 4. Agent ↔ gateway tunnel

The tunnel is opened **by the ESP32**: an outbound TLS connection to `gateway:7443`, authenticated with the
`device_secret` (SHA-256 against `devices.secret_hash`). This avoids opening ports on the resident's router.
Over this connection, several streams (one per client connection) are multiplexed with binary frames of a
7-byte header + up to 4096 of payload: `AUTH`/`AUTH_OK`/`AUTH_FAIL`, `OPEN` (already-validated IPv4 + port),
`OPEN_OK`, `OPEN_FAIL`, `DATA`, `WINDOW` (credit-based flow control, required by the ESP32-S3's limited RAM),
`FIN` (half-close), `RST`, `PING`, and `PONG`. The concurrent stream limit comes from
`devices.max_sessions`.

The full protocol specification is in [`TUNNEL.md`](TUNNEL.md). The gateway (Go) implements it in
`gateway/internal/tunnel`; the agent, in the firmware at `firmware/src/tunnel_agent.cpp`.

## 5. Development status

| Phase | Status |
|---|---|
| 1 — ESP32 agent | Implemented: identification, Wi-Fi portal, auto-join, heartbeat, telemetry. Compiles without warnings (`-Wall -Wextra`); tested on a real ESP32-S3, which goes `ONLINE` in the backend. |
| 2 — Backend | Implemented (Laravel 13): migrations for all tables, enroll and heartbeat per `DEVICE-API.md`, IP history, events, `OFFLINE` detection, administrative API with roles, Docker. Automated tests (106 with Phase 4) passing on SQLite and PostgreSQL. |
| 3 — Panel | Implemented (Vue 3 at `/admin`): dashboard, devices (they appear on their own), detail with administrative actions, and map. Updates via polling; WebSocket pending. |
| 4 — Proxy accounts | Implemented: clients, accounts (fixed device or pool) sold as a data allowance in GB, actions, auditing, control channel on Redis, and panel screens. Contract with the gateway in [`PROXY-ACCOUNTS.md`](PROXY-ACCOUNTS.md). Real traffic depends on the gateway (Phase 5). |
| 5 — Gateway | Implemented (Go, `gateway/`): ESP32 TLS tunnel, three client frontends sharing one account — **HTTP/HTTPS (CONNECT) forward proxy** (`:8443`), **SOCKS5 proxy** (`:1080`) and the **request-forwarding API** (`POST /v1/fetch`, `:8090`) — account validation (§2), device selection (§3), blocking of non-public destinations (§4), byte accounting with allowance cutoff (§6), and control channel on Redis (§5). All three go through the same `Manager.Dial`, so auth/policy/limits/accounting are identical. Protocol in [`TUNNEL.md`](TUNNEL.md); agent in the firmware (`tunnel_agent.cpp`). Unit and integration tests (TLS tunnel server + echo agent + database) passing. **Validated end to end on hardware** (2026-12-10): client → gateway → ESP32 tunnel → destination over CONNECT, plain HTTP and SOCKS5, with the session and usage recorded and the exit through the residential IP. Panel: **Sessions** (`/admin/sessions`) and **Traffic usage** (`/admin/usage`) pages reading `proxy_sessions` and `proxy_usage`. |
| Client portal (`/app`) | Implemented (Vue 3, second bundle `client.js`): a minimal landing at `/` with only **Sign in** and **Take a key**; sign-up mints a **UUID access key** (single login, stored only as a hash, unrecoverable) and nothing else — no name, email, plan or payment. Once signed in, the client **requests a proxy** (GB + fixed/rotating); the request lands in `/admin` for an operator to approve (by allocating a proxy account) or deny. Dashboard shows the request state, an 80%-of-allowance alert, traffic chart, sessions, and PHP/Node/Python API guides; when the allowance is used up the client can request a new proxy. Bilingual pt/en (pt default). Auth is a UUID bearer token on `/api/v1/client`. Terms/Privacy with a strict AUP. |
| 6 — Security and scale | Pending |

## 6. Changes relative to the specification

| Date | Change | Reason |
|---|---|---|
| 2026-12-10 | A proxy account is a **data allowance in GB** (upload + download), with no time-based validity or time limits. Once the allowance is exhausted, the sessions drop and the account becomes inactive for good (`LIMIT_REACHED`); there is no renewal or usage reset. This replaces the validity (§7) and the time-based and direction-based limit (§8.4) parts of the README. | Product decision |
| 2026-12-10 | **ESP32 credential without validity:** once it joins the network, the device does not expire. | What runs out is the client's proxy account |
| 2026-12-10 | **No installations, no provisioning tokens, and no pre-registration:** an ESP32 with the fleet firmware enrolls itself (fleet key) and appears in the panel. This replaces token-based provisioning. | Just plug in the ESP32 |
| 2026-12-10 | **No owner, address, or consent in the system:** the device serves traffic as soon as it goes online. Authorizing who owns each network is up to the operator, outside the system. The location comes only from the public IP. | Operator decision |
| 2026-12-10 | **Self-service client portal** (`/app`): customers register themselves and are identified only by a random UUID access key (no name/email; stored as a hash, unrecoverable). Admin client creation no longer collects personal data — operators provision a UUID-only client or let customers self-register, then allocate a proxy. | Product decision |
| 2026-12-12 | **No payment / no BTC**: the BTC order system was removed. A logged-in client requests a proxy (GB + fixed/rotating) and an operator approves (by allocating a proxy account) or denies it in `/admin`. Admin client creation mints a UUID only — no plan or personal data. The landing page is now just **Sign in** / **Take a key**. | Product decision (replaces the earlier placeholder-BTC note) |
| 2026-12-10 | **Positioning & AUP**: the service is marketed for lawful web scraping / data collection, with an Acceptable Use Policy forbidding DDoS, scanning, exploitation, intrusion and malware. It is **not** a "no-logs" service — session metadata and per-GB usage are logged for billing and abuse control, while traffic payload content is not inspected or sold. | Honest, policy-compliant framing |
| 2026-12-12 | **HTTP/CONNECT and SOCKS5 proxy frontends re-added** alongside the request-forwarding API (they had been dropped on 2026-12-10). All three share one account and the same `Manager.Dial` path (auth, destination policy, private-IP block, limits, accounting). Re-validated end to end on hardware over CONNECT, plain HTTP and SOCKS5. The per-account `protocols` table is not enforced — any ACTIVE account may use any frontend. | User request |
| 2026-12-10 | **Geolocation is server-side from the public IP.** Default source is a free, no-signup, **no-rate-limit** HTTP service (wp-statistics geo); optional offline MaxMind GeoLite2 `.mmdb` take priority when present and add ASN/operator. Lookups run only on IP change and are cached per IP. `rg:geo-refresh` backfills devices. | Free, no key, no rate limit (vs. the earlier ipwho.is / GeoLite2-download plan) |
| 2026-12-10 | **Self-hosted world map, no external tile API**: a bundled world TopoJSON drawn with `d3-geo` on `<canvas>` — a flat 2D view and a drag-to-rotate 3D globe (dropped Leaflet/OpenStreetMap). A live **threat-map** view polls `/admin/activity/live` ~every 2 s and animates an arc from each device to the destination country of every new request. The public landing reuses the globe (decorative, arcs from Brazilian cities). | Dark theme, offline, no tile dependency |
