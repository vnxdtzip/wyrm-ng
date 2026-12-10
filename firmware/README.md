# Agent firmware — ESP32-S3

Automatic identification, Wi-Fi configuration, auto-join, heartbeat, collection of
SSID/BSSID/local IP/uptime, and individual authentication. It also assigns itself a random
locally-administered MAC on boot and reports its own public (egress) IP to the backend — fetched
through its own connection, so the panel shows the real residential IP rather than the request's
origin. Contract with the backend: [`docs/DEVICE-API.md`](../docs/DEVICE-API.md).

It uses no external libraries: only the Arduino-ESP32 3.3.x core (ESP-IDF 5.5) and the cJSON that ships with the IDF.

## Build and flash

```powershell
$pio = "$env:USERPROFILE\.platformio\penv\Scripts\pio.exe"

# Development: HTTP allowed, backend URL editable in the portal
& $pio run -e esp32s3-dev -t upload
& $pio device monitor

# Production: HTTPS mandatory and URL fixed. Without the variables below, the build fails on purpose.
$env:RG_API_URL = "https://vps.example.com"
$env:RG_SETUP_AP_PASSWORD = "<WPA2 password of the setup AP, minimum 8 characters>"
$env:RG_ENROLL_KEY = "<same value as RG_DEVICE_ENROLL_KEY in the backend, minimum 32 characters>"
& $pio run -e esp32s3 -t upload
```

For production, also paste the VPS certificate's CA into `include/ca_cert.h`. Without it, the agent refuses HTTPS.

**Native USB port of the S3 (USB-Serial-JTAG, shows up as "USB Serial Device").** In the development
build, the log comes out over the same cable used for flashing (`ARDUINO_USB_CDC_ON_BOOT=1`). On Windows, esptool's normal
reset leaves the S3 in flashing mode (`waiting for download`) and the new firmware does not start. For
that reason, `scripts/usb_watchdog_reset.py` restarts the board via watchdog after each upload. If it still
stays stuck, press the RST button.

## Local configuration (bench / factory)

To set the SSID, password, and VPS URL/IP without going through the portal, copy the template and edit it:

```powershell
copy include\local_config.example.h include\local_config.h
```

`local_config.h` stays out of git (no password or key leaks). In it you define:

| Macro | Effect |
|---|---|
| `RG_LOCAL_API_URL` | VPS URL/IP (e.g., `http://192.168.0.50:8080`). In dev it accepts `http://`; in production it requires `https://` |
| `RG_LOCAL_WIFI_SSID` / `RG_LOCAL_WIFI_PASSWORD` | Fixed Wi-Fi network (connects without the portal; empty password = open network) |
| `RG_LOCAL_ENROLL_KEY` | Fleet key, equal to the backend's `RG_DEVICE_ENROLL_KEY`. Required in the development build (or use the `RG_ENROLL_KEY` variable) |
| `RG_RANDOMIZE_MAC` | `1` uses a random *locally-administered* MAC; `0` uses the factory MAC |
| `RG_TLS_INSECURE` | `1` (dev builds only) accepts any TLS certificate, so the agent reaches an HTTPS backend without pasting a CA. Never use in production |

Whatever is commented out reverts to the default behavior (portal for Wi-Fi, URL from `platformio.ini`).
The SSID and password defined here are applied in memory on each boot and are **not** written to NVS.

## Locally-administered MAC

With `RG_RANDOMIZE_MAC = 1`, the agent generates **once** a random MAC with the "locally administered" bit
set and the multicast bit cleared (so it does not imitate any manufacturer's OUI), stores that MAC in NVS, and
begins using it on all interfaces. Since it is persisted, the `device_uid` (derived from the MAC) stays stable
across restarts, so enrollment and heartbeat remain valid. The factory MAC is no longer exposed on the
network. Changing this setting later changes the `device_uid`, and the ESP32 appears in the panel as a different device; a
factory reset also generates a new MAC.

## Powering on a new ESP32

Nothing needs to be registered in the panel beforehand.

1. Power on the ESP32. On the first boot it opens the AP `RG-Setup-XXXXXX` (password defined in `RG_SETUP_AP_PASSWORD`).
2. Connect to the AP. The portal opens on its own (or go to `http://192.168.4.1`). Choose the Wi-Fi network and enter the password.
3. The device restarts, connects, and enrolls itself with the fleet key. It appears under **Devices**
   as `ONLINE` and can already serve traffic.

With Wi-Fi in `local_config.h`, not even the portal is needed: just power it on.

## BOOT button (GPIO0)

| Action | Effect |
|---|---|
| Hold for 3 s and release | Opens the configuration portal |
| Hold for 10 s | Factory reset (erases Wi-Fi, credential, and random MAC) and restarts |

## Behavior

| Situation | Reaction |
|---|---|
| No Wi-Fi configured | Opens the portal |
| Wi-Fi unavailable for 10 min | Opens the portal (closes after 10 min unused and tries again) |
| Fleet key refused (401) | Logs the error and retries every 2 min (needs firmware with the backend's key) |
| Credential still active in the panel (409), after a reset | Retries every 2 min; comes back when the admin clicks "Revoke credential" |
| Credential revoked or device removed (401 on the heartbeat) | Erases the credential and enrolls itself again |
| Blocked by the admin (403) | Retries every 5 min |
| Backend down | Exponential backoff from 5 s to 5 min, with jitter |
| Wi-Fi ok, but no heartbeat accepted for 30 min | Restarts |

## Structure

| File | Responsibility |
|---|---|
| `src/main.cpp` | State machine (BOOTING → SETUP_PORTAL / ENROLLING → RUNNING ↔ BLOCKED) |
| `src/device_identity.*` | `device_uid` from the STA MAC, chip, reset reason, `boot_id` |
| `src/mac_setup.*` | Random locally-administered MAC, persisted (optional) |
| `src/settings_store.*` | Persistence in NVS |
| `src/wifi_link.*` | STA connection with reconnection |
| `src/setup_portal.*` | AP + captive portal (wildcard DNS + form) |
| `src/api_client.*` | HTTPS with pinned CA: `enroll` and `heartbeat` |
| `src/telemetry.*` | Builds the heartbeat JSON |
| `include/app_config.h` | Build parameters and checks (HTTPS mandatory, AP password, fleet key) |
