#pragma once

#include <stdint.h>

// ---------------------------------------------------------------------------
// Optional local overrides for bench / factory bring-up.
// include/local_config.h is gitignored: put your SSID, Wi-Fi password and VPS
// URL there (copy include/local_config.example.h). It is read at compile time.
// ---------------------------------------------------------------------------
#if defined(__has_include)
#  if __has_include("local_config.h")
#    include "local_config.h"
#  endif
#endif

// ---------------------------------------------------------------------------
// Build-time configuration. Values come from platformio.ini (build_flags) and,
// when present, from local_config.h above.
// ---------------------------------------------------------------------------

#ifndef RG_FIRMWARE_VERSION
#define RG_FIRMWARE_VERSION "0.0.0-dev"
#endif

// Backend base URL. Precedence: local_config.h > build flag (env var in prod).
#ifdef RG_LOCAL_API_URL
#define RG_EFFECTIVE_API_URL RG_LOCAL_API_URL
#elif defined(RG_DEFAULT_API_URL)
#define RG_EFFECTIVE_API_URL RG_DEFAULT_API_URL
#else
#error "No backend URL: set the RG_API_URL environment variable or RG_LOCAL_API_URL in local_config.h"
#endif

#ifndef RG_SETUP_AP_PASSWORD
#define RG_SETUP_AP_PASSWORD ""
#endif

// Fleet enrollment key: lets the device enroll on its own the first time it
// boots (no token, no pre-registration). Same value as RG_DEVICE_ENROLL_KEY in
// the backend. Precedence: local_config.h > build flag (env var).
#ifdef RG_LOCAL_ENROLL_KEY
#define RG_EFFECTIVE_ENROLL_KEY RG_LOCAL_ENROLL_KEY
#elif defined(RG_DEFAULT_ENROLL_KEY)
#define RG_EFFECTIVE_ENROLL_KEY RG_DEFAULT_ENROLL_KEY
#else
#define RG_EFFECTIVE_ENROLL_KEY ""
#endif

// Development only: allow http:// backend URLs.
#ifndef RG_ALLOW_PLAINTEXT_HTTP
#define RG_ALLOW_PLAINTEXT_HTTP 0
#endif

// Gateway tunnel (Phase 5). The agent dials the gateway over TLS to carry
// proxied traffic. By default the gateway host is derived from the backend URL
// host; override it (e.g. a bench PC or a separate proxy domain) here or via
// RG_LOCAL_GATEWAY_HOST in local_config.h.
#ifdef RG_LOCAL_GATEWAY_HOST
#define RG_EFFECTIVE_GATEWAY_HOST RG_LOCAL_GATEWAY_HOST
#elif defined(RG_DEFAULT_GATEWAY_HOST)
#define RG_EFFECTIVE_GATEWAY_HOST RG_DEFAULT_GATEWAY_HOST
#else
#define RG_EFFECTIVE_GATEWAY_HOST ""
#endif

#ifndef RG_GATEWAY_TUNNEL_PORT
#define RG_GATEWAY_TUNNEL_PORT 7443
#endif

// Development only: allow changing the backend URL from the setup portal.
// Disabled in production so nobody within reach of the setup AP can point
// the agent at another server and capture its device secret.
#ifndef RG_ALLOW_URL_OVERRIDE
#define RG_ALLOW_URL_OVERRIDE 0
#endif

// Development only: skip TLS certificate validation. Never enable in production.
#ifndef RG_TLS_INSECURE
#define RG_TLS_INSECURE 0
#endif

// Service the agent queries to learn its own public (egress) IP, by making a
// request OUT through its residential link. This is the IP shown in the panel,
// and it stays correct even when the device API is reached through a CDN such
// as Cloudflare (where the request source would otherwise be the CDN edge).
#ifndef RG_EXTERNAL_IP_URL
#define RG_EXTERNAL_IP_URL "https://myip.wtf/text"
#endif

// Use a locally-administered random MAC (generated once, persisted in NVS)
// instead of the factory MAC. The random MAC sets the IEEE "locally administered"
// bit and clears the multicast bit, so it does not impersonate any vendor.
// device_uid follows the active MAC, so keep this setting stable once a device
// is enrolled (changing it forces re-enrollment).
#ifndef RG_RANDOMIZE_MAC
#define RG_RANDOMIZE_MAC 0
#endif

// If an SSID is pre-provisioned but no password is given, assume an open network.
#if defined(RG_LOCAL_WIFI_SSID) && !defined(RG_LOCAL_WIFI_PASSWORD)
#define RG_LOCAL_WIFI_PASSWORD ""
#endif

namespace rg::cfg {

constexpr bool startsWith(const char *s, const char *prefix) {
  while (*prefix) {
    if (*s++ != *prefix++) return false;
  }
  return true;
}

constexpr unsigned constLength(const char *s) {
  unsigned n = 0;
  while (s[n]) ++n;
  return n;
}

static_assert(constLength(RG_EFFECTIVE_API_URL) > 0,
              "Backend URL is empty: set RG_API_URL (env) or RG_LOCAL_API_URL (local_config.h)");
static_assert(RG_ALLOW_PLAINTEXT_HTTP || startsWith(RG_EFFECTIVE_API_URL, "https://"),
              "Production builds require an https:// backend URL");
static_assert(constLength(RG_SETUP_AP_PASSWORD) >= 8 && constLength(RG_SETUP_AP_PASSWORD) <= 63,
              "RG_SETUP_AP_PASSWORD must have 8..63 characters (WPA2)");
static_assert(constLength(RG_EFFECTIVE_ENROLL_KEY) >= 32 && constLength(RG_EFFECTIVE_ENROLL_KEY) <= 256,
              "Fleet enrollment key missing or too short (32..256 chars): set RG_ENROLL_KEY (env) or "
              "RG_LOCAL_ENROLL_KEY in local_config.h, with the backend's RG_DEVICE_ENROLL_KEY value");

// Heartbeat interval bounds (seconds). The server suggests the value; we clamp it.
constexpr uint32_t kHeartbeatIntervalDefaultS = 30;
constexpr uint32_t kHeartbeatIntervalMinS = 10;
constexpr uint32_t kHeartbeatIntervalMaxS = 600;

constexpr uint32_t kHttpTimeoutMs = 10000;

// How long a learned public (egress) IP is cached before the agent re-queries
// RG_EXTERNAL_IP_URL. Residential IPs change rarely; this bounds the lookups.
constexpr uint32_t kEgressIpTtlMs = 10UL * 60 * 1000;

// Retry policy for enrollment and heartbeat failures.
constexpr uint32_t kBackoffMinMs = 5000;
constexpr uint32_t kBackoffMaxMs = 5UL * 60 * 1000;
constexpr uint32_t kBlockedRetryMs = 5UL * 60 * 1000;
// Enrollment refused for a reason only the panel or the build can fix (wrong
// fleet key, or the backend still holds this device's previous credential).
constexpr uint32_t kEnrollRefusedRetryMs = 2UL * 60 * 1000;

// Open the setup portal after Wi-Fi has been unreachable for this long.
constexpr uint32_t kWifiPortalFallbackMs = 10UL * 60 * 1000;
// Force a reconnect if the link stays down for this long (auto-reconnect stuck).
constexpr uint32_t kWifiForceReconnectMs = 60UL * 1000;
// The setup portal closes (and the device restarts) after this long.
constexpr uint32_t kPortalTimeoutMs = 10UL * 60 * 1000;
// Logical watchdog: restart if Wi-Fi is up but no heartbeat was accepted for this long.
constexpr uint32_t kNoContactRebootMs = 30UL * 60 * 1000;

// --- Tunnel agent (gateway proxy edge, Phase 5) ---
constexpr uint16_t kTunnelPort = RG_GATEWAY_TUNNEL_PORT;
constexpr uint8_t kMaxTunnelStreams = 8;         // concurrent proxied connections
constexpr uint32_t kTunnelConnectTimeoutMs = 10000; // TLS connect to the gateway
constexpr uint32_t kDestConnectTimeoutMs = 5000;    // connect out to the destination
constexpr uint32_t kTunnelIdleTimeoutMs = 75000;    // no frames for this long -> reconnect
constexpr uint32_t kTunnelBackoffMinMs = 3000;
constexpr uint32_t kTunnelBackoffMaxMs = 60000;
constexpr uint32_t kTunnelChunkBytes = 1024;        // per-read copy size (download)

// BOOT button (GPIO0 on ESP32-S3-DevKitC-1), active low.
constexpr int kButtonPin = 0;
constexpr uint32_t kButtonPortalHoldMs = 3000;
constexpr uint32_t kButtonFactoryResetHoldMs = 10000;

}  // namespace rg::cfg
