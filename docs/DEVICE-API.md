# Agent API (ESP32 ↔ backend)

Prefix: `/api/v1/device`. All traffic is HTTPS in production. Request and response bodies in JSON (UTF-8).

The agent identifies itself with the `User-Agent: rg-agent/<firmware version>` header.

---

## POST /api/v1/device/enroll

Auto-enrollment: the ESP32 presents the **fleet key** baked into the firmware
(`RG_ENROLL_KEY` at build time, equal to `RG_DEVICE_ENROLL_KEY` in the backend) and then appears in the panel.
Nothing is registered beforehand. Limited to 10 requests/min per IP.

### Request

```json
{
  "enroll_key": "<fleet key, 32 to 256 characters>",
  "device_uid": "ESP32-A1B2C3D4E5F6",
  "mac": "A1:B2:C3:D4:E5:F6",
  "chip_model": "ESP32-S3",
  "chip_revision": 2,
  "firmware_version": "0.1.0"
}
```

### Responses

| Status | Body | Agent action |
|---|---|---|
| `201` | `{"device_uid":"ESP32-A1B2C3D4E5F6","device_secret":"<43 chars base64url>","heartbeat_interval":30}` | Writes the secret to NVS and starts the heartbeat |
| `401` / `422` | `{"error":"invalid_enroll_key"}` (wrong key, or auto-enrollment disabled: `RG_DEVICE_ENROLL_KEY` empty) | Logs the error and retries every 2 min. Only firmware with the correct key fixes it |
| `409` | `{"error":"device_already_enrolled"}` (the backend still has a valid credential for this `device_uid`) | Retries every 2 min. Comes back when the admin clicks "Revoke credential" |
| `403` | `{"error":"device_blocked"}` | Enters `BLOCKED` and retries every 5 min |
| `429` / `5xx` / network failure | — | Exponential backoff (5 s → 5 min, with jitter) |

The `device_secret` is returned **only once**. The backend stores only the SHA-256.

Backend rules for the `device_uid`:

| Situation | Result |
|---|---|
| Never seen | Creates the device (`CONNECTING`), already eligible for traffic after the first heartbeat |
| Credential revoked in the panel | Issues a new secret; name and settings are kept |
| Removed in the panel | Comes back as a new device (name, notes, and limits return to the default) |
| Credential still valid | `409`: no one who knows the `device_uid` can take over the identity of an ESP32 in use. The panel records the `ENROLL_CONFLICT` event (at most one every 15 min) |
| Blocked | `403` |

---

## POST /api/v1/device/heartbeat

### Headers

```text
Authorization: Bearer <device_secret>
X-Device-Uid: ESP32-A1B2C3D4E5F6
```

### Request

```json
{
  "seq": 42,
  "boot_id": "9f2c4e1a7b3d5f60a1b2c3d4e5f60718",
  "uptime_seconds": 1234,
  "firmware_version": "0.1.0",
  "reset_reason": "POWERON",
  "public_ip": "45.167.145.189",
  "wifi": {
    "ssid": "Casa_A",
    "bssid": "AA:BB:CC:DD:EE:FF",
    "channel": 6,
    "rssi": -55,
    "local_ip": "192.168.0.10",
    "gateway_ip": "192.168.0.1",
    "subnet_mask": "255.255.255.0"
  },
  "system": {
    "free_heap": 210000,
    "min_free_heap": 180000,
    "max_alloc_heap": 110000,
    "free_psram": 0,
    "cpu_freq_mhz": 240,
    "temperature_c": 41.5
  }
}
```

- `seq` returns to 1 on each boot. `boot_id` is random per boot. Together, they allow detecting restarts and repeated heartbeats.
- `uptime_seconds` uses a 64-bit counter (it does not reset at 49 days like `millis()`).
- The agent sends `public_ip`: its own egress IP, learned by querying an IP-echo service (`RG_EXTERNAL_IP_URL`, default `https://myip.wtf/text`) out through its link. The backend prefers it when it is a global address — so the panel shows the residential exit IP even when the device API is reached through a CDN such as Cloudflare — and otherwise falls back to the request's source IP (honoring only trusted reverse proxies). The approximate geolocation is derived from whichever IP is used.

### Responses

| Status | Body | Agent action |
|---|---|---|
| `200` | `{"status":"ONLINE","heartbeat_interval":30,"server_time":"2026-12-09T20:00:00Z","public_ip":"203.0.113.7"}` | Schedules the next heartbeat (interval clamped to 10–600 s) |
| `200` | `{"status":"MAINTENANCE", ...}` | Continues the heartbeat; the device does not receive traffic |
| `401` | `{"error":"invalid_device_credentials"}` | Erases the secret and enrolls itself again (credential revoked or device removed) |
| `403` | `{"error":"device_blocked"}` | Enters `BLOCKED` and retries every 5 min |
| `429` / `5xx` / network failure | — | Exponential backoff |

The agent restarts if it spends 30 min with Wi-Fi connected and no accepted heartbeat (logical watchdog).
