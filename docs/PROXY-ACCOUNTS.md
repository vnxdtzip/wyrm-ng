# Proxy accounts: rules and contract with the gateway

The Laravel backend owns the proxy accounts: it creates, changes, suspends, cancels, and
computes the state of each one. The gateway (Phase 5, in Go) **reads** the accounts from
PostgreSQL, **listens** to the control channel on Redis, and **writes** sessions and
usage. This document defines what each side does, so the two agree.

Source specification: README §5 to §11, with a scope change
(2026-12-10): **each account is a data allowance in GB, with no time-based
validity.** The field is `max_total_bytes` (upload + download), required. When
usage reaches it, the sessions are terminated immediately and the account becomes
`LIMIT_REACHED` forever. There is no renewal or "usage reset"; to
continue, a new account is generated. The allowance can be increased while the
account still has balance.

## 1. Account states

| State | Meaning | Who sets it |
|---|---|---|
| `ACTIVE` | Accepts new connections while there is data balance. | backend |
| `SUSPENDED` | Refuses new connections. `suspension_source` gives the reason: `MANUAL` (operator) or `DEVICE` (fixed device unavailable with `offline_policy = SUSPEND`). | backend |
| `LIMIT_REACHED` | Allowance exhausted (`status_reason = data_exhausted`). **Final:** nothing reactivates it. | backend (scheduler) and gateway (immediately) |
| `REVOKED` | Cancelled. **Final:** nothing reactivates it. | backend |

Order of evaluation, every 30 s (`php artisan proxy:enforce`) and on every panel
action:

1. `REVOKED` and `LIMIT_REACHED` do not change anymore.
2. `used_upload_bytes + used_download_bytes >= max_total_bytes` →
   `LIMIT_REACHED`. This also applies to a suspended account, because sessions left
   open during suspension keep consuming.
3. `SUSPENDED/MANUAL` stays as is until an operator reactivates it.
4. A `FIXED` account with `offline_policy = SUSPEND` and a device unable to
   serve → `SUSPENDED/DEVICE`. It returns to `ACTIVE` on its own when the
   device comes back.
5. Otherwise → `ACTIVE`.

There is no time-based expiration: an account with balance stays `ACTIVE`
indefinitely.

## 2. How the gateway validates a login

The gateway only accepts the connection if **all** conditions hold. When in doubt,
it refuses.

1. There is a `proxy_accounts` row with a matching `username` and `deleted_at IS NULL`.
2. `password_verify` of the password against `password_hash` (bcrypt `$2y$`; in Go,
   `bcrypt.CompareHashAndPassword` accepts this prefix). Keep the result
   in a short in-memory cache (e.g., 60 s, key = username + password hash)
   to avoid paying the bcrypt cost on every connection. The cache is invalidated by the control
   channel (§5).
3. `status = 'ACTIVE'`.
4. Data balance: `used_upload_bytes + used_download_bytes < max_total_bytes`.
   The gateway checks this on its own, without waiting for the scheduler.
5. `max_concurrent_sessions`: the account's `ACTIVE` sessions are below the limit.
6. Destination allowed (§4).
7. There is a device for the exit (§3).

Credentials arrive on the request-forwarding API (§8) — there is no per-proxy-protocol
selection anymore; any `ACTIVE` account within its limits may call it. Refusals return
`401` for an invalid credential and `403` for destination/limit rule denials, with a
short error slug. The message to the client does not reveal the exact reason; the
reason goes to the gateway log.

## 3. Choosing the exit device

A device **can serve** when: `status = 'ONLINE'`,
`auth_state = 'AUTHENTICATED'`, and `deleted_at IS NULL`. An ESP32 that has just
enrolled itself is already in that state as soon as it sends the first heartbeat. The
gateway also requires the device's tunnel to be connected to it.

**`selection_mode = FIXED`:** uses only `fixed_device_id`. If it cannot
serve, the connection is refused. It never switches devices.

**`selection_mode = RANDOM_POOL`:**

- Candidates: devices that can serve, with `pool_enabled = true` and with
  capacity (`ACTIVE` sessions on the device < `devices.max_sessions`).
- `pool_scope = ALL`: all candidates, except those with a row in
  `proxy_account_devices` with `enabled = false` (excluded).
- `pool_scope = SELECTED`: only those with a row with `enabled = true`.
- `max_sessions_per_device` (optional): limit of sessions **of this account** per
  device.
- `rotation_mode`:
  - `RANDOM`: uniform draw among the candidates.
  - `ROTATE`: a draw that avoids the device of the account's previous session,
    when there is another candidate.
  - `STICKY`: the same client source IP stays on the same device for
    `sticky_session_seconds`, as long as it can serve.
- An open session **never** changes device.

## 4. Destinations

`destination_policy` (JSON, may be `null`):

```json
{ "allowed_ports": [443, 8080], "allowed_hosts": ["example.com", "*.example.org"], "blocked_hosts": ["*.ruim.com"] }
```

- `allowed_ports` empty or absent → ports `80` and `443`.
- Ports `25`, `465`, and `587` are always refused.
- `allowed_hosts` empty or absent → any public destination. With values,
  only those (`*.domain` covers the subdomains, not the domain itself).
- `blocked_hosts` always applies, even with `allowed_hosts`.
- **Always refused, for any account:** private IPs, loopback,
  link-local, CGNAT, multicast, and reserved, including when the **name**
  resolves to one of them. The gateway resolves the name first and checks the IP; the
  device checks again (the firmware already does this).

## 5. Control channel (Redis)

Channel: `rg:gateway:control`, with no key prefix. The backend publishes
**after** writing to the database. Each message is a flat JSON object with
`type`, the type's fields, and `ts` (Unix, seconds).

### `account.changed`

```json
{
  "type": "account.changed",
  "account_id": 12,
  "action": "SUSPENDED",
  "status": "SUSPENDED",
  "usernames": ["rg_8fed9bp8xb"],
  "terminate_sessions": true,
  "ts": 1796866954
}
```

The gateway must:

1. Remove from the cache all entries of the listed `usernames`. On a credential
   rotation, the list includes the old username and the new one.
2. If `terminate_sessions` is `true`, immediately terminate all open sessions
   of the account, with `termination_reason` = `action`.
3. Reload the account from the database on the next connection (do not trust the message's
   `status` as the source of truth: it is only informational).

`action` is one of: `CREATED`, `UPDATED`, `SUSPENDED`, `REACTIVATED`,
`REVOKED`, `DELETED`, `CREDENTIALS_ROTATED`, `SESSIONS_TERMINATED`,
`LIMIT_REACHED`, `DEVICE_UNAVAILABLE`, `DEVICE_AVAILABLE`. With
`LIMIT_REACHED`, `REVOKED`, and `DELETED`, `terminate_sessions` is always `true`.

### `session.terminate`

```json
{ "type": "session.terminate", "session_id": "9b1c…-uuid", "account_id": 12, "reason": "ADMIN", "ts": 1796866954 }
```

Terminates only that session.

**Message loss:** Redis Pub/Sub does not store messages. On (re)connecting
to Redis, the gateway discards the entire cache. In addition, the cache has a short
TTL (§2), so a lost message delays the change by at most that
much time.

## 6. What the gateway writes

The backend never changes this data, it only reads it.

**When opening a session:** it inserts into `proxy_sessions` (`id` UUID generated by the
gateway, `status = 'ACTIVE'`, `protocol`, `source_ip`, `device_id`,
`exit_ip` = the device's current public IP, `destination_host`,
`destination_port`, `started_at`) and updates `proxy_accounts.last_used_at`.

**During the session**, every few seconds and on close, it adds the new
bytes atomically:

```sql
UPDATE proxy_accounts
   SET used_upload_bytes   = used_upload_bytes   + $up,
       used_download_bytes = used_download_bytes + $down,
       used_seconds        = used_seconds        + $secs
 WHERE id = $account;
```

Never write the absolute value: several sessions of the same account add at the same
time, and a `SET used_* = x` would lose the usage of the others.

**When the allowance runs out** (the sum reaches `max_total_bytes`), the gateway,
immediately and without waiting for the scheduler:

1. terminates **all** open sessions of the account, with
   `termination_reason = 'LIMIT_REACHED'`;
2. marks the account as exhausted:

```sql
UPDATE proxy_accounts
   SET status = 'LIMIT_REACHED', status_reason = 'data_exhausted',
       suspension_source = NULL, status_changed_at = now()
 WHERE id = $account AND status IN ('ACTIVE', 'SUSPENDED');
```

3. refuses new logins for that account forever.

The backend scheduler does the same check every 30 s and records the
audit entry. To avoid overrunning the allowance between two measurements, the gateway
accounts for the bytes every few seconds or every few MB, whichever comes
first.

**When closing:** `status = 'CLOSED'`, `ended_at`, `duration_seconds`,
`upload_bytes`, `download_bytes`, `total_bytes`, `termination_reason`
(e.g., `CLIENT_CLOSED`, `DEVICE_LOST`, `LIMIT_REACHED`, `ADMIN`, `REVOKED`).

**Hourly usage** in `proxy_usage`, one record per account, device, and full
hour (UTC):

```sql
INSERT INTO proxy_usage (proxy_account_id, device_id, period_start, period_end,
                         upload_bytes, download_bytes, total_bytes,
                         session_count, duration_seconds, created_at, updated_at)
VALUES ($a, $d, date_trunc('hour', now()), date_trunc('hour', now()) + interval '1 hour',
        $up, $down, $up + $down, $new_sessions, $secs, now(), now())
ON CONFLICT (proxy_account_id, device_id, period_start) DO UPDATE SET
    upload_bytes     = proxy_usage.upload_bytes     + EXCLUDED.upload_bytes,
    download_bytes   = proxy_usage.download_bytes   + EXCLUDED.download_bytes,
    total_bytes      = proxy_usage.total_bytes      + EXCLUDED.total_bytes,
    session_count    = proxy_usage.session_count    + EXCLUDED.session_count,
    duration_seconds = proxy_usage.duration_seconds + EXCLUDED.duration_seconds,
    updated_at       = now();
```

**On gateway startup:** sessions left `ACTIVE` from a previous
run are closed with `termination_reason = 'GATEWAY_RESTART'`.

## 7. Credentials

- Username: `rg_` + 10 characters from `a-z` and `2-9`, without letters and digits
  that look alike. Unique, including among deleted accounts.
- Password: 24 characters by default (16 to 64), with a lowercase, an uppercase, and a
  digit; optional symbols only from `-_.~`, which do not break the proxy URL.
- Only the bcrypt hash is stored. The password appears **only once**, in the response
  to the creation or the credential rotation, with `Cache-Control: no-store`.
- Clients reach the gateway three ways, all with the same account: an HTTP/HTTPS
  (CONNECT) forward proxy (`RG_HTTP_ADDR`, default `:8443`), a SOCKS5 proxy
  (`RG_SOCKS_ADDR`, default `:1080`), and the request-forwarding API (§8). The
  credential travels in `Proxy-Authorization`/SOCKS user-pass or, for the API, in
  `Authorization: Basic` (or the JSON body), so the ingress should be served over
  TLS — in production behind a CDN/Cloudflare on the proxy domain.

## 8. Request-forwarding API (`POST /v1/fetch`)

Besides the proxy ports, the gateway exposes one HTTP endpoint (port `8090` by
default, `RG_FETCH_ADDR`) so a client can forward a single request without
configuring a proxy. Because it is one plain HTTP endpoint, it can sit behind a
CDN such as Cloudflare for DDoS protection on the ingress — the device's own
IP/port stay exposed; this hides only the control ingress, not the exit. The
HTTP/CONNECT and SOCKS5 frontends go through the same `Manager.Dial` path, so
authentication, the destination policy, the private-IP block, per-account limits
and byte accounting are identical across all three.

It applies the **same** rules as §2–§7: credential validation, account state,
destination policy (§4), the private-IP block, per-account GB limits and the byte
accounting / session records (§6). The session is logged with `CONNECT` for an
`https://` target (a raw TLS tunnel) and `HTTP` for an `http://` target.

**Request** — JSON body:

```json
{
  "method": "GET",
  "url": "https://api.ipify.org?format=json",
  "headers": { "X-Token": "abc123" },
  "body": "",
  "body_base64": false,
  "username": "rg_xxxxxxxxxx",
  "password": "…"
}
```

Credentials may instead be sent in an `Authorization: Basic` header (preferred, so
they stay out of request bodies/logs). `method` defaults to `GET`; redirects are
**not** followed (the 3xx is returned as-is); a client `Host` header is ignored
(no domain fronting); request body is capped at 1 MiB.

**Response** — JSON:

```json
{ "status": 200, "headers": { "Content-Type": ["application/json"] },
  "body": "<base64>", "body_base64": true, "truncated": false }
```

The body is always base64 (binary-safe) and capped at 16 MiB (`truncated: true`
when the origin sent more). Refusals map to `401` (auth), `403` (destination
forbidden / account limit) and `502` (no device / upstream error), with a short
`{ "error": "<slug>" }` that does not leak the internal reason. `GET /healthz`
returns `200 ok` for liveness probes.
