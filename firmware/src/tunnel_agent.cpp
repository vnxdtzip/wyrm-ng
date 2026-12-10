#include "tunnel_agent.h"

#include <NetworkClient.h>
#include <NetworkClientSecure.h>
#include <WiFi.h>
#include <cJSON.h>

#include "app_config.h"
#include "app_log.h"
#include "ca_cert.h"
#include "device_identity.h"
#include "net_guard.h"
#include "settings_store.h"

namespace rg {

namespace {

constexpr const char *kTag = "tunnel";
constexpr size_t kMinPemLength = 40;
constexpr uint16_t kMaxPayload = 4096;
constexpr size_t kHeaderSize = 7;

// Frame types (docs/TUNNEL.md).
enum : uint8_t {
  FrameAuth = 0x01,
  FrameAuthOK = 0x02,
  FrameAuthFail = 0x03,
  FrameOpen = 0x10,
  FrameOpenOK = 0x11,
  FrameOpenFail = 0x12,
  FrameData = 0x20,
  FrameWindow = 0x21,
  FrameFin = 0x30,
  FrameRst = 0x31,
  FramePing = 0x40,
  FramePong = 0x41,
};

// OPEN_FAIL reasons.
enum : uint8_t {
  OpenFailRefused = 1,
  OpenFailTimeout = 2,
  OpenFailForbidden = 3,
  OpenFailCapacity = 4,
  OpenFailError = 5,
};

// Shared scratch buffer. Only the single tunnel task uses it, one frame or one
// download chunk at a time, so it is safe as a file-local static and keeps the
// task stack small.
uint8_t s_buf[kMaxPayload];

String hostFromUrl(const String &url) {
  int s = url.indexOf("://");
  if (s < 0) return url;
  s += 3;
  int e = s;
  while (e < (int)url.length() && url[e] != ':' && url[e] != '/') e++;
  return url.substring(s, e);
}

// One tunnel connection: owns the TLS link to the gateway and its streams.
class Session {
 public:
  explicit Session(NetworkClientSecure &conn) : conn_(conn) {}

  bool authenticate(const String &uid, const String &secret, const String &firmware) {
    String json = String("{\"device_uid\":\"") + uid + "\",\"device_secret\":\"" + secret +
                  "\",\"firmware_version\":\"" + firmware + "\"}";
    if (!writeFrame(FrameAuth, 0, reinterpret_cast<const uint8_t *>(json.c_str()), json.length())) {
      return false;
    }
    uint8_t type = 0;
    uint32_t stream = 0;
    uint16_t len = 0;
    uint32_t deadline = millis() + cfg::kTunnelConnectTimeoutMs;
    if (!readFrame(type, stream, len, deadline)) return false;
    if (type == FrameAuthOK) {
      parseAuthOK(len);
      RG_LOGI(kTag, "tunnel up (recv_window=%ld, max_streams=%u)", (long)recvWindow_, maxStreams_);
      return true;
    }
    if (type == FrameAuthFail) {
      RG_LOGW(kTag, "tunnel auth refused: %.*s", (int)len, s_buf);
    }
    return false;
  }

  // service runs until the connection drops, the agent is disallowed or Wi-Fi
  // goes away.
  void service(const volatile bool &allowed) {
    uint32_t lastRecv = millis();
    while (conn_.connected() && allowed && WiFi.status() == WL_CONNECTED) {
      bool progressed = false;

      // Drain any complete frames waiting from the gateway.
      while (conn_.available() >= (int)kHeaderSize) {
        uint8_t type = 0;
        uint32_t stream = 0;
        uint16_t len = 0;
        uint32_t deadline = millis() + cfg::kTunnelConnectTimeoutMs;
        if (!readFrame(type, stream, len, deadline)) {
          return;  // broken framing: drop the connection
        }
        lastRecv = millis();
        progressed = true;
        if (!dispatch(type, stream, len)) return;  // write error -> reconnect
      }

      // Move destination -> gateway (download) for each open stream.
      if (!pumpDownload()) return;

      if (millis() - lastRecv > cfg::kTunnelIdleTimeoutMs) {
        RG_LOGW(kTag, "no frames for %lus; reconnecting", cfg::kTunnelIdleTimeoutMs / 1000);
        return;
      }
      if (!progressed) vTaskDelay(pdMS_TO_TICKS(2));
    }
  }

  void closeAll() {
    for (auto &s : slots_) {
      if (s.active) {
        s.dst.stop();
        s.active = false;
      }
    }
  }

 private:
  struct Slot {
    bool active = false;
    uint32_t id = 0;
    NetworkClient dst;
    int32_t credit = 0;  // bytes we may still send to the gateway (download)
    bool finSent = false;  // we told the gateway our download side is done
    bool gwFin = false;    // the gateway told us the upload side is done
  };

  NetworkClientSecure &conn_;
  Slot slots_[cfg::kMaxTunnelStreams];
  int32_t recvWindow_ = 32768;
  uint8_t maxStreams_ = cfg::kMaxTunnelStreams;

  void parseAuthOK(uint16_t len) {
    cJSON *root = cJSON_ParseWithLength(reinterpret_cast<const char *>(s_buf), len);
    if (!root) return;
    cJSON *rw = cJSON_GetObjectItemCaseSensitive(root, "recv_window");
    cJSON *ms = cJSON_GetObjectItemCaseSensitive(root, "max_streams");
    if (cJSON_IsNumber(rw) && rw->valueint > 0) recvWindow_ = rw->valueint;
    if (cJSON_IsNumber(ms) && ms->valueint > 0) {
      maxStreams_ = (uint8_t)min(ms->valueint, (int)cfg::kMaxTunnelStreams);
    }
    cJSON_Delete(root);
  }

  Slot *findSlot(uint32_t id) {
    for (auto &s : slots_) {
      if (s.active && s.id == id) return &s;
    }
    return nullptr;
  }

  Slot *freeSlot() {
    for (auto &s : slots_) {
      if (!s.active) return &s;
    }
    return nullptr;
  }

  int activeCount() {
    int n = 0;
    for (auto &s : slots_) {
      if (s.active) n++;
    }
    return n;
  }

  void closeSlot(Slot &s) {
    s.dst.stop();
    s.active = false;
    s.id = 0;
    s.finSent = false;
    s.gwFin = false;
  }

  // dispatch handles one frame already read into s_buf. Returns false only on a
  // write error to the gateway (which means reconnect).
  bool dispatch(uint8_t type, uint32_t stream, uint16_t len) {
    switch (type) {
      case FramePing:
        return writeFrame(FramePong, 0, s_buf, len);
      case FramePong:
        return true;
      case FrameOpen:
        return handleOpen(stream, len);
      case FrameData:
        return handleData(stream, len);
      case FrameWindow:
        if (len == 4) {
          Slot *s = findSlot(stream);
          if (s) s->credit += (int32_t)((uint32_t)s_buf[0] << 24 | (uint32_t)s_buf[1] << 16 |
                                        (uint32_t)s_buf[2] << 8 | s_buf[3]);
        }
        return true;
      case FrameFin: {
        Slot *s = findSlot(stream);
        if (s) {
          s->gwFin = true;
          if (s->finSent) closeSlot(*s);
        }
        return true;
      }
      case FrameRst: {
        Slot *s = findSlot(stream);
        if (s) closeSlot(*s);
        return true;
      }
      default:
        return true;  // ignore unexpected types
    }
  }

  bool handleOpen(uint32_t stream, uint16_t len) {
    if (len < 7 || s_buf[0] != 4) return sendOpenFail(stream, OpenFailForbidden);
    IPAddress ip(s_buf[1], s_buf[2], s_buf[3], s_buf[4]);
    uint16_t port = (uint16_t)s_buf[5] << 8 | s_buf[6];
    if (!isPublicUnicastV4(ip)) {
      RG_LOGW(kTag, "refusing non-public destination %s", ip.toString().c_str());
      return sendOpenFail(stream, OpenFailForbidden);
    }
    if (activeCount() >= maxStreams_) return sendOpenFail(stream, OpenFailCapacity);
    Slot *s = freeSlot();
    if (!s) return sendOpenFail(stream, OpenFailCapacity);
    if (!s->dst.connect(ip, port, cfg::kDestConnectTimeoutMs)) {
      s->dst.stop();
      return sendOpenFail(stream, OpenFailRefused);
    }
    s->dst.setNoDelay(true);
    s->active = true;
    s->id = stream;
    s->credit = recvWindow_;
    s->finSent = false;
    s->gwFin = false;
    return writeFrame(FrameOpenOK, stream, nullptr, 0);
  }

  bool handleData(uint32_t stream, uint16_t len) {
    Slot *s = findSlot(stream);
    if (!s) return true;  // unknown stream: drop (gateway will time out / RST)
    // Write everything to the destination; the gateway counted these bytes
    // against our receive window, so we must acknowledge all of them.
    size_t off = 0;
    uint32_t deadline = millis() + cfg::kDestConnectTimeoutMs;
    while (off < len) {
      int w = s->dst.write(s_buf + off, len - off);
      if (w > 0) {
        off += w;
      } else if (!s->dst.connected() || millis() > deadline) {
        closeSlot(*s);
        return writeFrame(FrameRst, stream, nullptr, 0);
      } else {
        vTaskDelay(pdMS_TO_TICKS(1));
      }
    }
    // Replenish the gateway's send window by what we just delivered.
    return writeFrame(FrameWindow, stream, windowPayload(len), 4);
  }

  bool pumpDownload() {
    for (auto &s : slots_) {
      if (!s.active) continue;
      while (s.credit > 0 && s.dst.available() > 0) {
        int want = min((int)s.credit, s.dst.available());
        want = min(want, (int)cfg::kTunnelChunkBytes);
        int r = s.dst.read(s_buf, want);
        if (r <= 0) break;
        if (!writeFrame(FrameData, s.id, s_buf, r)) return false;
        s.credit -= r;
      }
      if (!s.dst.connected() && s.dst.available() == 0 && !s.finSent) {
        if (!writeFrame(FrameFin, s.id, nullptr, 0)) return false;
        s.finSent = true;
        if (s.gwFin) closeSlot(s);
      }
    }
    return true;
  }

  const uint8_t *windowPayload(uint32_t n) {
    static uint8_t w[4];
    w[0] = n >> 24;
    w[1] = n >> 16;
    w[2] = n >> 8;
    w[3] = n;
    return w;
  }

  bool sendOpenFail(uint32_t stream, uint8_t reason) {
    uint8_t p = reason;
    return writeFrame(FrameOpenFail, stream, &p, 1);
  }

  bool writeFrame(uint8_t type, uint32_t stream, const uint8_t *payload, uint16_t len) {
    uint8_t h[kHeaderSize];
    h[0] = type;
    h[1] = stream >> 24;
    h[2] = stream >> 16;
    h[3] = stream >> 8;
    h[4] = stream;
    h[5] = len >> 8;
    h[6] = len;
    if (!writeAll(h, kHeaderSize)) return false;
    if (len && !writeAll(payload, len)) return false;
    conn_.flush();
    return true;
  }

  bool writeAll(const uint8_t *data, size_t n) {
    size_t off = 0;
    uint32_t deadline = millis() + cfg::kTunnelConnectTimeoutMs;
    while (off < n) {
      int w = conn_.write(data + off, n - off);
      if (w > 0) {
        off += w;
      } else if (!conn_.connected() || millis() > deadline) {
        return false;
      } else {
        vTaskDelay(pdMS_TO_TICKS(1));
      }
    }
    return true;
  }

  bool readFrame(uint8_t &type, uint32_t &stream, uint16_t &len, uint32_t deadline) {
    uint8_t h[kHeaderSize];
    if (!readAll(h, kHeaderSize, deadline)) return false;
    type = h[0];
    stream = (uint32_t)h[1] << 24 | (uint32_t)h[2] << 16 | (uint32_t)h[3] << 8 | h[4];
    len = (uint16_t)h[5] << 8 | h[6];
    if (len > kMaxPayload) return false;
    if (len && !readAll(s_buf, len, deadline)) return false;
    return true;
  }

  bool readAll(uint8_t *dst, size_t n, uint32_t deadline) {
    size_t off = 0;
    while (off < n) {
      int r = conn_.read(dst + off, n - off);
      if (r > 0) {
        off += r;
      } else if (!conn_.connected() && conn_.available() == 0) {
        return false;
      } else if (millis() > deadline) {
        return false;
      } else {
        vTaskDelay(pdMS_TO_TICKS(1));
      }
    }
    return true;
  }
};

}  // namespace

void TunnelAgent::begin(SettingsStore *store) {
  store_ = store;
  xTaskCreatePinnedToCore(taskTrampoline, "rg-tunnel", 16384, this, 1, nullptr, APP_CPU_NUM);
}

void TunnelAgent::taskTrampoline(void *arg) { static_cast<TunnelAgent *>(arg)->run(); }

void TunnelAgent::run() {
  uint32_t backoff = cfg::kTunnelBackoffMinMs;
  for (;;) {
    if (!allowed_ || WiFi.status() != WL_CONNECTED || !store_->get().isEnrolled()) {
      vTaskDelay(pdMS_TO_TICKS(500));
      continue;
    }

    String host = String(RG_EFFECTIVE_GATEWAY_HOST);
    if (host.length() == 0) host = hostFromUrl(store_->get().apiUrl);
    if (host.length() == 0) {
      vTaskDelay(pdMS_TO_TICKS(2000));
      continue;
    }

    NetworkClientSecure conn;
#if RG_TLS_INSECURE
    conn.setInsecure();
#else
    if (strlen(RG_ROOT_CA_PEM) >= kMinPemLength) {
      conn.setCACert(RG_ROOT_CA_PEM);
    } else {
#if RG_ALLOW_PLAINTEXT_HTTP
      RG_LOGW(kTag, "tunnel TLS validation DISABLED (dev build)");
      conn.setInsecure();
#else
      RG_LOGE(kTag, "no root CA for the tunnel (include/ca_cert.h); refusing");
      vTaskDelay(pdMS_TO_TICKS(cfg::kTunnelBackoffMaxMs));
      continue;
#endif
    }
#endif
    conn.setHandshakeTimeout(cfg::kTunnelConnectTimeoutMs / 1000);

    RG_LOGI(kTag, "connecting to gateway %s:%u", host.c_str(), cfg::kTunnelPort);
    if (!conn.connect(host.c_str(), cfg::kTunnelPort, cfg::kTunnelConnectTimeoutMs)) {
      RG_LOGW(kTag, "gateway connect failed; retrying in %lums", backoff);
      conn.stop();
      sleepBackoff(backoff);
      continue;
    }

    Session session(conn);
    if (session.authenticate(identity().uid, store_->get().deviceSecret, RG_FIRMWARE_VERSION)) {
      backoff = cfg::kTunnelBackoffMinMs;  // a good connection resets the backoff
      session.service(allowed_);
    } else {
      sleepBackoff(backoff);
    }
    session.closeAll();
    conn.stop();
  }
}

void TunnelAgent::sleepBackoff(uint32_t &backoff) {
  uint32_t wait = backoff;
  backoff = min(backoff * 2, cfg::kTunnelBackoffMaxMs);
  // Wake early if the agent gets disabled, so a paused device drops fast.
  uint32_t elapsed = 0;
  while (elapsed < wait && allowed_) {
    vTaskDelay(pdMS_TO_TICKS(200));
    elapsed += 200;
  }
}

}  // namespace rg
