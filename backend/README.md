# Backend — Wyrm-ng

Control-plane REST API (Laravel 13, PHP 8.4) and web administration panel: auto-enrollment and heartbeat
of the ESP32-S3 agents, device states, proxy accounts, and the administrative API. Just power on an ESP32 with the
fleet firmware: it enrolls itself and appears in the panel, with no pre-registration. The design decisions are in
[`../docs/ARCHITECTURE.md`](../docs/ARCHITECTURE.md). The contract with the firmware is in
[`../docs/DEVICE-API.md`](../docs/DEVICE-API.md).

## Running locally (SQLite)

```powershell
cd backend
php C:\ProgramData\ComposerSetup\bin\composer.phar install   # or: composer install
npm install
npm run build                                                 # builds the panel (public/build)
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan rg:create-user admin@example.com                 # prints the password only once
php artisan serve --host=0.0.0.0 --port=8000
```

Panel: **http://localhost:8000/admin**. To open it from another address (e.g., the machine's IP on the network), add
`host:port` to `SANCTUM_STATEFUL_DOMAINS` in `.env`; the panel login uses a session cookie only for those addresses.
During panel development, `npm run dev` recompiles and reloads the page on every change.

In another terminal, run the scheduler (it marks as `OFFLINE` the devices that stopped sending heartbeats):

```powershell
php artisan schedule:work
```

For the ESP32 to use this server, set in `firmware/include/local_config.h`:

```c
#define RG_LOCAL_API_URL "http://YOUR-PC-IP:8000"
```

On the local network, the "public IP" recorded will be the ESP's IP on the LAN, and the geolocation will be empty. This is
expected: the real data appears when the backend runs on the VPS.

## Running with Docker (PostgreSQL + Redis)

```bash
cp deploy/.env.example deploy/.env      # change the passwords and fill in APP_KEY
docker compose -f deploy/docker-compose.yml up -d --build
docker compose -f deploy/docker-compose.yml exec backend php artisan rg:create-user admin@example.com
```

Services: `postgres`, `redis` (Valkey), `migrate` (applies the migrations and exits), `backend` (PHP-FPM),
`scheduler`, and `nginx` (port `HTTP_PORT`, default 8080). In production, terminate TLS at nginx or at a proxy in front:
the production firmware only speaks HTTPS.

## Tests

```powershell
php artisan test                         # in-memory SQLite
```

```bash
# same suite against PostgreSQL (separate rg_test database)
docker compose -f deploy/docker-compose.yml --profile test run --rm backend-test
```

## Web panel

A Vue 3 application in `resources/js`, served by Laravel at `/admin` and fed by the API below.

- **Session-based login** (HttpOnly cookie + CSRF, Sanctum SPA mode): no token lives in JavaScript.
- **Screens:** dashboard (devices by state, whether auto-enrollment is on, recent events),
  devices (they appear on their own; filters and search), device detail (all fields from spec §4, administrative
  actions, events, and IP history), and map (self-hosted 2D/3D world map with a live threat-map view).
- **Proxy accounts (Phase 4):** each account is a **data allowance in GB** (upload + download), with no time-based
  validity. When the allowance runs out, the sessions are terminated and the account becomes `LIMIT_REACHED` ("Exhausted") for good:
  nothing reactivates it, it can only be deleted. Screens: clients, a list with usage and remaining balance, generation by specific
  device or by pool, editing (the allowance can only increase), detail with sessions, usage per device, and
  auditing, and the actions suspend, reactivate, new credentials, terminate sessions, cancel, and delete.
- **Updates:** the screens query the API every 5–15 s (the "Live" indicator at the top shows the last
  update). WebSocket is left for a later phase.
- **Sessions and traffic usage** screens are live; firmware, logs and settings appear in the menu
  marked "coming soon".
- **State colors:** validated for color blindness and always accompanied by an icon and a label.

The map is self-hosted — no external tile service. A bundled world TopoJSON is drawn with `d3-geo`
on a `<canvas>` (flat 2D and a drag-to-rotate 3D globe); the live view polls `/api/v1/admin/activity/live`
every ~2 s and animates an arc from each device to the destination country of each new request.

## Commands

| Command | What it does |
|---|---|
| `rg:create-user {email} [--name=] [--role=ADMIN\|OPERATOR\|VIEWER]` | Creates a panel user with a generated password, shown once |
| `devices:check-offline` | `ONLINE` → `OFFLINE` after 3 missed heartbeats (scheduled every 30 s) |
| `proxy:enforce` | Terminates the proxy accounts that exhausted their allowance and applies the policy for an unavailable fixed device (scheduled every 30 s) |

## Administrative API (`/api/v1/admin`)

Authentication for scripts and integrations: `POST auth/login` with `{email, password}` →
`{token, token_type: "Bearer", expires_at, user}`. Send `Authorization: Bearer <token>` on the other calls.
The panel uses `POST auth/session` (session cookie) instead of the token. The token expires in 12 h (`SANCTUM_TOKEN_EXPIRATION`).
Login is limited to 5 attempts per minute.

Roles: **VIEWER** only reads; **OPERATOR** and **ADMIN** also make changes. A deactivated user loses access immediately,
even with a valid token.

| Method and route | Role | Description |
|---|---|---|
| `POST auth/logout` · `GET auth/me` | all | Ends the current token · user data |
| `GET dashboard` | all | Devices by state, whether auto-enrollment is on, proxy accounts by state |
| `GET devices` | all | List (`?status=ONLINE,OFFLINE`, `?pool_enabled=`, `?q=`) |
| `GET devices/{id}` | all | Detail with Wi-Fi, network, geolocation, system, and heartbeat |
| `GET devices/{id}/ip-history` | all | Public IP history (periods) |
| `GET devices/{id}/events` | all | Events (`?type=IP_CHANGED,REBOOTED`) |
| `PATCH devices/{id}` | OPERATOR+ | Name, heartbeat interval, sessions, pool, notes |
| `DELETE devices/{id}` | OPERATOR+ | Revokes the credential and removes it. If the ESP32 stays powered on, it comes back as a new device |
| `POST devices/{id}/block` · `unblock` | OPERATOR+ | Blocks (heartbeat receives 403) · unblocks |
| `POST devices/{id}/maintenance` | OPERATOR+ | `{enabled: true\|false}` |
| `POST devices/{id}/credentials/revoke` | OPERATOR+ | Revokes the secret; the ESP32 enrolls itself again with a new credential |
| `GET clients` · `GET clients/{id}` | all | Clients, with total accounts and active accounts (`?q=`, `?status=`) |
| `POST clients` · `PATCH clients/{id}` | OPERATOR+ | Create · change |
| `POST clients/provision` | OPERATOR+ | Mints a UUID-only self-service client; the access key (`uuid`) appears only in this response |
| `DELETE clients/{id}` | OPERATOR+ | Remove (409 if it has non-cancelled accounts) |
| `GET proxy/settings` | all | Gateway address and ports, password rules, allowance options in GB |
| `GET proxy/eligible-devices` | all | Devices that can serve right now, with sessions in use |
| `GET proxy-accounts` | all | List (`?status=`, `?selection_mode=`, `?client_id=`, `?device_id=`, `?q=`) |
| `GET proxy-accounts/{id}` | all | Detail: exit, allowance, protocols, destinations, and usage (with the remaining balance) |
| `GET proxy-accounts/{id}/sessions` · `usage` · `audit` | all | Sessions (`?status=`) · usage per device (`?from=`, `?to=`) · auditing |
| `POST proxy-accounts` | OPERATOR+ | Generates the account (`max_total_bytes` required: the allowance, from 1 MB to 100 TB); username and password appear only in this response |
| `PATCH proxy-accounts/{id}` | OPERATOR+ | Changes the configuration; the allowance must stay above what has already been used. Exhausted or cancelled account: 409 |
| `DELETE proxy-accounts/{id}` | OPERATOR+ | Cancels, terminates the sessions, and removes |
| `POST proxy-accounts/{id}/suspend` · `reactivate` | OPERATOR+ | `{reason?, terminate_sessions?}` · reactivates |
| `POST proxy-accounts/{id}/revoke` | OPERATOR+ | Cancels for good (`{reason?}`) |
| `POST proxy-accounts/{id}/credentials/rotate` | OPERATOR+ | New password (and new username, unless `keep_username`); appears only in this response |
| `POST proxy-accounts/{id}/sessions/terminate` | OPERATOR+ | Terminates all open sessions |
| `GET proxy-sessions` | all | Sessions of all accounts (`?status=`, `?protocol=`, `?client_id=`, `?proxy_account_id=`, `?device_id=`, `?q=` destination/IP, `?from=`, `?to=`) |
| `GET proxy-sessions/summary` | all | Sessions active now, sessions and traffic in the last 24 h |
| `GET proxy/usage` | all | Aggregated usage for the period (`?from=`, `?to=`; default 30 days): totals, daily series, top-consuming accounts and devices |
| `POST proxy-sessions/{id}/terminate` | OPERATOR+ | Terminates a session |

Lists are paginated (`data`, `links`, `meta`; `per_page` from 1 to 100, default 25).

## Client portal API (`/api/v1/client`)

The self-service client portal (`/app`, a separate Vue bundle; public landing at `/`). A client is identified by a
random **UUID access key** — its only credential, stored only as a SHA-256 hash (`clients.uuid_hash`) and therefore
unrecoverable. Send it as `Authorization: Bearer <uuid>`. CSRF does not apply (token auth, no cookies).

| Method and route | Auth | Description |
|---|---|---|
| `GET config` | public | GB bounds for proxy requests, API base URL |
| `POST register` | public | Mints a client with no plan and returns the `uuid` **once** (no name, email or payment) |
| `GET me` | key | Client + allocated account summary (usage, % used, remaining) + 80%-allowance alert + proxy-request state |
| `POST credentials` | key | Generates a fresh API password for the allocated account (shown once) |
| `GET sessions` | key | The client's own recent sessions |
| `GET usage` | key | Daily traffic series + totals (`?from=`, `?to=`; default 30 days) |
| `POST proxy-request` | key | `{gb, exit_mode}` → asks for a proxy; refused while one is pending or a usable proxy is allocated |

A logged-in client requests a proxy (how much data, fixed vs rotating). The request appears in `/admin`, where an
operator **approves** it by allocating a proxy account (`POST proxy-accounts`, which marks the request approved) or
**denies** it (`POST admin/proxy-requests/{id}/deny`). The allocated proxy account is the client's most recent
non-revoked `proxy_accounts` row. There is no payment: the operator grants the allowance on approval.

## Configuration (`.env`)

| Variable | Default | Use |
|---|---|---|
| `RG_DEVICE_ENROLL_KEY` | empty | Fleet key (minimum 32 characters; several separated by commas for rotation). The same one goes in the firmware (`RG_ENROLL_KEY`). Empty turns off auto-enrollment |
| `RG_HEARTBEAT_INTERVAL` | 30 | Interval (s) sent to new devices |
| `RG_OFFLINE_AFTER_MISSED` | 3 | Missed heartbeats until `OFFLINE` |
| `RG_DEVICE_MAX_SESSIONS` | 8 | Default concurrent sessions per device |
| `RG_GEOIP_API_URL` | wp-statistics geo (`https://geo.wp-statistics.com/{ip}?format=json`) | Free, no-signup, no-rate-limit geolocation service. `{ip}` is substituted; empty disables lookups |
| `RG_GEOIP_API_TIMEOUT` · `RG_GEOIP_CACHE_TTL` | 5 · 86400 | Per-request timeout (s) and per-IP cache TTL (s) |
| `RG_GEOIP_CITY_DB` · `RG_GEOIP_ASN_DB` | empty | Optional MaxMind GeoLite2 `.mmdb` files; take priority over the API and add ASN/operator |
| `SANCTUM_TOKEN_EXPIRATION` | 720 | Validity (min) of the panel token |
| `RG_PROXY_PASSWORD_LENGTH` | 24 | Length of the generated password for proxy accounts (16 to 64) |
| `RG_PROXY_BCRYPT_ROUNDS` | 10 | bcrypt cost for proxy account passwords |
| `RG_GATEWAY_CONTROL` | `log` | How changes reach the gateway: `redis` (production), `log`, or `null` |
| `RG_GATEWAY_PUBLIC_HOST` | host of `APP_URL` | Gateway address shown alongside the credentials |
| `RG_GATEWAY_FETCH_URL` · `RG_GATEWAY_FETCH_PORT` | empty · 8090 | Request-forwarding API base URL (else derived `http://{host}:{port}`) |
| `RG_GATEWAY_HTTP_PORT` · `RG_GATEWAY_SOCKS_PORT` | 8443 · 1080 | Ports shown in the panel's HTTP/CONNECT and SOCKS5 connection examples |
| `RG_CLIENT_MIN_GB` · `RG_CLIENT_MAX_GB` | 5 · 2000 | GB bounds for the allowance a client may request for a proxy |
| `TRUSTED_PROXIES` | empty | Proxies whose `X-Forwarded-For` is trusted. Leave empty with nginx + FastCGI |

Geolocation runs server-side from the device's public (egress) IP and feeds the device location and
the live map. By default it uses a free, no-signup, no-rate-limit HTTP service (wp-statistics geo);
optional offline MaxMind GeoLite2 `.mmdb` files take priority when present and add ASN/operator data.
Lookups run only when an IP changes and are cached per IP. `php artisan rg:geo-refresh` backfills
existing devices after changing the source.

The contract between the backend and the proxy gateway (login validation, device selection, control
channel on Redis, and what the gateway writes) is in [`docs/PROXY-ACCOUNTS.md`](../docs/PROXY-ACCOUNTS.md).
