#pragma once

#include <Arduino.h>

#include "app_config.h"

namespace rg {

// Active-low push button with two long-press actions:
//   held >= kButtonPortalHoldMs and released  -> PortalRequested
//   held >= kButtonFactoryResetHoldMs         -> FactoryReset (fires while still held)
class HoldButton {
 public:
  enum class Event : uint8_t { None, PortalRequested, FactoryReset };

  void begin(int pin) {
    pin_ = pin;
    pinMode(pin_, INPUT_PULLUP);
  }

  Event loop() {
    const bool down = digitalRead(pin_) == LOW;
    const uint32_t now = millis();

    if (down && !pressed_) {
      pressed_ = true;
      resetFired_ = false;
      pressedAtMs_ = now;
      return Event::None;
    }
    if (down && pressed_) {
      if (!resetFired_ && now - pressedAtMs_ >= cfg::kButtonFactoryResetHoldMs) {
        resetFired_ = true;
        return Event::FactoryReset;
      }
      return Event::None;
    }
    if (!down && pressed_) {
      pressed_ = false;
      if (!resetFired_ && now - pressedAtMs_ >= cfg::kButtonPortalHoldMs) return Event::PortalRequested;
    }
    return Event::None;
  }

 private:
  int pin_ = -1;
  bool pressed_ = false;
  bool resetFired_ = false;
  uint32_t pressedAtMs_ = 0;
};

}  // namespace rg
