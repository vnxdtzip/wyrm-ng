#include "mac_setup.h"

#include "app_config.h"

#if RG_RANDOMIZE_MAC

#include <esp_mac.h>
#include <esp_random.h>

#include "app_log.h"
#include "settings_store.h"

namespace rg {

namespace {

constexpr const char *kTag = "mac";

// A locally-administered unicast MAC has bit 1 of the first octet set (0x02)
// and bit 0 (multicast) clear. This marks the address as not vendor-assigned,
// so it does not claim any manufacturer's IEEE OUI.
bool isLocallyAdministeredUnicast(const uint8_t mac[6]) {
  return (mac[0] & 0x02) != 0 && (mac[0] & 0x01) == 0;
}

}  // namespace

void applyLocalMac(SettingsStore &store) {
  uint8_t mac[6] = {};
  bool stored = store.loadLocalMac(mac) && isLocallyAdministeredUnicast(mac);

  if (!stored) {
    esp_fill_random(mac, sizeof(mac));
    mac[0] = static_cast<uint8_t>((mac[0] & 0xFE) | 0x02);  // locally administered, unicast
    store.saveLocalMac(mac);
  }

  const esp_err_t err = esp_base_mac_addr_set(mac);
  if (err != ESP_OK) {
    RG_LOGE(kTag, "esp_base_mac_addr_set failed (%d); keeping factory MAC", static_cast<int>(err));
    return;
  }
  RG_LOGI(kTag, "using %s locally-administered MAC %02X:%02X:%02X:%02X:%02X:%02X",
          stored ? "stored" : "new", mac[0], mac[1], mac[2], mac[3], mac[4], mac[5]);
}

}  // namespace rg

#else  // RG_RANDOMIZE_MAC == 0

namespace rg {
class SettingsStore;
void applyLocalMac(SettingsStore &) {}
}  // namespace rg

#endif
