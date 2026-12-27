package main

import (
	"errors"
	"net/netip"
	"slices"
)

// Lease identity stays global. Only external port offsets repeat per address.
func (c Config) ingressWidth() int {
	if c.SlotsPerIngress == 0 {
		return c.Slots
	}
	return c.SlotsPerIngress
}
func (c Config) offset(slot int) int { return slot % c.ingressWidth() }
func (c Config) inlet(slot int) string {
	bank := slot / c.ingressWidth()
	if bank == 0 {
		return c.Ingress
	}
	return c.ExtraIngress[bank-1]
}
func (c Config) isInlet(ip string) bool {
	return ip == c.Ingress || slices.Contains(c.ExtraIngress, ip)
}
func (c Config) validateInlets(g Guard, prefix netip.Prefix) error {
	width := c.ingressWidth()
	if width < 1 || width > c.Slots || (c.Slots-1)/width != len(c.ExtraIngress) ||
		(len(c.ExtraIngress) == 0 && c.SlotsPerIngress != 0) || c.SlotsPerIngress != g.SlotsPerIngress ||
		!slices.Equal(c.ExtraIngress, g.ExtraIngress) {
		return errors.New("ingress profile mismatch")
	}
	seen := map[string]bool{c.Ingress: true, c.Egress: true}
	for _, raw := range c.ExtraIngress {
		a, err := netip.ParseAddr(raw)
		if err != nil || !a.Is4() || !a.IsGlobalUnicast() || a.As4()[0] == 0 || prefix.Contains(a) || seen[raw] || slices.Contains(c.SlotEgress, raw) || slices.Contains(c.EchoPeers, raw) {
			return errors.New("invalid extra ingress")
		}
		seen[raw] = true
	}
	return nil
}
