#pragma once

#include <Arduino.h>

namespace rg {

enum class ApiResult : uint8_t {
  Ok,
  NetworkError,       // DNS/TCP/TLS failure or timeout
  InsecureRefused,    // https without a configured CA, or http in a production build
  InvalidEnrollKey,   // fleet enrollment key refused (wrong key, or enrollment disabled)
  AlreadyEnrolled,    // backend still holds a valid credential for this device_uid
  Unauthorized,       // device credentials rejected (revoked or unknown)
  Blocked,            // device blocked by an administrator
  RateLimited,
  ServerError,
  BadResponse,        // unexpected status or malformed JSON
};

const char *toString(ApiResult result);

struct EnrollRequest {
  String enrollKey;  // fleet key compiled into the firmware (RG_ENROLL_KEY)
};

struct EnrollResponse {
  String deviceSecret;
  uint32_t heartbeatIntervalS = 0;
};

struct HeartbeatResponse {
  String status;  // ONLINE, MAINTENANCE, ...
  String publicIp;
  uint32_t heartbeatIntervalS = 0;
};

class ApiClient {
 public:
  ApiResult enroll(const String &baseUrl, const EnrollRequest &request, EnrollResponse &out);
  ApiResult heartbeat(const String &baseUrl, const String &deviceSecret, const String &payloadJson,
                      HeartbeatResponse &out);

  // GETs url (an IP-echo service) through the device's own link and returns the
  // public/egress IP as text, or "" on any failure. Lets the device report its
  // real exit IP even when the backend is reached through a CDN.
  String fetchExternalIp(const String &url);

 private:
  struct HttpReply {
    int status = 0;
    String body;
  };

  // Returns false when the request could not be sent (network/TLS/policy error).
  bool post(const String &url, const String &body, const String *bearer, HttpReply &reply,
            ApiResult &failure);
};

}  // namespace rg
