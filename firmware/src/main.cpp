// Wyrm-ng — ESP32-S3 agent (Phase 1)
//
// Boot -> Wi-Fi -> enroll (fleet key -> individual device secret) -> heartbeat loop.
// The device enrolls on its own and shows up in the panel; nothing is
// registered beforehand. The setup portal (Wi-Fi only) opens on first boot
// without Wi-Fi, on a 3 s BOOT-button press, or after prolonged Wi-Fi failure.
// See docs/DEVICE-API.md for the backend contract.

#include <Arduino.h>

#include "api_client.h"
#include "app_config.h"
#include "app_log.h"
#include "backoff.h"
#include "device_identity.h"
#include "hold_button.h"
#include "mac_setup.h"
#include "settings_store.h"
#include "setup_portal.h"
#include "telemetry.h"
#include "tunnel_agent.h"
#include "wifi_link.h"

using namespace rg;

namespace {

constexpr const char *kTag = "agent";

enum class State : uint8_t { Booting, SetupPortal, Enrolling, Running, Blocked };

SettingsStore g_store;
WifiLink g_wifi;
SetupPortal g_portal(g_store);
ApiClient g_api;
HoldButton g_button;
Backoff g_backoff;
TunnelAgent g_tunnel;

State g_state = State::Booting;
uint32_t g_nextActionMs = 0;
uint32_t g_lastContactMs = 0;
uint32_t g_heartbeatSeq = 0;
String g_serverStatus;
String g_egressIp;
uint32_t g_egressFetchedMs = 0;

const char *stateName(State state) {
  switch (state) {
    case State::Booting: return "BOOTING";
    case State::SetupPortal: return "SETUP_PORTAL";
    case State::Enrolling: return "ENROLLING";
    case State::Running: return "RUNNING";
    case State::Blocked: return "BLOCKED";
  }
  return "?";
}

void setState(State next) {
  if (g_state == next) return;
  RG_LOGI(kTag, "state %s -> %s", stateName(g_state), stateName(next));
  g_state = next;
  // Carry proxy traffic only while running normally; never in the portal or
  // when blocked. The gateway additionally refuses non-ONLINE devices.
  g_tunnel.setAllowed(next == State::Running);
}

void scheduleIn(uint32_t ms) { g_nextActionMs = millis() + ms; }
bool actionDue() { return static_cast<int32_t>(millis() - g_nextActionMs) >= 0; }

uint32_t clampInterval(uint32_t seconds) {
  if (seconds == 0) return cfg::kHeartbeatIntervalDefaultS;
  return constrain(seconds, cfg::kHeartbeatIntervalMinS, cfg::kHeartbeatIntervalMaxS);
}

void enterPortal(const String &reason) {
  setState(State::SetupPortal);
  g_portal.start(reason);
}

void retryLater(const char *what, ApiResult result) {
  const uint32_t delayMs = g_backoff.next();
  RG_LOGW(kTag, "%s failed (%s); retrying in %lus", what, toString(result), (unsigned long)(delayMs / 1000));
  scheduleIn(delayMs);
}

void enterBlocked() {
  if (g_state != State::Blocked) RG_LOGW(kTag, "device is BLOCKED by an administrator");
  setState(State::Blocked);
  scheduleIn(cfg::kBlockedRetryMs);
}

void doEnroll() {
  const Settings &s = g_store.get();
  RG_LOGI(kTag, "enrolling with backend %s", s.apiUrl.c_str());
  EnrollResponse response;
  const ApiResult result = g_api.enroll(s.apiUrl, EnrollRequest{RG_EFFECTIVE_ENROLL_KEY}, response);

  switch (result) {
    case ApiResult::Ok:
      g_store.saveCredentials(response.deviceSecret, clampInterval(response.heartbeatIntervalS));
      g_backoff.reset();
      g_lastContactMs = millis();
      RG_LOGI(kTag, "enrolled: the device is now listed in the panel");
      setState(State::Running);
      scheduleIn(0);
      break;
    case ApiResult::InvalidEnrollKey:
      // Only a firmware built with the backend's key fixes this; keep trying slowly.
      g_lastContactMs = millis();  // backend is reachable: do not trip the logical watchdog
      RG_LOGE(kTag, "enrollment refused: fleet key does not match RG_DEVICE_ENROLL_KEY on the backend");
      scheduleIn(cfg::kEnrollRefusedRetryMs);
      break;
    case ApiResult::AlreadyEnrolled:
      // Lost its credential (e.g. factory reset) while the backend still holds a
      // valid one. An administrator lets it back with "Revogar credencial".
      g_lastContactMs = millis();
      RG_LOGW(kTag, "enrollment refused: credential still active in the panel; revoke it there to let this device back");
      scheduleIn(cfg::kEnrollRefusedRetryMs);
      break;
    case ApiResult::Blocked:
      enterBlocked();
      break;
    default:
      retryLater("enroll", result);
  }
}

// Learns the device's own public (egress) IP via RG_EXTERNAL_IP_URL, cached for
// cfg::kEgressIpTtlMs. Sent in the heartbeat so the panel shows the real exit IP
// rather than the CDN edge the backend would otherwise record.
void refreshEgressIp() {
  if (g_egressIp.length() && (millis() - g_egressFetchedMs) < cfg::kEgressIpTtlMs) return;
  const String ip = g_api.fetchExternalIp(RG_EXTERNAL_IP_URL);
  if (ip.length()) {
    if (ip != g_egressIp) RG_LOGI(kTag, "egress ip: %s", ip.c_str());
    g_egressIp = ip;
    g_egressFetchedMs = millis();
  }
}

void doHeartbeat() {
  const Settings &s = g_store.get();
  if (!s.isEnrolled()) {
    setState(State::Enrolling);
    scheduleIn(0);
    return;
  }

  refreshEgressIp();

  HeartbeatResponse response;
  const ApiResult result =
      g_api.heartbeat(s.apiUrl, s.deviceSecret, buildHeartbeatPayload(++g_heartbeatSeq, g_egressIp), response);

  switch (result) {
    case ApiResult::Ok: {
      g_lastContactMs = millis();
      g_backoff.reset();
      const uint32_t interval =
          response.heartbeatIntervalS ? clampInterval(response.heartbeatIntervalS) : clampInterval(s.heartbeatIntervalS);
      g_store.saveHeartbeatInterval(interval);
      if (response.status != g_serverStatus) {
        RG_LOGI(kTag, "server status: %s (public ip %s)", response.status.c_str(), response.publicIp.c_str());
        g_serverStatus = response.status;
      }
      setState(State::Running);
      scheduleIn(interval * 1000);
      break;
    }
    case ApiResult::Unauthorized:
      RG_LOGW(kTag, "device credential rejected (revoked or removed in the panel); enrolling again");
      g_store.clearCredentials();
      setState(State::Enrolling);
      scheduleIn(0);
      break;
    case ApiResult::Blocked:
      g_lastContactMs = millis();  // backend is reachable: do not trip the logical watchdog
      enterBlocked();
      break;
    default:
      retryLater("heartbeat", result);
  }
}

}  // namespace

void setup() {
  Serial.begin(115200);
  delay(200);

  g_button.begin(cfg::kButtonPin);

  if (!g_store.begin()) {
    RG_LOGE(kTag, "NVS unavailable; restarting in 10 s");
    delay(10000);
    ESP.restart();
  }

  // Must run before initIdentity() (device_uid derives from the active MAC) and
  // before Wi-Fi starts. No-op unless RG_RANDOMIZE_MAC is enabled.
  applyLocalMac(g_store);

  initIdentity();
  const DeviceIdentity &id = identity();
  RG_LOGI(kTag, "Wyrm-ng agent v%s", RG_FIRMWARE_VERSION);
  RG_LOGI(kTag, "uid=%s mac=%s chip=%s rev=%u reset=%s", id.uid.c_str(), id.mac.c_str(), id.chipModel.c_str(),
          id.chipRevision, id.resetReason.c_str());

  // Optional pre-provisioning from local_config.h (in-memory, not persisted).
#ifdef RG_LOCAL_WIFI_SSID
  g_store.applyRuntimeWifi(RG_LOCAL_WIFI_SSID, RG_LOCAL_WIFI_PASSWORD);
#endif

  const Settings &s = g_store.get();
  RG_LOGI(kTag, "backend=%s enrolled=%s", s.apiUrl.c_str(), s.isEnrolled() ? "yes" : "no");

  if (!s.hasWifi()) {
    enterPortal("Configure the Wi-Fi network. Once connected, the device shows up in the panel on its own.");
    return;
  }

  String hostname = "rg-" + id.uid;
  hostname.toLowerCase();
  g_wifi.begin(s.wifiSsid, s.wifiPassword, hostname);

  g_tunnel.begin(&g_store);  // background task; connects only once Running + enrolled

  g_lastContactMs = millis();
  setState(s.isEnrolled() ? State::Running : State::Enrolling);
  scheduleIn(0);
}

void loop() {
  switch (g_button.loop()) {
    case HoldButton::Event::PortalRequested:
      if (g_state != State::SetupPortal) enterPortal("Portal opened by the device button.");
      break;
    case HoldButton::Event::FactoryReset:
      g_store.factoryReset();
      delay(200);
      ESP.restart();
      break;
    case HoldButton::Event::None:
      break;
  }

  if (g_state == State::SetupPortal) {
    g_portal.loop();
    if (g_portal.restartRequested()) {
      RG_LOGI(kTag, "leaving setup portal; restarting");
      delay(500);
      ESP.restart();
    }
    delay(2);
    return;
  }

  g_wifi.loop();

  if (!g_wifi.connected()) {
    g_lastContactMs = millis();  // the logical watchdog only counts time with Wi-Fi up
    if (g_wifi.downForMs() >= cfg::kWifiPortalFallbackMs) {
      enterPortal("Could not connect to the saved Wi-Fi network. Check the network name and password.");
    }
    delay(50);
    return;
  }

  if (millis() - g_lastContactMs >= cfg::kNoContactRebootMs) {
    RG_LOGE(kTag, "no accepted heartbeat for %lu min with Wi-Fi up; restarting",
            (unsigned long)(cfg::kNoContactRebootMs / 60000));
    delay(200);
    ESP.restart();
  }

  if (actionDue()) {
    if (g_state == State::Enrolling) {
      doEnroll();
    } else {
      doHeartbeat();
    }
  }

  delay(20);
}
