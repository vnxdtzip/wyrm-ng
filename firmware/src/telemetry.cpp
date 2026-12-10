#include "telemetry.h"

#include <WiFi.h>
#include <cJSON.h>
#include <math.h>

#include "app_config.h"
#include "device_identity.h"

namespace rg {

String buildHeartbeatPayload(uint32_t seq, const String &egressIp) {
  const DeviceIdentity &id = identity();
  cJSON *root = cJSON_CreateObject();

  cJSON_AddNumberToObject(root, "seq", seq);
  cJSON_AddStringToObject(root, "boot_id", id.bootId.c_str());
  // double holds integers exactly up to 2^53 s, far beyond any real uptime.
  cJSON_AddNumberToObject(root, "uptime_seconds", static_cast<double>(uptimeSeconds()));
  cJSON_AddStringToObject(root, "firmware_version", RG_FIRMWARE_VERSION);
  cJSON_AddStringToObject(root, "reset_reason", id.resetReason.c_str());

  // Public/egress IP the device learned by querying an IP-echo service through
  // its own link (see main.cpp). Omitted when unknown, so the backend falls
  // back to the request source address.
  if (egressIp.length()) {
    cJSON_AddStringToObject(root, "public_ip", egressIp.c_str());
  }

  cJSON *wifi = cJSON_AddObjectToObject(root, "wifi");
  cJSON_AddStringToObject(wifi, "ssid", WiFi.SSID().c_str());
  cJSON_AddStringToObject(wifi, "bssid", WiFi.BSSIDstr().c_str());
  cJSON_AddNumberToObject(wifi, "channel", WiFi.channel());
  cJSON_AddNumberToObject(wifi, "rssi", WiFi.RSSI());
  cJSON_AddStringToObject(wifi, "local_ip", WiFi.localIP().toString().c_str());
  cJSON_AddStringToObject(wifi, "gateway_ip", WiFi.gatewayIP().toString().c_str());
  cJSON_AddStringToObject(wifi, "subnet_mask", WiFi.subnetMask().toString().c_str());

  cJSON *system = cJSON_AddObjectToObject(root, "system");
  cJSON_AddNumberToObject(system, "free_heap", ESP.getFreeHeap());
  cJSON_AddNumberToObject(system, "min_free_heap", ESP.getMinFreeHeap());
  cJSON_AddNumberToObject(system, "max_alloc_heap", ESP.getMaxAllocHeap());
  cJSON_AddNumberToObject(system, "free_psram", ESP.getFreePsram());
  cJSON_AddNumberToObject(system, "cpu_freq_mhz", getCpuFrequencyMhz());
  const float temperature = temperatureRead();
  if (!isnan(temperature)) {
    cJSON_AddNumberToObject(system, "temperature_c", roundf(temperature * 10.0f) / 10.0f);
  }

  char *raw = cJSON_PrintUnformatted(root);
  String out = raw ? String(raw) : String("{}");
  cJSON_free(raw);
  cJSON_Delete(root);
  return out;
}

}  // namespace rg
