#pragma once

#include <Arduino.h>

namespace rg {

// Builds the heartbeat JSON body described in docs/DEVICE-API.md.
// `seq` restarts at 1 on every boot. `egressIp`, when non-empty, is the device's
// own public IP (learned via an IP-echo service) and is sent so the panel shows
// the real exit IP even when the backend is reached through a CDN.
String buildHeartbeatPayload(uint32_t seq, const String &egressIp);

}  // namespace rg
