#pragma once

#include <Arduino.h>
#include <DNSServer.h>
#include <WebServer.h>

#include "settings_store.h"

namespace rg {

// Captive portal used by the installer to configure Wi-Fi. Nothing else is needed:
// the device enrolls on its own with the fleet key compiled into the firmware.
//
// Opens a WPA2 access point "RG-Setup-XXXXXX" (password from RG_SETUP_AP_PASSWORD),
// answers every DNS query with its own address and serves a single form.
// Closes after cfg::kPortalTimeoutMs without activity; the caller then restarts.
class SetupPortal {
 public:
  explicit SetupPortal(SettingsStore &store) : store_(store) {}

  void start(const String &reason);
  void loop();

  bool active() const { return active_; }
  // True once settings were saved or the portal timed out: the caller must restart.
  bool restartRequested() const;

 private:
  void handleRoot();
  void handleSave();
  void handleScan();
  void redirectToRoot();
  void touch() { lastActivityMs_ = millis(); }

  void scanNetworks();
  void sendPage(int status, const String &notice, bool isError);
  void sendDone();

  SettingsStore &store_;
  WebServer server_{80};
  DNSServer dns_;
  String reason_;
  String scanOptions_;
  bool active_ = false;
  uint32_t lastActivityMs_ = 0;
  uint32_t restartAtMs_ = 0;
};

}  // namespace rg
