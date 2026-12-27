package main

import (
	"errors"
	"net/netip"
)

// A local prefix explicitly opts this dedicated bridge into routed, static IPv6.
// Only lease-owned addresses may be forwarded. Guest-to-host NDP is disabled:
// this profile requires permanent neighbor entries on both sides of the link.
func routedIPv6(w func(string, ...any), c Config, s Snapshot) error {
	if c.Routed6 == "" {
		if len(s.Guard.Deny6) > 0 {
			return errors.New("IPv6 deny requires local prefix")
		}
		if c.IsolateGateway {
			w("add table ip6 cloudnat")
			w("delete table ip6 cloudnat")
			w("table ip6 cloudnat {")
			w(" chain local { type filter hook input priority -5; policy accept;")
			w("  iifname %q counter drop", c.LAN)
			w(" }")
			w(" chain guests { type filter hook forward priority -5; policy accept;")
			w("  iifname %q counter drop", c.LAN)
			w("  oifname %q counter drop", c.LAN)
			w(" }")
			w("}")
		}
		return nil
	}
	pool, err := netip.ParsePrefix(c.Routed6)
	if err != nil || !pool.Addr().Is6() || pool.Bits() < 32 || pool.Masked().String() != c.Routed6 || pool.Addr().As16()[0]>>5 != 1 {
		return errors.New("invalid local IPv6 route")
	}
	active := map[string]bool{}
	for _, l := range s.Leases {
		active[l.IP] = true
	}
	seen := map[netip.Addr]bool{}
	for ip, addresses := range s.Guard.IPv6 {
		if !active[ip] || len(addresses) > 16 {
			return errors.New("invalid IPv6 lease")
		}
		for _, raw := range addresses {
			a, e := netip.ParseAddr(raw)
			if e != nil || !pool.Contains(a) || a == pool.Addr() || a.Zone() != "" || seen[a] {
				return errors.New("duplicate or out-of-pool IPv6 address")
			}
			seen[a] = true
		}
	}
	w("add table ip6 cloudnat")
	w("delete table ip6 cloudnat")
	w("table ip6 cloudnat {")
	w(" chain local { type filter hook input priority -5; policy accept;")
	w("  iifname %q counter drop", c.LAN)
	w(" }")
	for _, l := range s.Leases {
		if len(s.Guard.IPv6[l.IP]) == 0 {
			continue
		}
		lo := c.Start + c.offset(l.Slot)*c.Size
		hi := lo + l.width(c) - 1
		for _, direction := range []string{"up", "down"} {
			w(" chain %s_%d {", direction, l.Slot)
			epochRules(w, s.Guard.Epochs[l.IP])
			if rate := s.Guard.Rates[l.IP]; rate > 0 {
				w("  limit rate over %d bytes/second burst 64 kbytes counter drop", rate*125000)
			}
			if direction == "up" {
				newTCP(w, c, "")
				w("  accept")
			} else {
				w("  ct state established,related accept")
				// IPv4 SSH allowlists must never be bypassed by a second address family.
				w("  tcp dport %d counter drop", s.GuestSSH)
				for _, proto := range []string{"tcp", "udp"} {
					if s.Protocol == "both" || s.Protocol == proto {
						w("  %s dport %d-%d accept", proto, lo, hi)
					}
				}
				w("  counter drop")
			}
			w(" }")
		}
	}
	w(" chain guests { type filter hook forward priority -5; policy accept;")
	if len(s.Guard.Deny6)+len(s.Guard.Deny) > 512 {
		return errors.New("combined deny limit exceeded")
	}
	for _, raw := range s.Guard.Deny6 {
		p, e := netip.ParsePrefix(raw)
		if e != nil || !p.Addr().Is6() || p.Bits() != 128 || p.String() != raw ||
			p.Addr().As16()[0]>>5 != 1 || pool.Contains(p.Addr()) {
			return errors.New("invalid IPv6 deny endpoint")
		}
		w("  iifname %q oifname %q ip6 saddr %s counter drop", c.WAN, c.LAN, p.Addr())
		w("  iifname %q oifname %q ip6 daddr %s counter drop", c.LAN, c.WAN, p.Addr())
	}
	if s.Guard.SMTP {
		w("  iifname %q oifname %q ct direction original tcp dport 25 counter drop", c.LAN, c.WAN)
	}
	for _, l := range s.Leases {
		ips := s.Guard.IPv6[l.IP]
		if len(ips) == 0 {
			continue
		}
		for _, raw := range ips {
			a, _ := netip.ParseAddr(raw)
			w("  iifname %q oifname %q ip6 saddr %s jump up_%d", c.LAN, c.WAN, a, l.Slot)
			w("  iifname %q oifname %q ip6 daddr %s jump down_%d", c.WAN, c.LAN, a, l.Slot)
		}
	}
	w("  iifname %q counter drop", c.LAN)
	w("  oifname %q counter drop", c.LAN)
	w(" }")
	w("}")
	return nil
}
