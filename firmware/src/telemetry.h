#pragma once

#include <Arduino.h>

namespace rg {

// Builds the heartbeat JSON body described in docs/DEVICE-API.md.
// `seq` restarts at 1 on every boot.
String buildHeartbeatPayload(uint32_t seq);

}  // namespace rg
