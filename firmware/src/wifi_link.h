#pragma once

#include <Arduino.h>

namespace rg {

// Station-mode Wi-Fi connection with automatic reconnection.
class WifiLink {
 public:
  void begin(const String &ssid, const String &password, const String &hostname);
  void loop();

  bool connected() const { return connected_; }
  bool everConnected() const { return everConnected_; }
  // How long the link has been down (0 while connected).
  uint32_t downForMs() const;

 private:
  void reconnect();

  String ssid_;
  String password_;
  bool started_ = false;
  bool connected_ = false;
  bool everConnected_ = false;
  uint32_t downSinceMs_ = 0;
  uint32_t lastReconnectMs_ = 0;
};

}  // namespace rg
