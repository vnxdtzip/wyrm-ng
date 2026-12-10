#pragma once

#include <Arduino.h>

namespace rg {

// isPublicUnicastV4 reports whether an IPv4 address is a routable public host.
// The agent refuses everything else, so proxied traffic can never reach the
// resident's own LAN (router, cameras, NAS) or other internal networks. The
// gateway enforces the same rule; this is the device's independent check (see
// gateway/internal/netguard and docs/PROXY-ACCOUNTS.md §4).
inline bool isPublicUnicastV4(const IPAddress &ip) {
  const uint8_t a = ip[0], b = ip[1], c = ip[2];
  if (a == 0) return false;                      // 0.0.0.0/8 "this network"
  if (a == 10) return false;                     // 10.0.0.0/8 private
  if (a == 127) return false;                    // 127.0.0.0/8 loopback
  if (a == 169 && b == 254) return false;        // 169.254.0.0/16 link-local
  if (a == 172 && (b & 0xF0) == 16) return false; // 172.16.0.0/12 private
  if (a == 192 && b == 168) return false;        // 192.168.0.0/16 private
  if (a == 100 && (b & 0xC0) == 64) return false; // 100.64.0.0/10 CGNAT
  if (a == 192 && b == 0 && c == 0) return false; // 192.0.0.0/24 IETF
  if (a == 192 && b == 0 && c == 2) return false; // 192.0.2.0/24 TEST-NET-1
  if (a == 198 && (b == 18 || b == 19)) return false; // 198.18.0.0/15 benchmark
  if (a == 198 && b == 51 && c == 100) return false; // 198.51.100.0/24 TEST-NET-2
  if (a == 203 && b == 0 && c == 113) return false; // 203.0.113.0/24 TEST-NET-3
  if (a >= 224) return false;                    // 224+ multicast, reserved, broadcast
  return true;
}

}  // namespace rg
