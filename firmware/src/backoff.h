#pragma once

#include <Arduino.h>
#include <esp_random.h>

#include "app_config.h"

namespace rg {

// Exponential backoff with ±25% jitter, so a fleet of agents that lost the
// backend at the same moment does not reconnect in lockstep.
class Backoff {
 public:
  uint32_t next() {
    base_ = base_ == 0 ? cfg::kBackoffMinMs : min(base_ * 2, cfg::kBackoffMaxMs);
    const uint32_t spread = base_ / 2;  // jitter window: [0.75, 1.25) * base
    return base_ - spread / 2 + esp_random() % spread;
  }

  void reset() { base_ = 0; }

 private:
  uint32_t base_ = 0;
};

}  // namespace rg
