// ---------------------------------------------------------------------------
// LOCAL / BENCH CONFIGURATION — TEMPLATE
//
// Copy this file to local_config.h (same folder) and fill in the values.
// local_config.h is gitignored, so your Wi-Fi password and fleet key stay off git.
//
//   copy include\local_config.example.h include\local_config.h   (Windows)
//
// Anything you leave commented falls back to the setup portal (Wi-Fi) or to the
// platformio.ini build flags (API URL, enrollment key from RG_ENROLL_KEY).
// ---------------------------------------------------------------------------
#pragma once

// --- Backend (VPS) -----------------------------------------------------------
// URL where the backend answers the device API (see docs/DEVICE-API.md).
// In a dev build (esp32s3-dev) http:// is allowed; production requires https://.
//   #define RG_LOCAL_API_URL "http://192.168.0.50:8080"
//   #define RG_LOCAL_API_URL "https://vps.example.com"

// --- Wi-Fi -------------------------------------------------------------------
// Pre-provision the Wi-Fi network so the device connects without the portal.
// Leave the password out (or empty) for an open network.
//   #define RG_LOCAL_WIFI_SSID     "MyNetwork"
//   #define RG_LOCAL_WIFI_PASSWORD "wifi-password"

// --- Fleet enrollment key ---------------------------------------------------
// Same value as RG_DEVICE_ENROLL_KEY in backend/.env (at least 32 characters).
// With it the device enrolls on its own and shows up in the panel: no token,
// no pre-registration. Required unless the RG_ENROLL_KEY env var is set.
//   #define RG_LOCAL_ENROLL_KEY "paste-backend-key-here"

// --- MAC address -------------------------------------------------------------
// 1 = use a locally-administered random MAC (generated once, kept in NVS).
// 0 = use the factory MAC.
#define RG_RANDOMIZE_MAC 1
