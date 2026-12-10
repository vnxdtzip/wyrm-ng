#include "settings_store.h"

#include <Preferences.h>

#include "app_config.h"
#include "app_log.h"

namespace rg {

namespace {

constexpr const char *kNamespace = "rg";
constexpr const char *kTag = "settings";

// NVS keys are limited to 15 characters.
constexpr const char *kKeyWifiSsid = "wifi_ssid";
constexpr const char *kKeyWifiPass = "wifi_pass";
constexpr const char *kKeyApiUrl = "api_url";
constexpr const char *kKeyDeviceSecret = "dev_secret";
constexpr const char *kKeyHbInterval = "hb_interval";
constexpr const char *kKeyLocalMac = "local_mac";
// Left by firmware that used provisioning tokens and installations; erased on boot.
constexpr const char *kLegacyKeys[] = {"enroll_tok", "site_id"};

Preferences g_prefs;

// Preferences::getString() logs an error for a missing key; missing keys are
// normal here (fresh device, optional settings), so check first.
String readString(const char *key, const char *fallback) {
  return g_prefs.isKey(key) ? g_prefs.getString(key, fallback) : String(fallback);
}

}  // namespace

bool SettingsStore::begin() {
  if (!g_prefs.begin(kNamespace, /*readOnly=*/false)) {
    RG_LOGE(kTag, "failed to open NVS namespace");
    return false;
  }
  for (const char *key : kLegacyKeys) {
    if (g_prefs.isKey(key)) g_prefs.remove(key);
  }
  load();
  return true;
}

void SettingsStore::load() {
  settings_.wifiSsid = readString(kKeyWifiSsid, "");
  settings_.wifiPassword = readString(kKeyWifiPass, "");
  settings_.deviceSecret = readString(kKeyDeviceSecret, "");
  settings_.heartbeatIntervalS = g_prefs.getUInt(kKeyHbInterval, cfg::kHeartbeatIntervalDefaultS);

#if RG_ALLOW_URL_OVERRIDE
  settings_.apiUrl = readString(kKeyApiUrl, RG_EFFECTIVE_API_URL);
#else
  // Production: the backend URL is fixed at build time and never read from NVS.
  settings_.apiUrl = RG_EFFECTIVE_API_URL;
#endif
}

void SettingsStore::putString(const char *key, const String &value) {
  if (value.length() == 0) {
    g_prefs.remove(key);
  } else {
    g_prefs.putString(key, value);
  }
}

void SettingsStore::saveWifi(const String &ssid, const String &password) {
  putString(kKeyWifiSsid, ssid);
  putString(kKeyWifiPass, password);
  settings_.wifiSsid = ssid;
  settings_.wifiPassword = password;
}

void SettingsStore::saveApiUrl(const String &url) {
#if RG_ALLOW_URL_OVERRIDE
  putString(kKeyApiUrl, url);
  settings_.apiUrl = url.length() ? url : String(RG_EFFECTIVE_API_URL);
#else
  (void)url;
#endif
}

void SettingsStore::saveCredentials(const String &deviceSecret, uint32_t heartbeatIntervalS) {
  putString(kKeyDeviceSecret, deviceSecret);
  settings_.deviceSecret = deviceSecret;
  saveHeartbeatInterval(heartbeatIntervalS);
}

void SettingsStore::clearCredentials() {
  putString(kKeyDeviceSecret, "");
  settings_.deviceSecret = "";
}

void SettingsStore::saveHeartbeatInterval(uint32_t seconds) {
  if (seconds == settings_.heartbeatIntervalS) return;  // avoid needless flash writes
  g_prefs.putUInt(kKeyHbInterval, seconds);
  settings_.heartbeatIntervalS = seconds;
}

bool SettingsStore::loadLocalMac(uint8_t out[6]) {
  if (!g_prefs.isKey(kKeyLocalMac) || g_prefs.getBytesLength(kKeyLocalMac) != 6) return false;
  return g_prefs.getBytes(kKeyLocalMac, out, 6) == 6;
}

void SettingsStore::saveLocalMac(const uint8_t in[6]) {
  g_prefs.putBytes(kKeyLocalMac, in, 6);
}

void SettingsStore::applyRuntimeWifi(const String &ssid, const String &password) {
  if (ssid.isEmpty()) return;
  settings_.wifiSsid = ssid;
  settings_.wifiPassword = password;
  RG_LOGI(kTag, "using Wi-Fi \"%s\" from local_config.h", ssid.c_str());
}

void SettingsStore::factoryReset() {
  g_prefs.clear();
  load();
  RG_LOGW(kTag, "factory reset: all settings erased");
}

}  // namespace rg
