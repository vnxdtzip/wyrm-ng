#include "wifi_link.h"

#include <WiFi.h>

#include "app_config.h"
#include "app_log.h"

namespace rg {

namespace {
constexpr const char *kTag = "wifi";
}

void WifiLink::begin(const String &ssid, const String &password, const String &hostname) {
  ssid_ = ssid;
  password_ = password;

  WiFi.persistent(false);  // credentials live in our own NVS namespace
  WiFi.mode(WIFI_STA);
  WiFi.setHostname(hostname.c_str());
  WiFi.setAutoReconnect(true);
  WiFi.setSleep(false);  // lower latency; the agent is mains powered

  RG_LOGI(kTag, "connecting to \"%s\"", ssid_.c_str());
  WiFi.begin(ssid_.c_str(), password_.c_str());

  started_ = true;
  connected_ = false;
  downSinceMs_ = millis();
  lastReconnectMs_ = millis();
}

void WifiLink::loop() {
  if (!started_) return;

  const bool nowConnected = WiFi.status() == WL_CONNECTED;
  const uint32_t now = millis();

  if (nowConnected && !connected_) {
    connected_ = true;
    everConnected_ = true;
    RG_LOGI(kTag, "connected: ip=%s bssid=%s ch=%ld rssi=%d", WiFi.localIP().toString().c_str(),
            WiFi.BSSIDstr().c_str(), (long)WiFi.channel(), WiFi.RSSI());
  } else if (!nowConnected && connected_) {
    connected_ = false;
    downSinceMs_ = now;
    lastReconnectMs_ = now;
    RG_LOGW(kTag, "disconnected");
  }

  // Auto-reconnect usually handles drops; force a fresh attempt if it gets stuck.
  if (!connected_ && now - lastReconnectMs_ >= cfg::kWifiForceReconnectMs) {
    reconnect();
  }
}

void WifiLink::reconnect() {
  RG_LOGW(kTag, "link down for %lus, forcing reconnect", (unsigned long)(downForMs() / 1000));
  lastReconnectMs_ = millis();
  WiFi.disconnect(false, false);
  WiFi.begin(ssid_.c_str(), password_.c_str());
}

uint32_t WifiLink::downForMs() const { return connected_ ? 0 : millis() - downSinceMs_; }

}  // namespace rg
