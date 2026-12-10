#include "setup_portal.h"

#include <WiFi.h>

#include <algorithm>
#include <vector>

#include "app_config.h"
#include "app_log.h"
#include "device_identity.h"

namespace rg {

namespace {

constexpr const char *kTag = "portal";
constexpr size_t kMaxScanResults = 20;
constexpr uint32_t kRestartDelayMs = 1500;

String htmlEscape(const String &in) {
  String out;
  out.reserve(in.length() + 16);
  for (size_t i = 0; i < in.length(); ++i) {
    const char c = in[i];
    switch (c) {
      case '&': out += "&amp;"; break;
      case '<': out += "&lt;"; break;
      case '>': out += "&gt;"; break;
      case '"': out += "&quot;"; break;
      case '\'': out += "&#39;"; break;
      default: out += c;
    }
  }
  return out;
}

#if RG_ALLOW_URL_OVERRIDE
bool isValidApiUrl(const String &url) {
  if (url.length() > 200) return false;
  if (url.startsWith("https://") && url.length() > 8) return true;
#if RG_ALLOW_PLAINTEXT_HTTP
  if (url.startsWith("http://") && url.length() > 7) return true;
#endif
  return false;
}
#endif

const char kPageHead[] = R"HTML(<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Wyrm-ng — Setup</title>
<style>
body{font-family:system-ui,sans-serif;margin:0;background:#f4f5f7;color:#1f2328}
main{max-width:420px;margin:0 auto;padding:20px}
h1{font-size:1.25rem;margin:0 0 4px}
.card{background:#fff;border:1px solid #d0d7de;border-radius:8px;padding:16px;margin:12px 0}
dl{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;margin:0;font-size:.9rem}
dt{color:#59636e}dd{margin:0;font-family:ui-monospace,monospace;word-break:break-all}
label{display:block;font-weight:600;margin:12px 0 4px;font-size:.9rem}
input{width:100%;box-sizing:border-box;padding:10px;border:1px solid #d0d7de;border-radius:6px;font-size:1rem}
small{color:#59636e}
button{width:100%;padding:12px;margin-top:16px;border:0;border-radius:6px;background:#1f6feb;color:#fff;font-size:1rem;font-weight:600}
a.btn{display:inline-block;margin-top:8px;font-size:.9rem}
.notice{padding:10px 12px;border-radius:6px;margin:12px 0;background:#ddf4ff;border:1px solid #54aeff}
.error{background:#ffebe9;border-color:#ff8182}
</style></head><body><main>
)HTML";

const char kPageTail[] = "</main></body></html>";

}  // namespace

void SetupPortal::start(const String &reason) {
  reason_ = reason;
  const String apSsid = "RG-Setup-" + identity().shortId;

  WiFi.persistent(false);
  WiFi.mode(WIFI_AP_STA);  // STA side is only used for scanning
  WiFi.disconnect(false, false);
  WiFi.softAP(apSsid.c_str(), RG_SETUP_AP_PASSWORD);
  delay(100);
  const IPAddress apIp = WiFi.softAPIP();

  scanNetworks();

  dns_.setErrorReplyCode(DNSReplyCode::NoError);
  dns_.start(53, "*", apIp);

  server_.on("/", HTTP_GET, [this] { handleRoot(); });
  server_.on("/save", HTTP_POST, [this] { handleSave(); });
  server_.on("/scan", HTTP_GET, [this] { handleScan(); });
  // Captive-portal probes (Android, iOS/macOS, Windows) and anything else land on the form.
  server_.onNotFound([this] { redirectToRoot(); });
  server_.begin();

  active_ = true;
  restartAtMs_ = 0;
  touch();
  RG_LOGW(kTag, "setup portal open: ssid=%s ip=%s reason=\"%s\"", apSsid.c_str(),
          apIp.toString().c_str(), reason_.c_str());
}

void SetupPortal::loop() {
  if (!active_) return;
  dns_.processNextRequest();
  server_.handleClient();
}

bool SetupPortal::restartRequested() const {
  if (!active_) return false;
  const uint32_t now = millis();
  if (restartAtMs_ != 0 && static_cast<int32_t>(now - restartAtMs_) >= 0) return true;
  return now - lastActivityMs_ >= cfg::kPortalTimeoutMs;
}

void SetupPortal::scanNetworks() {
  const int16_t count = WiFi.scanNetworks(/*async=*/false, /*show_hidden=*/false);
  scanOptions_ = "";
  if (count <= 0) return;

  // Strongest first; skip duplicates (mesh networks advertise one SSID on many BSSIDs).
  std::vector<int16_t> order;
  for (int16_t i = 0; i < count; ++i) order.push_back(i);
  std::sort(order.begin(), order.end(), [](int16_t a, int16_t b) { return WiFi.RSSI(a) > WiFi.RSSI(b); });

  std::vector<String> seen;
  for (int16_t i : order) {
    const String ssid = WiFi.SSID(i);
    if (ssid.isEmpty() || std::find(seen.begin(), seen.end(), ssid) != seen.end()) continue;
    seen.push_back(ssid);
    scanOptions_ += "<option value=\"" + htmlEscape(ssid) + "\">" + htmlEscape(ssid) + " (" +
                    String(WiFi.RSSI(i)) + " dBm)</option>";
    if (seen.size() >= kMaxScanResults) break;
  }
  WiFi.scanDelete();
}

void SetupPortal::handleRoot() {
  touch();
  sendPage(200, "", false);
}

void SetupPortal::handleScan() {
  touch();
  scanNetworks();
  redirectToRoot();
}

void SetupPortal::redirectToRoot() {
  touch();
  server_.sendHeader("Location", "http://" + WiFi.softAPIP().toString() + "/", true);
  server_.send(302, "text/plain", "");
}

void SetupPortal::handleSave() {
  touch();
  const Settings &current = store_.get();

  String ssid = server_.arg("ssid");
  String password = server_.arg("password");
  ssid.trim();

  if (ssid.isEmpty() || ssid.length() > 32) {
    sendPage(400, "Enter the Wi-Fi network name (up to 32 characters).", true);
    return;
  }
  // Blank password keeps the saved one when the network did not change.
  if (password.isEmpty() && ssid == current.wifiSsid) password = current.wifiPassword;
  if (password.length() != 0 && (password.length() < 8 || password.length() > 64)) {
    sendPage(400, "The Wi-Fi password must be between 8 and 64 characters (or empty for an open network).", true);
    return;
  }

#if RG_ALLOW_URL_OVERRIDE
  String apiUrl = server_.arg("api_url");
  apiUrl.trim();
  if (apiUrl.length() && !isValidApiUrl(apiUrl)) {
    sendPage(400, "Invalid backend URL.", true);
    return;
  }
  const String previousUrl = current.apiUrl;
  store_.saveApiUrl(apiUrl);
  if (store_.get().apiUrl != previousUrl) {
    // The credential belongs to the previous backend: enroll again with the new one.
    store_.clearCredentials();
  }
#endif

  store_.saveWifi(ssid, password);

  RG_LOGI(kTag, "settings saved (ssid=\"%s\"); restarting", ssid.c_str());
  sendDone();
  restartAtMs_ = millis() + kRestartDelayMs;
}

void SetupPortal::sendPage(int status, const String &notice, bool isError) {
  const DeviceIdentity &id = identity();
  const Settings &s = store_.get();

  String html;
  html.reserve(4096);
  html += kPageHead;
  html += "<h1>Wyrm-ng</h1><small>Agent setup</small>";

  if (reason_.length()) {
    html += "<div class=\"notice\">";
    html += htmlEscape(reason_);
    html += "</div>";
  }
  if (notice.length()) {
    html += isError ? "<div class=\"notice error\">" : "<div class=\"notice\">";
    html += htmlEscape(notice);
    html += "</div>";
  }

  html += "<div class=\"card\"><dl><dt>Device</dt><dd>";
  html += htmlEscape(id.uid);
  html += "</dd><dt>MAC</dt><dd>";
  html += htmlEscape(id.mac);
  html += "</dd><dt>Firmware</dt><dd>" RG_FIRMWARE_VERSION "</dd><dt>Enrolled in the panel</dt><dd>";
  html += s.isEnrolled() ? "yes" : "not yet (happens automatically on connect)";
  html += "</dd></dl></div>";

  html += "<form class=\"card\" method=\"post\" action=\"/save\">"
          "<label for=\"ssid\">Wi-Fi network</label>"
          "<input id=\"ssid\" name=\"ssid\" list=\"ssids\" maxlength=\"32\" required autocomplete=\"off\" value=\"";
  html += htmlEscape(s.wifiSsid);
  html += "\"><datalist id=\"ssids\">";
  html += scanOptions_;
  html += "</datalist><a class=\"btn\" href=\"/scan\">Scan for networks again</a>";

  html += "<label for=\"password\">Wi-Fi password</label>"
          "<input id=\"password\" name=\"password\" type=\"password\" maxlength=\"64\" autocomplete=\"off\">";
  if (s.hasWifi()) html += "<small>Leave blank to keep the saved password.</small>";

#if RG_ALLOW_URL_OVERRIDE
  html += "<label for=\"api_url\">Backend URL (development)</label>"
          "<input id=\"api_url\" name=\"api_url\" maxlength=\"200\" value=\"";
  html += htmlEscape(s.apiUrl);
  html += "\">";
#endif

  html += "<button type=\"submit\">Save and restart</button></form>";
  html += kPageTail;

  server_.sendHeader("Cache-Control", "no-store");
  server_.send(status, "text/html; charset=utf-8", html);
}

void SetupPortal::sendDone() {
  String html;
  html += kPageHead;
  html += "<h1>Settings saved</h1><div class=\"notice\">The device will restart and connect to the network "
          "you entered. This setup network will be turned off.</div>";
  html += kPageTail;
  server_.sendHeader("Cache-Control", "no-store");
  server_.send(200, "text/html; charset=utf-8", html);
}

}  // namespace rg
