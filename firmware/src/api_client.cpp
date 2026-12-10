#include "api_client.h"

#include <HTTPClient.h>
#include <NetworkClient.h>
#include <NetworkClientSecure.h>
#include <cJSON.h>

#include <memory>

#include "app_config.h"
#include "app_log.h"
#include "ca_cert.h"
#include "device_identity.h"

namespace rg {

namespace {

constexpr const char *kTag = "api";
constexpr const char *kEnrollPath = "/api/v1/device/enroll";
constexpr const char *kHeartbeatPath = "/api/v1/device/heartbeat";
constexpr size_t kMinPemLength = 64;

String joinUrl(const String &base, const char *path) {
  String url = base;
  while (url.endsWith("/")) url.remove(url.length() - 1);
  url += path;
  return url;
}

// RAII wrapper so every early return frees the cJSON tree.
struct JsonDoc {
  explicit JsonDoc(cJSON *root) : root(root) {}
  ~JsonDoc() { cJSON_Delete(root); }
  JsonDoc(const JsonDoc &) = delete;
  JsonDoc &operator=(const JsonDoc &) = delete;
  cJSON *root;
};

String jsonString(const cJSON *obj, const char *key) {
  const cJSON *item = cJSON_GetObjectItemCaseSensitive(obj, key);
  return cJSON_IsString(item) && item->valuestring ? String(item->valuestring) : String();
}

uint32_t jsonUint(const cJSON *obj, const char *key) {
  const cJSON *item = cJSON_GetObjectItemCaseSensitive(obj, key);
  if (!cJSON_IsNumber(item) || item->valuedouble < 0) return 0;
  return static_cast<uint32_t>(item->valuedouble);
}

String printJson(cJSON *root) {
  char *raw = cJSON_PrintUnformatted(root);
  String out = raw ? String(raw) : String();
  cJSON_free(raw);
  return out;
}

ApiResult classifyCommonStatus(int status) {
  if (status == 403) return ApiResult::Blocked;
  if (status == 429) return ApiResult::RateLimited;
  if (status >= 500) return ApiResult::ServerError;
  return ApiResult::BadResponse;
}

}  // namespace

const char *toString(ApiResult result) {
  switch (result) {
    case ApiResult::Ok: return "ok";
    case ApiResult::NetworkError: return "network_error";
    case ApiResult::InsecureRefused: return "insecure_refused";
    case ApiResult::InvalidEnrollKey: return "invalid_enroll_key";
    case ApiResult::AlreadyEnrolled: return "already_enrolled";
    case ApiResult::Unauthorized: return "unauthorized";
    case ApiResult::Blocked: return "blocked";
    case ApiResult::RateLimited: return "rate_limited";
    case ApiResult::ServerError: return "server_error";
    case ApiResult::BadResponse: return "bad_response";
  }
  return "unknown";
}

// Builds a TLS or plaintext client for url, honouring the build's security
// policy (RG_TLS_INSECURE, the embedded CA, RG_ALLOW_PLAINTEXT_HTTP). Returns
// nullptr and sets failure when the scheme is disallowed. Shared by post() and
// fetchExternalIp().
static std::unique_ptr<NetworkClient> makeClient(const String &url, ApiResult &failure) {
  if (url.startsWith("https://")) {
    auto secure = std::make_unique<NetworkClientSecure>();
#if RG_TLS_INSECURE
    RG_LOGW(kTag, "TLS certificate validation DISABLED (dev build)");
    secure->setInsecure();
#else
    if (strlen(RG_ROOT_CA_PEM) < kMinPemLength) {
      RG_LOGE(kTag, "no root CA configured (include/ca_cert.h); refusing https");
      failure = ApiResult::InsecureRefused;
      return nullptr;
    }
    secure->setCACert(RG_ROOT_CA_PEM);
#endif
    secure->setHandshakeTimeout(cfg::kHttpTimeoutMs / 1000);
    return secure;
  }
  if (url.startsWith("http://")) {
#if RG_ALLOW_PLAINTEXT_HTTP
    return std::make_unique<NetworkClient>();
#else
    RG_LOGE(kTag, "plaintext http is not allowed in this build");
    failure = ApiResult::InsecureRefused;
    return nullptr;
#endif
  }
  RG_LOGE(kTag, "unsupported URL scheme");
  failure = ApiResult::InsecureRefused;
  return nullptr;
}

bool ApiClient::post(const String &url, const String &body, const String *bearer, HttpReply &reply,
                     ApiResult &failure) {
  std::unique_ptr<NetworkClient> client = makeClient(url, failure);
  if (!client) return false;

  HTTPClient http;
  http.setReuse(false);
  http.setConnectTimeout(cfg::kHttpTimeoutMs);
  http.setTimeout(cfg::kHttpTimeoutMs);
  http.setUserAgent("rg-agent/" RG_FIRMWARE_VERSION);

  if (!http.begin(*client, url)) {
    RG_LOGE(kTag, "invalid URL");
    failure = ApiResult::NetworkError;
    return false;
  }

  http.addHeader("Content-Type", "application/json");
  http.addHeader("Accept", "application/json");
  http.addHeader("X-Device-Uid", identity().uid);
  if (bearer) http.addHeader("Authorization", "Bearer " + *bearer);

  const int status = http.POST(body);
  if (status <= 0) {
    RG_LOGW(kTag, "POST %s failed: %s", url.c_str(), HTTPClient::errorToString(status).c_str());
    http.end();
    failure = ApiResult::NetworkError;
    return false;
  }

  reply.status = status;
  reply.body = http.getString();
  http.end();
  return true;
}

ApiResult ApiClient::enroll(const String &baseUrl, const EnrollRequest &request, EnrollResponse &out) {
  const DeviceIdentity &id = identity();

  JsonDoc req(cJSON_CreateObject());
  cJSON_AddStringToObject(req.root, "enroll_key", request.enrollKey.c_str());
  cJSON_AddStringToObject(req.root, "device_uid", id.uid.c_str());
  cJSON_AddStringToObject(req.root, "mac", id.mac.c_str());
  cJSON_AddStringToObject(req.root, "chip_model", id.chipModel.c_str());
  cJSON_AddNumberToObject(req.root, "chip_revision", id.chipRevision);
  cJSON_AddStringToObject(req.root, "firmware_version", RG_FIRMWARE_VERSION);

  HttpReply reply;
  ApiResult failure = ApiResult::NetworkError;
  if (!post(joinUrl(baseUrl, kEnrollPath), printJson(req.root), nullptr, reply, failure)) {
    return failure;
  }

  JsonDoc res(cJSON_Parse(reply.body.c_str()));

  switch (reply.status) {
    case 200:
    case 201:
      break;
    case 401:
    case 422:
      return ApiResult::InvalidEnrollKey;
    case 409:
      return ApiResult::AlreadyEnrolled;
    default:
      RG_LOGW(kTag, "enroll: HTTP %d", reply.status);
      return classifyCommonStatus(reply.status);
  }

  if (!cJSON_IsObject(res.root)) return ApiResult::BadResponse;

  out.deviceSecret = jsonString(res.root, "device_secret");
  out.heartbeatIntervalS = jsonUint(res.root, "heartbeat_interval");

  const String uid = jsonString(res.root, "device_uid");
  if (out.deviceSecret.length() < 32 || (uid.length() && uid != id.uid)) {
    RG_LOGE(kTag, "enroll: malformed response");
    return ApiResult::BadResponse;
  }
  return ApiResult::Ok;
}

ApiResult ApiClient::heartbeat(const String &baseUrl, const String &deviceSecret,
                               const String &payloadJson, HeartbeatResponse &out) {
  HttpReply reply;
  ApiResult failure = ApiResult::NetworkError;
  if (!post(joinUrl(baseUrl, kHeartbeatPath), payloadJson, &deviceSecret, reply, failure)) {
    return failure;
  }

  if (reply.status == 401) return ApiResult::Unauthorized;
  if (reply.status != 200) {
    RG_LOGW(kTag, "heartbeat: HTTP %d", reply.status);
    return classifyCommonStatus(reply.status);
  }

  JsonDoc res(cJSON_Parse(reply.body.c_str()));
  if (!cJSON_IsObject(res.root)) return ApiResult::BadResponse;

  out.status = jsonString(res.root, "status");
  out.publicIp = jsonString(res.root, "public_ip");
  out.heartbeatIntervalS = jsonUint(res.root, "heartbeat_interval");
  return ApiResult::Ok;
}

String ApiClient::fetchExternalIp(const String &url) {
  ApiResult failure = ApiResult::NetworkError;
  std::unique_ptr<NetworkClient> client = makeClient(url, failure);
  if (!client) {
    RG_LOGW(kTag, "egress ip: client setup failed (%s)", toString(failure));
    return String();
  }

  HTTPClient http;
  http.setReuse(false);
  http.setConnectTimeout(cfg::kHttpTimeoutMs);
  http.setTimeout(cfg::kHttpTimeoutMs);
  http.setUserAgent("rg-agent/" RG_FIRMWARE_VERSION);
  if (!http.begin(*client, url)) {
    RG_LOGW(kTag, "egress ip: invalid URL");
    return String();
  }
  http.addHeader("Accept", "text/plain");

  const int status = http.GET();
  if (status != 200) {
    RG_LOGW(kTag, "egress ip: HTTP %d", status);
    http.end();
    return String();
  }
  String ip = http.getString();
  http.end();
  ip.trim();

  // Keep only a plausible IPv4/IPv6 literal (digits, hex, '.', ':').
  if (ip.isEmpty() || ip.length() > 45) return String();
  for (unsigned i = 0; i < ip.length(); ++i) {
    const char c = ip[i];
    const bool ok = (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') ||
                    (c >= 'A' && c <= 'F') || c == '.' || c == ':';
    if (!ok) {
      RG_LOGW(kTag, "egress ip: unexpected response");
      return String();
    }
  }
  return ip;
}

}  // namespace rg
