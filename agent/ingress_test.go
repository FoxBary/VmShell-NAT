package main

import (
	"strings"
	"testing"
)

func TestIngressBanks(t *testing.T) {
	c, s := fixture()
	c.Slots = 101
	c.SlotsPerIngress = 50
	c.ExtraIngress = []string{"203.0.113.11", "203.0.113.12"}
	s.Layout.Slots = 101
	s.Guard.SlotsPerIngress = 50
	s.Guard.ExtraIngress = append([]string{}, c.ExtraIngress...)
	s.Leases = append(s.Leases, Lease{50, "10.100.1.52", map[string]int{"tcp/10080": -1}, nil, 0}, Lease{100, "10.100.1.102", nil, nil, 0})
	rules, err := render(c, s)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"203.0.113.10 tcp dport 3001 dnat to 10.100.1.2:22", "203.0.113.11 tcp dport 3001 dnat to 10.100.1.52:22", "203.0.113.12 udp dport 10000-10999 dnat to 10.100.1.102", "203.0.113.11 ct direction original tcp dport 10080 counter drop"} {
		if !strings.Contains(rules, want) {
			t.Fatal(want)
		}
	}
	for _, bad := range []string{c.Ingress, c.Egress, "10.100.1.90", "203.0.113.11", "not-ip"} {
		c.ExtraIngress[1] = bad
		s.Guard.ExtraIngress[1] = bad
		if _, e := render(c, s); e == nil {
			t.Fatal(bad)
		}
	}
	c.ExtraIngress[1] = "203.0.113.12"
	if _, e := render(c, s); e == nil {
		t.Fatal("unsigned address")
	}
	s.Guard.ExtraIngress[1] = c.ExtraIngress[1]
	c.SlotsPerIngress = 55
	s.Guard.SlotsPerIngress = 55
	if _, e := render(c, s); e == nil {
		t.Fatal("bank count")
	}
}
