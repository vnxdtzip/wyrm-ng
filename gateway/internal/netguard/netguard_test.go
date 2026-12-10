package netguard

import (
	"net/netip"
	"testing"
)

func TestCheckResolvedIP_BlocksNonPublic(t *testing.T) {
	blocked := []string{
		"127.0.0.1", "127.9.9.9", // loopback
		"10.0.0.5", "172.16.3.4", "192.168.1.1", // RFC1918 private (the resident LAN)
		"169.254.10.10",      // link-local
		"100.64.0.1",         // CGNAT
		"0.0.0.0",            // unspecified
		"224.0.0.1",          // multicast
		"192.0.2.9",          // TEST-NET-1
		"198.51.100.9",       // TEST-NET-2
		"203.0.113.9",        // TEST-NET-3
		"198.18.0.9",         // benchmark
		"240.0.0.1",          // reserved
		"255.255.255.255",    // broadcast
		"::1",                // IPv6 loopback
		"fc00::1", "fd12::9", // IPv6 unique local
		"fe80::1",     // IPv6 link-local
		"2001:db8::1", // IPv6 documentation
	}
	for _, s := range blocked {
		ip := netip.MustParseAddr(s)
		if err := CheckResolvedIP(ip); err == nil {
			t.Errorf("CheckResolvedIP(%s) = allowed, want blocked", s)
		}
	}
}

func TestCheckResolvedIP_AllowsPublic(t *testing.T) {
	allowed := []string{"8.8.8.8", "1.1.1.1", "93.184.216.34", "2606:2800:220:1::", "2001:4860:4860::8888"}
	for _, s := range allowed {
		ip := netip.MustParseAddr(s)
		if err := CheckResolvedIP(ip); err != nil {
			t.Errorf("CheckResolvedIP(%s) = %v, want allowed", s, err)
		}
	}
}

func TestCheckPort(t *testing.T) {
	cases := []struct {
		port   uint16
		policy Policy
		ok     bool
	}{
		{80, Policy{}, true},
		{443, Policy{}, true},
		{8080, Policy{}, false},                           // not in the default set
		{25, Policy{}, false},                             // always blocked
		{465, Policy{AllowedPorts: []uint16{465}}, false}, // blocked even if allow-listed
		{587, Policy{}, false},
		{0, Policy{}, false},
		{8080, Policy{AllowedPorts: []uint16{8080, 443}}, true},
		{443, Policy{AllowedPorts: []uint16{8080}}, false}, // allow-list excludes 443
	}
	for _, c := range cases {
		err := CheckPort(c.port, c.policy)
		if (err == nil) != c.ok {
			t.Errorf("CheckPort(%d, %+v) ok=%v, want %v (err=%v)", c.port, c.policy, err == nil, c.ok, err)
		}
	}
}

func TestCheckHostname(t *testing.T) {
	cases := []struct {
		host   string
		policy Policy
		ok     bool
	}{
		{"example.com", Policy{}, true},
		{"anything.net", Policy{}, true},
		{"bad.com", Policy{BlockedHosts: []string{"bad.com"}}, false},
		{"x.bad.com", Policy{BlockedHosts: []string{"*.bad.com"}}, false},
		{"bad.com", Policy{BlockedHosts: []string{"*.bad.com"}}, true}, // wildcard is subdomains only
		{"example.com", Policy{AllowedHosts: []string{"example.com"}}, true},
		{"other.com", Policy{AllowedHosts: []string{"example.com"}}, false},
		{"api.example.org", Policy{AllowedHosts: []string{"*.example.org"}}, true},
		{"example.org", Policy{AllowedHosts: []string{"*.example.org"}}, false},
		{"EXAMPLE.com", Policy{AllowedHosts: []string{"example.com"}}, true}, // case-insensitive
		// block wins over allow
		{"x.example.com", Policy{AllowedHosts: []string{"*.example.com"}, BlockedHosts: []string{"x.example.com"}}, false},
	}
	for _, c := range cases {
		err := CheckHostname(c.host, c.policy)
		if (err == nil) != c.ok {
			t.Errorf("CheckHostname(%q, %+v) ok=%v, want %v (err=%v)", c.host, c.policy, err == nil, c.ok, err)
		}
	}
}
