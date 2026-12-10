#pragma once

#include <Arduino.h>

// Serial logging that is always on (independent of CORE_DEBUG_LEVEL).
// Never pass secrets (Wi-Fi password, fleet enrollment key, device secret) here.
#define RG_LOG(level, tag, fmt, ...) \
  Serial.printf("[%9lu] %c %-9s " fmt "\n", (unsigned long)millis(), level, tag, ##__VA_ARGS__)

#define RG_LOGI(tag, fmt, ...) RG_LOG('I', tag, fmt, ##__VA_ARGS__)
#define RG_LOGW(tag, fmt, ...) RG_LOG('W', tag, fmt, ##__VA_ARGS__)
#define RG_LOGE(tag, fmt, ...) RG_LOG('E', tag, fmt, ##__VA_ARGS__)
