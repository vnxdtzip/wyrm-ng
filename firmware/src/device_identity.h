#pragma once

#include <Arduino.h>

namespace rg {

struct DeviceIdentity {
  String uid;          // "ESP32-A1B2C3D4E5F6" (Wi-Fi STA MAC, uppercase hex)
  String mac;          // "A1:B2:C3:D4:E5:F6"
  String shortId;      // "D4E5F6" (last 3 MAC bytes, used in the setup AP name)
  String chipModel;    // "ESP32-S3"
  uint16_t chipRevision = 0;
  String bootId;       // 128-bit random hex, new on every boot
  String resetReason;  // "POWERON", "PANIC", "BROWNOUT", ...
};

// Reads MAC, chip info and reset reason. Call once, early in setup().
void initIdentity();

const DeviceIdentity &identity();

// Seconds since boot, from the 64-bit esp_timer (does not wrap like millis()).
uint64_t uptimeSeconds();

}  // namespace rg
