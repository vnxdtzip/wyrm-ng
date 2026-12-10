#pragma once

#include <Arduino.h>

namespace rg {

// Persistent agent settings, stored in NVS (namespace "rg").
// With Flash Encryption enabled (Phase 6) the NVS partition is encrypted at rest.
struct Settings {
  String wifiSsid;
  String wifiPassword;
  String apiUrl;        // backend base URL, e.g. https://vps.example.com
  String deviceSecret;  // individual credential issued by the backend on enroll
  uint32_t heartbeatIntervalS = 0;

  bool hasWifi() const { return wifiSsid.length() > 0; }
  bool isEnrolled() const { return deviceSecret.length() > 0; }
};

class SettingsStore {
 public:
  // Opens NVS and loads all values into memory.
  bool begin();

  const Settings &get() const { return settings_; }

  void saveWifi(const String &ssid, const String &password);
  void saveApiUrl(const String &url);
  void saveCredentials(const String &deviceSecret, uint32_t heartbeatIntervalS);
  void clearCredentials();
  void saveHeartbeatInterval(uint32_t seconds);

  // Persistent locally-administered MAC (see mac_setup.*). Returns false when
  // none is stored yet. Stored/read as 6 raw bytes.
  bool loadLocalMac(uint8_t out[6]);
  void saveLocalMac(const uint8_t in[6]);

  // In-memory override from local_config.h (not written to NVS), so a bench
  // device connects without the setup portal.
  void applyRuntimeWifi(const String &ssid, const String &password);

  // Erases everything (Wi-Fi, credential, local MAC) from NVS.
  void factoryReset();

 private:
  void load();
  void putString(const char *key, const String &value);

  Settings settings_;
};

}  // namespace rg
