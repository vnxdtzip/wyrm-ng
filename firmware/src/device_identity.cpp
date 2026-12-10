#include "device_identity.h"

#include <esp_mac.h>
#include <esp_random.h>
#include <esp_system.h>
#include <esp_timer.h>

namespace rg {

namespace {

DeviceIdentity g_identity;

const char *resetReasonName(esp_reset_reason_t reason) {
  switch (reason) {
    case ESP_RST_POWERON: return "POWERON";
    case ESP_RST_EXT: return "EXTERNAL";
    case ESP_RST_SW: return "SOFTWARE";
    case ESP_RST_PANIC: return "PANIC";
    case ESP_RST_INT_WDT: return "INT_WDT";
    case ESP_RST_TASK_WDT: return "TASK_WDT";
    case ESP_RST_WDT: return "WDT";
    case ESP_RST_DEEPSLEEP: return "DEEPSLEEP";
    case ESP_RST_BROWNOUT: return "BROWNOUT";
    case ESP_RST_SDIO: return "SDIO";
    case ESP_RST_USB: return "USB";
    case ESP_RST_JTAG: return "JTAG";
    case ESP_RST_EFUSE: return "EFUSE";
    case ESP_RST_PWR_GLITCH: return "PWR_GLITCH";
    case ESP_RST_CPU_LOCKUP: return "CPU_LOCKUP";
    default: return "UNKNOWN";
  }
}

String hexBytes(const uint8_t *bytes, size_t len, const char *separator) {
  String out;
  out.reserve(len * 3);
  char buf[3];
  for (size_t i = 0; i < len; ++i) {
    if (i > 0 && separator) out += separator;
    snprintf(buf, sizeof(buf), "%02X", bytes[i]);
    out += buf;
  }
  return out;
}

}  // namespace

void initIdentity() {
  uint8_t mac[6] = {};
  esp_read_mac(mac, ESP_MAC_WIFI_STA);

  g_identity.mac = hexBytes(mac, sizeof(mac), ":");
  g_identity.uid = "ESP32-" + hexBytes(mac, sizeof(mac), nullptr);
  g_identity.shortId = hexBytes(mac + 3, 3, nullptr);
  g_identity.chipModel = ESP.getChipModel();
  g_identity.chipRevision = ESP.getChipRevision();
  g_identity.resetReason = resetReasonName(esp_reset_reason());

  uint8_t boot[16];
  esp_fill_random(boot, sizeof(boot));
  g_identity.bootId = hexBytes(boot, sizeof(boot), nullptr);
  g_identity.bootId.toLowerCase();
}

const DeviceIdentity &identity() { return g_identity; }

uint64_t uptimeSeconds() { return static_cast<uint64_t>(esp_timer_get_time() / 1000000LL); }

}  // namespace rg
