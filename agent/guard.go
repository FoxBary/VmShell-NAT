package main

import (
	"errors"
	"fmt"
	"net/netip"
)

type Guard struct {
	ExtraIngress    []string
	SlotsPerIngress int
	Fallback        []string
	SlotEgress      []string
	Epochs          map[string]uint32
	IPv6            map[string][]string
	Deny            []string
	Deny6           []string
	SMTP            bool
	Rates           map[string]int
}

func checkNetworks(nets []string, max int) error {
	if len(nets) > max {
		return errors.New("network list too large")
	}
	for _, s := range nets {
		p, err := netip.ParsePrefix(s)
		if err != nil || !p.Addr().Is4() || p.Bits() == 0 || p.Masked().String() != s {
			return errors.New("invalid IPv4 prefix")
		}
	}
	return nil
}

func guardChains(w func(string, ...any), c Config, s Snapshot) error {
	if c.FlowSamples && !c.SessionFence {
		return errors.New("flow samples require session fence")
	}
	if err := localBoundary(w, c, s); err != nil {
		return err
	}
	if err := checkEpochs(c, s); err != nil {
		return err
	}
	active := map[string]bool{}
	for _, l := range s.Leases {
		active[l.IP] = true
	}
	for ip, rate := range s.Guard.Rates {
		if !active[ip] || rate < 1 || rate > 10000 {
			return errors.New("invalid lease rate")
		}
	}
	if err := checkNetworks(s.Guard.Deny, 512); err != nil {
		return err
	}
	for _, l := range s.Leases {
		if err := checkNetworks(l.Sources, 16); err != nil {
			return err
		}
		if len(l.Sources) == 0 {
			continue
		}
		w(" chain ssh_%d {", l.Slot)
		for _, p := range l.Sources {
			w("  ip saddr %s return", p)
		}
		w("  counter drop")
		w(" }")
	}
	if c.SessionFence {
		for _, l := range s.Leases {
			w(" chain fence_%d {", l.Slot)
			epochRules(w, s.Guard.Epochs[l.IP])
			w(" }")
		}
	}
	w(" chain guests { type filter hook forward priority -5; policy accept;")
	for _, p := range s.Guard.Deny {
		w("  iifname %q oifname %q ip saddr %s counter drop", c.WAN, c.LAN, p)
		w("  iifname %q oifname %q ip daddr %s counter drop", c.LAN, c.WAN, p)
	}
	if s.Guard.SMTP {
		w("  iifname %q oifname %q ct direction original tcp dport 25 counter drop", c.LAN, c.WAN)
	}
	for _, l := range s.Leases {
		if c.SessionFence {
			w("  iifname %q oifname %q ip saddr %s jump fence_%d", c.LAN, c.WAN, l.IP, l.Slot)
			w("  iifname %q oifname %q ip daddr %s jump fence_%d", c.WAN, c.LAN, l.IP, l.Slot)
		}
		newTCP(w, c, fmt.Sprintf("iifname %q oifname %q ip saddr %s ", c.LAN, c.WAN, l.IP))
		if rate := s.Guard.Rates[l.IP]; rate > 0 {
			w("  iifname %q oifname %q ip saddr %s limit rate over %d bytes/second burst 64 kbytes counter drop", c.LAN, c.WAN, l.IP, rate*125000)
			w("  iifname %q oifname %q ip daddr %s limit rate over %d bytes/second burst 64 kbytes counter drop", c.WAN, c.LAN, l.IP, rate*125000)
		}
		if len(l.Sources) > 0 {
			w("  iifname %q oifname %q ip daddr %s ct direction original tcp dport %d jump ssh_%d", c.WAN, c.LAN, l.IP, s.GuestSSH, l.Slot)
		}
	}
	return nil
}
