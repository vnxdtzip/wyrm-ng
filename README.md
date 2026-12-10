# Wyrm-ng — Technical Specification

**Version:** 2.0  
**Status:** Implemented (actively developed)  
**Architecture:** Centralized VPS + distributed ESP32-S3 agents + Web Admin Panel + Client Portal.

This document describes the system as built. The stack is a Laravel 12 backend serving a
Vue 3 admin panel and client portal, a Go proxy gateway, and ESP32-S3 firmware
(PlatformIO), deployed with Docker Compose. For implementation detail see
`docs/ARCHITECTURE.md`, `docs/DEVICE-API.md`, `docs/TUNNEL.md`, `docs/PROXY-ACCOUNTS.md`,
`deploy/DEPLOY.md`, and the per-component READMEs (`backend/`, `gateway/`, `firmware/`).

# 1. Objective

Develop a platform for managing ESP32-S3 devices connected to different residential networks, with centralized administration through a VPS.

The system must provide:

- Automatic ESP32 enrollment and provisioning.
- Individual device identification.
- Network, public IP, and uptime monitoring.
- Approximate geolocation.
- Client management.
- Generation of proxy access credentials.
- Selection of a specific ESP32.
- Random selection among available ESP32s.
- Support for a request-forwarding API (`POST /v1/fetch`), HTTP/HTTPS (CONNECT), and SOCKS5.
- Per-account traffic accounting.
- Data-allowance (GB) limits per account: when the allowance is spent, the account stops proxying.
- Immediate access cancellation.
- Real-time session monitoring, including a live world map of outgoing requests.
- A self-service client portal: a client takes a key (random UUID) and requests a proxy, which an administrator approves.

# 2. Architecture

```text
                    WEB ADMIN PANEL
                           |
                           |
                    +--------------+
                    |     VPS      |
                    |              |
                    | API REST     |
                    | Proxy Gateway|
                    | Auth Manager |
                    | Device Mgmt  |
                    | PostgreSQL  |
                    | Redis        |
                    | WebSocket    |
                    | Traffic Stats|
                    +--------------+
                           |
                    +--------------+
                    | Proxy Clients|
                    +--------------+
                           |
                   Device selection
                           |
          +----------------+----------------+
          |                |                |
     +---------+      +---------+      +---------+
     | ESP32 1 |      | ESP32 2 |      | ESP32 3 |
     +---------+      +---------+      +---------+
          |                |                |
       Wi-Fi A          Wi-Fi B          Wi-Fi C
          |                |                |
     Residence A      Residence B      Residence C
          |                |                |
      Public IP A      Public IP B      Public IP C
```

The client connects to the VPS address. The VPS authenticates the user, checks their permissions, and selects the authorized residential device.

Communication with the ESP32 must occur over a persistent channel initiated by the device itself.

The traffic of each session must be accounted for at the gateway, both inbound and outbound.

# 3. Web Admin Panel

The panel includes the following modules:

1. Dashboard.
2. Devices — self-enrolled; no pre-registration.
3. Map — a self-hosted world map (flat 2D and a rotating 3D globe) with a live, threat-map-style view of outgoing requests.
4. Clients.
5. Proxy Accounts.
6. Sessions.
7. Traffic usage.

Firmware management, logs/auditing and settings are planned (the panel lists them as "coming soon"). There is no "Installations" module — devices enroll themselves (see §4).

# 4. Device management

Each device must have:

- Device ID.
- Site ID.
- Wi-Fi MAC.
- SSID.
- BSSID.
- Local IP.
- Public IP.
- Approximate location.
- Uptime.
- RSSI.
- Free heap.
- Firmware version.
- Last heartbeat.
- Authentication state.

States:

- ONLINE
- OFFLINE
- CONNECTING
- PROVISIONING
- MAINTENANCE
- BLOCKED
- ERROR

Enrollment is automatic: after connecting to Wi-Fi, the ESP32 registers itself with the VPS using a shared **fleet enrollment key** carried in the firmware (`RG_DEVICE_ENROLL_KEY`, matched by the backend). There is no per-device pre-registration, installation record, or responsible-party/consent step — plugging a device in with the right firmware makes it appear in the panel automatically. The firmware also assigns itself a random locally-administered MAC on boot and reports its own public (egress) IP to the backend.

A device never expires once enrolled; only client proxy accounts are limited (by data allowance). Devices that do not carry the correct fleet key cannot enroll and are refused.

# 5. Proxy Accounts Module

## 5.1. Objective

Create an administrative module to generate proxy access accounts with random usernames and passwords.

Each account must have:

- Username.
- Password.
- Allowed proxy type(s).
- Authorized device or device pool.
- Creation date.
- Data allowance (bytes / GB) — the primary limit.
- Current usage (bytes).
- Status.
- Usage history.

Optional time-based limits (validity window, max session time) still exist in the schema but are secondary; the account is driven by its data allowance.

The administrator must be able to create, query, edit, suspend, cancel, and delete credentials.

## 5.2. Proxy types

The system must support three modes:

| Protocol | Description |
|---|---|
| HTTP Proxy | Proxy for HTTP requests |
| HTTPS CONNECT | TCP tunnel for HTTPS connections |
| SOCKS5 | SOCKS version 5 proxy |

The modes must be enabled individually per account.

SOCKS5 support must use username and password authentication.

HTTP support must include appropriate proxy authentication.

HTTPS CONNECT must use authentication when establishing the tunnel.

Credentials must never be transmitted over unencrypted connections. Access to the gateway must use TLS.

## 5.3. Account generation for a specific ESP32

The panel must provide an option:

**Generate Proxy — Specific device**

The administrator selects an online ESP32 and creates a credential bound to that device.

Example:

```text
Proxy Account

Username: rg_8k2m9x
Password: **************

Device:
ESP32-A1B2C3D4E5F6

Exit IP:
Residential IP observed by the VPS

Protocol:
SOCKS5 / HTTP / CONNECT

Status:
ACTIVE
```

The account must use exclusively the selected device.

If the device goes offline, the account must become unavailable or temporarily suspended, according to the configured policy. Automatic migration to another device must not occur when the mode is fixed device.

## 5.4. Account generation with random selection

The panel must provide a second option:

**Generate Proxy — Device pool**

This mode allows all eligible and online ESP32s to be used.

The system must automatically select an available device.

Example:

```text
Proxy Account

Username: rg_random_82kx
Password: **************

Mode:
RANDOM POOL

Available devices:
ESP32-001
ESP32-002
ESP32-003
ESP32-004

Selection:
RANDOM

Status:
ACTIVE
```

The selection must occur when each new session is established, according to the configured rules.

Rules:

- Only authenticated devices may participate.
- Only online devices may be selected.
- Blocked devices must be ignored.
- Devices under maintenance must be ignored.
- Devices without available capacity must be ignored.
- Devices that do not meet the usage policies must be ignored.

Random selection must be performed by the VPS.

## 5.5. Device rotation

The pool mode must allow configuring:

- Random selection per new connection.
- Staying on the same device during a session.
- Selecting another device for new sessions.
- Excluding specific devices from the pool.
- Maximum number of concurrent sessions per device.

**Important:** an already-established session must remain bound to the same device until it is closed. The exit IP must not change in the middle of a TCP connection. Rotation occurs between new sessions.

The system must also offer a persistent session option, in which new connections from the same client can remain bound to the chosen device for a configurable period.

# 6. Credential creation

## 6.1. Automatic generation

The system must generate random and unique usernames and passwords.

Example:

```text
Username: rg_7k9x2m8p
Password: 4Xq!9nK#2vP@8sLm
```

Requirements:

- Unique username.
- Cryptographically random password.
- Configurable length.
- Secure storage.
- Password shown only at creation time, according to the security policy.
- Passwords stored using appropriate hashing.
- Ability to revoke and generate new credentials.

The system must not use predictable, sequential, or shared passwords.

## 6.2. Generation settings

The form allows configuring:

- Account name or description.
- Usage mode (specific device or pool).
- Authorized protocols.
- Data allowance (GB) — the primary limit.
- Concurrent session limit.
- Destination restrictions.
- Initial status.

On credential generation the panel shows the username, password and the HTTP / SOCKS5 proxy connection strings once (the password is stored only as a hash and is not shown again).

# 7. Data allowance control

Each account is limited by a **data allowance (GB)**, not by time. The administrator
chooses how many gigabytes the account may transfer; the gateway accounts every session
against that allowance.

Options (examples): 1 GB, 5 GB, 10 GB, 50 GB, or a custom amount; unlimited only with
explicit administrative authorization.

When the allowance is exhausted:

1. The account is marked `LIMIT_REACHED`.
2. New connections are refused.
3. Existing sessions are terminated (when `terminate_on_limit` is set).
4. The event is logged.
5. The panel updates the status.

The accounting basis (upload, download, or the sum of the two) is defined explicitly, and
usage is reset only by an administrator (which returns the account to `ACTIVE`).

Time-based controls remain available as optional, secondary limits (a validity window and a
maximum per-session time), but the normal lifecycle is driven by the data allowance.
**The ESP32 devices themselves never expire** — only client proxy accounts are bounded.

# 8. Traffic and byte usage control

## 8.1. Objective

The panel must individually account for the data usage of each proxy user.

Accounting must occur at the VPS gateway, where sessions are authenticated and forwarded.

The ESP32 may provide supplementary metrics, but must not be the primary source of accounting.

## 8.2. Per-user metrics

The panel must display:

- Bytes sent.
- Bytes received.
- Total transferred.
- Usage in KB.
- Usage in MB.
- Usage in GB.
- Number of connections.
- Number of sessions.
- Time connected.
- Devices used.
- Usage history.

Example:

```text
ACCOUNT: rg_8k2m9x

Bytes sent:           125 MB
Bytes received:       840 MB
Total used:           965 MB

Sessions:             18
Time connected:       02h 35min

Device used:
ESP32-001

Status:
ACTIVE
```

The values must be obtained from the gateway's real metrics.

## 8.3. Usage history

Create a screen with charts for:

- Usage per hour.
- Usage per day.
- Usage per month.
- Upload versus download.
- Usage per device.
- Usage per account.

The administrator must be able to filter by period.

## 8.4. Traffic limits

Each account may have a transfer limit.

Examples:

- 100 MB.
- 500 MB.
- 1 GB.
- 5 GB.
- 10 GB.
- Custom limit.
- Unlimited, subject to administrative authorization.

When the limit is reached:

1. Block new connections.
2. Terminate existing sessions according to the policy.
3. Mark the account as LIMIT_REACHED.
4. Log the event.
5. Update the panel.

The accounting must clearly define whether it considers bytes sent, received, or the sum of the two.

# 9. Cancellation and suspension

The administrator must be able to cancel an account's access immediately.

Available actions:

| Action | Description |
|---|---|
| Suspend | Temporarily blocks new connections |
| Reactivate | Restores access |
| Cancel | Permanently revokes the credential |
| Terminate sessions | Closes all active sessions |
| Renew | Extends validity |
| Reset usage | Resets the counter according to the policy |
| Generate new credentials | Replaces username and password |

Cancellation must be applied at the gateway, not only in the panel.

The VPS must prevent new authentications and terminate the sessions associated with the account.

The application must use a fast revocation mechanism, without relying on the natural expiration of tokens.

# 10. Session management

Create a page called **Active Sessions**.

The table must display:

| Field | Description |
|---|---|
| Session ID | Session identifier |
| Username | Authenticated account |
| Protocol | HTTP, CONNECT, or SOCKS5 |
| Device | Selected ESP32 |
| Exit IP | Observed residential IP |
| Destination | Authorized connection destination |
| Start | Opening time |
| Duration | Session time |
| Upload | Bytes sent |
| Download | Bytes received |
| Status | Active or closed |

Administrative actions:

- Terminate an individual session.
- Terminate all sessions of a user.
- Suspend a user.
- View details.
- View history.

The panel must receive real-time updates.

# 11. Database

In addition to `users`, `clients` (self-service, keyed by a random UUID — see §17) and
`devices` (self-enrolled; there is no `installations` table), the proxy module uses the
structures below. Only the core columns are listed; see the Laravel migrations for the full
set.

## 11.1. proxy_accounts

```text
id
client_id                 -- owning client (nullable)
username
password_hash             -- bcrypt; never plaintext
description
selection_mode            -- FIXED | RANDOM_POOL
fixed_device_id           -- FIXED mode: the bound device
pool_scope                -- ALL eligible devices | SELECTED (proxy_account_devices)
sticky_session_seconds    -- keep a client on one device for a period
offline_policy            -- FIXED mode, device offline: REJECT | SUSPEND
status                    -- ACTIVE | SUSPENDED | LIMIT_REACHED | REVOKED
status_reason
max_total_bytes           -- data allowance (the primary limit)
max_upload_bytes          -- optional sub-limits
max_download_bytes
terminate_on_limit
max_concurrent_sessions
destination_policy        -- JSON destination restrictions
used_upload_bytes         -- live counters
used_download_bytes
used_seconds
usage_reset_at
valid_from                -- optional time window (secondary)
expires_at
max_session_seconds
created_by
revoked_at
created_at
updated_at
```

The `selection_mode` field accepts `FIXED` or `RANDOM_POOL`; `status` is one of
`ACTIVE`, `SUSPENDED`, `LIMIT_REACHED`, `REVOKED`.

## 11.2. proxy_account_devices

Associates accounts with the devices they are allowed to use.

```text
id
proxy_account_id
device_id
enabled
created_at
updated_at
```

## 11.3. proxy_account_protocols

```text
id
proxy_account_id
protocol
enabled
created_at
```

Protocols:

```text
HTTP
CONNECT
SOCKS5
```

## 11.4. proxy_sessions

```text
id
proxy_account_id
device_id
protocol
source_ip
destination_host
destination_port
started_at
ended_at
duration_seconds
upload_bytes
download_bytes
total_bytes
status
termination_reason
created_at
updated_at
```

## 11.5. proxy_usage

Stores usage aggregations.

```text
id
proxy_account_id
period_start
period_end
upload_bytes
download_bytes
total_bytes
session_count
duration_seconds
created_at
```

## 11.6. proxy_audit_logs

```text
id
proxy_account_id
action
performed_by
description
metadata
created_at
```

Passwords must not be stored in plain text.

Usage metrics must be recorded consistently, avoiding duplication during reconnections or communication failures.

## 11.7. clients (self-service)

A client is identified only by a random UUID (the "key"). Only a hash of the key is stored —
losing the key means losing the account, by design. The admin adds nothing but sees
self-registered clients to allocate proxies to them.

```text
id
public_ref          -- short public reference
uuid_hash           -- hash of the access key (the key itself is never stored)
self_registered
status
desired_bytes       -- allowance the client asked for
exit_mode           -- FIXED | ROTATING
created_at
updated_at
```

## 11.8. proxy_requests

A logged-in client requests a proxy (how much data, fixed or rotating exit); an administrator
approves or denies it from the panel. There is no payment flow (BTC orders were removed).

```text
id
client_id
requested_bytes
exit_mode           -- FIXED | ROTATING
status              -- PENDING | APPROVED | DENIED
reason              -- operator note when denied
decided_by
decided_at
created_at
updated_at
```

# 12. Proxy management API

Prefix: `/api/v1/admin` (session auth via Laravel Sanctum).

| Method | Endpoint | Description |
|---|---|---|
| GET / POST | /proxy-accounts | List / create accounts |
| GET / PATCH / DELETE | /proxy-accounts/{id} | Query / update / delete |
| POST | /proxy-accounts/{id}/suspend · /reactivate · /revoke | Lifecycle actions |
| POST | /proxy-accounts/{id}/credentials/rotate | Generate new credentials |
| GET | /proxy-accounts/{id}/usage · /sessions · /audit | Usage, sessions, audit log |
| POST | /proxy-accounts/{id}/sessions/terminate | Terminate the account's sessions |
| GET | /proxy-sessions · /proxy-sessions/summary | List sessions / summary |
| POST | /proxy-sessions/{id}/terminate | Terminate one session |
| GET | /activity/live | Live feed of recent requests (origin → destination) for the map |
| GET / POST | /clients | List / add clients |
| POST | /clients/provision | Allocate a proxy to a client (approves their request) |
| POST | /proxy-requests/{id}/deny | Deny a client's proxy request |
| GET | /devices · /devices/{id} | Devices |

All routes require administrative authentication; write actions require the ADMIN or OPERATOR role.

# 13. Proxy service security

The service must be developed for authorized and controlled use.

Mandatory requirements:

- Individual authentication.
- Exclusive credentials.
- TLS for gateway access.
- Connection limits.
- Bandwidth limits.
- Authorized-destination policies.
- Blocking of access to private networks and internal services.
- SSRF protection.
- Abuse blocking.
- Session auditing.
- Isolation between accounts.
- Rate limiting.
- Immediate revocation.
- Protection against improper reuse of credentials.

The service must not allow open relay, anonymous access, or unrestricted forwarding to arbitrary destinations.

The platform must have an acceptable use policy and abuse response mechanisms.

# 14. Considerations about the ESP32-S3

The ESP32-S3 must act as a residential connectivity agent and maintain the persistent channel with the VPS.

Client authentication processing, account management, device selection, and traffic accounting must occur primarily on the VPS.

The actual forwarding of sessions must be developed with attention to the ESP32-S3's memory, socket, and throughput limitations.

Before commercial operation, capacity testing must be performed. If the ESP32-S3 cannot handle the expected volume, dedicated Linux hardware for the residential agent must be evaluated, keeping the same provisioning and management architecture.

# 15. Development stages

Phases 1–5 and 7 are implemented and running; Phase 6 (hardening) is partially done. The
checklists below are the original plan, updated to reflect what is built.

## Phase 1 — ESP32 agents — done
- [x] Automatic identification.
- [x] Wi-Fi configuration.
- [x] Auto-join.
- [x] Heartbeat.
- [x] SSID and BSSID collection.
- [x] Local IP collection.
- [x] Uptime.
- [x] Individual authentication (fleet enrollment key).

## Phase 2 — Backend — done
- [x] Laravel.
- [x] PostgreSQL.
- [x] Redis.
- [x] API.
- [x] Automatic fleet enrollment (keyed; no installations).
- [x] Device registration.
- [x] Provisioning.
- [x] Monitoring.
- [x] IP history.

## Phase 3 — Web Admin Panel — done
- [x] Dashboard.
- [x] ESP32 listing.
- [x] Individual details.
- [x] Map.
- [x] SSID and BSSID.
- [x] Public IP.
- [x] Uptime.
- [x] Live updates (polling; WebSocket planned).
- [x] Administrative control.

## Phase 4 — Proxy Accounts — done
- [x] Account registration.
- [x] Random username and password generation.
- [x] Binding to a specific device.
- [x] Binding to a device pool.
- [x] Random selection.
- [x] Request-forwarding API (`/v1/fetch`) support.
- [x] HTTP / HTTPS CONNECT support.
- [x] SOCKS5 support.
- [x] Data-allowance (GB) control.
- [x] Optional time limit.
- [x] Suspension and cancellation.

## Phase 5 — Gateway and sessions — done
- [x] Proxy authentication.
- [x] Session management.
- [x] Controlled forwarding.
- [x] Device selection.
- [x] Byte accounting.
- [x] Usage history.
- [x] Remote termination.
- [x] Immediate revocation.
- [x] Auditing.

## Phase 6 — Security and scalability — partially done
- [ ] Secure Boot.
- [ ] Flash Encryption.
- [ ] Signed OTA.
- [x] Credential protection (hashed, shown once).
- [ ] Load testing.
- [x] Monitoring (offline detection, heartbeats).
- [ ] Alerts.
- [ ] Evaluation of alternative hardware.

## Phase 7 — Client portal, geolocation, deploy — done
- [x] Self-service client portal (UUID key, request a proxy, approve/deny).
- [x] Server-side geolocation (wp-statistics API; optional offline GeoLite2).
- [x] Self-hosted 2D/3D world map + live request (threat-map) view.
- [x] Docker Compose deploy; Cloudflare support; nftables firewall helper.
- [x] Device reports its own egress IP; random locally-administered MAC.

# 16. Acceptance criteria

The platform must allow the administrator to:

1. View all connected ESP32s.
2. Identify their Wi-Fi networks.
3. View public IPs and uptime.
4. Generate a proxy account for a specific ESP32.
5. Generate a proxy account for a pool of ESP32s.
6. Generate a random username and password.
7. Choose the request-forwarding API, HTTP/HTTPS CONNECT, or SOCKS5.
8. Configure the account's data allowance (GB).
9. Optionally configure secondary time limits.
10. Query bytes sent and received.
11. Query usage history.
12. View active sessions.
13. Identify which ESP32 is serving each session.
14. Terminate an individual session.
15. Cancel an account immediately.
16. Suspend and reactivate an account.
17. Generate new credentials.
18. Follow events in real time.
19. Approve or deny client proxy requests from the portal.

# 17. Client portal

Alongside the admin panel, the application serves a public, self-service **client portal**
(Vue 3, same dark theme, PT/EN with Portuguese as the default).

- **Landing** — brand, a *Sign in* / *Take a key* pair, and a decorative rotating 3D globe
  showing requests leaving from homes across Brazil (illustrative, not live data).
- **Take a key** — generates a random UUID, which is the account's only credential. No email,
  name, or phone is collected. Only a hash of the key is stored: **if the client loses the key,
  the account cannot be recovered**, by design.
- **Dashboard** — the client's own usage, active sessions, a traffic chart, and an API usage
  guide. A visible alert fires when usage reaches 80% of the allowance.
- **Request a proxy** — the client asks for an amount of data (GB) and an exit mode (fixed IP
  or rotating). The request appears in the admin panel for an operator to **approve** (by
  provisioning the client a proxy) or **deny**. There is no payment flow.
- **Terms of Use** and **Privacy Policy** pages set an acceptable-use policy: the service must
  not be used for abuse such as DDoS, exploitation, vulnerability scanning, or hacking tools.

# 18. Geolocation and live map

Device and destination IPs are geolocated **server-side** from the public IP — no firmware
involvement:

- The default source is a free, no-signup, **no-rate-limit HTTP service** (wp-statistics geo):
  country, region, city and coordinates. Offline MaxMind **GeoLite2** `.mmdb` databases are an
  optional override that adds ASN/operator data and keeps the IP on the server.
- Lookups run only when an IP changes and are cached per IP, so the service is queried rarely.
  Run `php artisan rg:geo-refresh` to backfill existing devices after changing the source.

The admin **Map** is self-hosted — **no external tile API**. A bundled world TopoJSON is drawn
with `d3-geo` on a `<canvas>`: a flat 2D view and a drag-to-rotate 3D globe. On top of it, a
live, threat-map-style view polls `/activity/live` roughly every two seconds and animates a
glowing arc from each device's location to the destination country of every new proxy request.

# 19. Expected result

A centralized management platform for residential agents, with a complete web administration panel.

The administrator will be able to manage the ESP32s, view their connectivity conditions, and create proxy accounts that are individual or use random selection among eligible devices.

Each account has its own username and password, configurable protocols, a data allowance (GB), optional secondary time limits, and session control.

The panel must allow following each user's usage in bytes, identifying the devices used, and canceling access immediately.

The architecture must keep the VPS as the center of authentication, management, accounting, and selection, while the residential devices operate as authenticated connectivity agents.
