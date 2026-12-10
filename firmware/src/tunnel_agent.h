#pragma once

#include <Arduino.h>

namespace rg {

class SettingsStore;

// TunnelAgent keeps an outbound TLS tunnel to the gateway and carries proxied
// TCP streams over it (docs/TUNNEL.md). It runs in its own FreeRTOS task so it
// does not interfere with the heartbeat/portal loop. The task connects only
// when the agent is allowed (device Running), Wi-Fi is up and the device is
// enrolled; otherwise it idles and keeps the tunnel closed.
class TunnelAgent {
 public:
  // Starts the background task. Call once, after the settings store is open.
  void begin(SettingsStore *store);

  // Enables or disables tunnelling. The main loop allows it in the Running
  // state and disallows it in the portal or Blocked states.
  void setAllowed(bool allowed) { allowed_ = allowed; }

 private:
  static void taskTrampoline(void *arg);
  void run();
  void sleepBackoff(uint32_t &backoff);

  SettingsStore *store_ = nullptr;
  volatile bool allowed_ = false;
};

}  // namespace rg
