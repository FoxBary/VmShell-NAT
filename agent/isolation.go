package main

import (
	"errors"
	"net/netip"
)

// This policy belongs to the gateway operator, not the remote lease issuer.
// Only a dedicated tenant bridge can be isolated. Exceptions are tied to
// the gateway's private .1 and active lease addresses.
func localBoundary(w func(string, ...any), c Config, s Snapshot) error {
	if c.MaxNewTCP < 0 || c.MaxNewTCP > 10000 {
		return errors.New("invalid TCP opening rate")
	}
	if !c.IsolateGateway {
		if c.GatewayDNS || c.GatewayNTP {
			return errors.New("gateway services require isolation")
		}
		return nil
	}
	subnet, err := netip.ParsePrefix(c.Subnet)
	if err != nil {
		return err
	}
	ip := subnet.Addr().Next()
	w(" chain local { type filter hook input priority -5; policy accept;")
	if c.GatewayDNS || c.GatewayNTP {
		for _, l := range s.Leases {
			if c.GatewayDNS {
				w("  iifname %q ip saddr %s ip daddr %s udp dport 53 accept", c.LAN, l.IP, ip)
				w("  iifname %q ip saddr %s ip daddr %s tcp dport 53 accept", c.LAN, l.IP, ip)
			}
			if c.GatewayNTP {
				w("  iifname %q ip saddr %s ip daddr %s udp dport 123 accept", c.LAN, l.IP, ip)
			}
		}
	}
	w("  iifname %q counter drop", c.LAN)
	w(" }")
	return nil
}

// Each invocation creates a separate token bucket, scoped to one lease and family.
func newTCP(w func(string, ...any), c Config, prefix string) {
	if c.MaxNewTCP > 0 {
		w("  %sct state new tcp flags & (syn | ack) == syn limit rate over %d/second burst %d packets counter drop", prefix, c.MaxNewTCP, c.MaxNewTCP)
	}
}
