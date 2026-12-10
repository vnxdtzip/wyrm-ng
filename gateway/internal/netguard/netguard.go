// Package netguard decides whether a proxy destination is allowed. Its most
// important job is refusing anything that is not a public Internet host, so a
// client can never reach the resident's own LAN (router, cameras, NAS) or
// other internal networks through the device. The firmware enforces the same
// rule independently; this is the gateway's half.
package netguard

import (
	"fmt"
	"net/netip"
	"strings"
)

// Blocked ports for every account (SMTP submission): spam abuse.
var blockedPorts = map[uint16]bool{25: true, 465: true, 587: true}

// Policy mirrors proxy_accounts.destination_policy (may be the zero value).
type Policy struct {
	AllowedPorts []uint16 `json:"allowed_ports"`
	AllowedHosts []string `json:"allowed_hosts"`
	BlockedHosts []string `json:"blocked_hosts"`
}

// ErrForbidden means the destination is refused by a blanket rule or by the
// account policy. The text is for the gateway log, never the proxy client.
type ErrForbidden struct{ Reason string }

func (e *ErrForbidden) Error() string { return "destination forbidden: " + e.Reason }

func forbid(format string, a ...any) error {
	return &ErrForbidden{Reason: fmt.Sprintf(format, a...)}
}

// CheckPort applies the blanket port rules and the account's allow-list.
// An empty allow-list means ports 80 and 443 only.
func CheckPort(port uint16, policy Policy) error {
	if port == 0 {
		return forbid("port 0")
	}
	if blockedPorts[port] {
		return forbid("port %d is always blocked", port)
	}
	if len(policy.AllowedPorts) == 0 {
		if port != 80 && port != 443 {
			return forbid("port %d not allowed (default is 80 and 443)", port)
		}
		return nil
	}
	for _, p := range policy.AllowedPorts {
		if p == port {
			return nil
		}
	}
	return forbid("port %d not in the account allow-list", port)
}

// CheckHostname applies the account host allow/block lists to the name the
// client asked for, before resolution. Matching is case-insensitive;
// "*.example.com" matches sub.example.com but not example.com itself.
func CheckHostname(host string, policy Policy) error {
	h := strings.ToLower(strings.TrimSuffix(host, "."))
	for _, pat := range policy.BlockedHosts {
		if hostMatches(h, strings.ToLower(pat)) {
			return forbid("host %q is blocked by the account", host)
		}
	}
	if len(policy.AllowedHosts) == 0 {
		return nil
	}
	for _, pat := range policy.AllowedHosts {
		if hostMatches(h, strings.ToLower(pat)) {
			return nil
		}
	}
	return forbid("host %q not in the account allow-list", host)
}

func hostMatches(host, pattern string) bool {
	if pattern == "" {
		return false
	}
	if suffix, ok := strings.CutPrefix(pattern, "*."); ok {
		return strings.HasSuffix(host, "."+suffix)
	}
	return host == pattern
}

// CheckResolvedIP refuses any address that is not a routable public host. This
// is the barrier that keeps proxied traffic off the resident's LAN and off
// internal infrastructure, including the case where a public name resolves to
// a private address (DNS rebinding).
func CheckResolvedIP(ip netip.Addr) error {
	if !ip.IsValid() {
		return forbid("invalid IP")
	}
	ip = ip.Unmap()
	switch {
	case ip.IsLoopback():
		return forbid("loopback address %s", ip)
	case ip.IsPrivate():
		return forbid("private address %s", ip)
	case ip.IsLinkLocalUnicast(), ip.IsLinkLocalMulticast():
		return forbid("link-local address %s", ip)
	case ip.IsMulticast():
		return forbid("multicast address %s", ip)
	case ip.IsUnspecified():
		return forbid("unspecified address %s", ip)
	case ip.IsInterfaceLocalMulticast():
		return forbid("interface-local address %s", ip)
	}
	if isReserved(ip) {
		return forbid("reserved address %s", ip)
	}
	return nil
}

// isReserved covers ranges that IsPrivate/IsLoopback/etc. miss but that must
// never be reachable: CGNAT, IETF protocol assignments, benchmarking,
// documentation, 0.0.0.0/8, and the IPv6 equivalents.
func isReserved(ip netip.Addr) bool {
	if ip.Is4() {
		b := ip.As4()
		switch {
		case b[0] == 0: // 0.0.0.0/8 "this network"
			return true
		case b[0] == 100 && b[1]&0xC0 == 64: // 100.64.0.0/10 CGNAT
			return true
		case b[0] == 192 && b[1] == 0 && b[2] == 0: // 192.0.0.0/24 IETF
			return true
		case b[0] == 192 && b[1] == 0 && b[2] == 2: // 192.0.2.0/24 TEST-NET-1
			return true
		case b[0] == 198 && (b[1] == 18 || b[1] == 19): // 198.18.0.0/15 benchmark
			return true
		case b[0] == 198 && b[1] == 51 && b[2] == 100: // 198.51.100.0/24 TEST-NET-2
			return true
		case b[0] == 203 && b[1] == 0 && b[2] == 113: // 203.0.113.0/24 TEST-NET-3
			return true
		case b[0] >= 240: // 240.0.0.0/4 reserved + 255.255.255.255 broadcast
			return true
		}
		return false
	}
	// IPv6: allow only global unicast (2000::/3); refuse ULA and the rest.
	if ip.Is6() {
		b := ip.As16()
		if b[0]&0xFE == 0xFC { // fc00::/7 unique local
			return true
		}
		if b[0] == 0x20 && b[1] == 0x01 && b[2] == 0x0D && b[3] == 0xB8 { // 2001:db8::/32 doc
			return true
		}
		if b[0]&0xE0 != 0x20 { // outside 2000::/3 global unicast
			return true
		}
	}
	return false
}
