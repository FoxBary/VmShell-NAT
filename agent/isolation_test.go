package main

import (
	"strings"
	"testing"
)

func TestGatewayIsolation(t *testing.T) {
	c, s := fixture()
	c.GatewayDNS = true
	if _, e := render(c, s); e == nil {
		t.Fatal("exception without boundary")
	}
	c.IsolateGateway = true
	c.GatewayNTP = true
	c.MaxNewTCP = 10001
	if _, e := render(c, s); e == nil {
		t.Fatal("invalid limit")
	}
	c.MaxNewTCP = 20
	r, e := render(c, s)
	if e != nil {
		t.Fatal(e)
	}
	if strings.Count(r, "limit rate over 20/second") != 2 || strings.Count(r, "ip daddr 10.100.1.1 udp dport 123 accept") != 2 || strings.Count(r, "hook input") != 2 || strings.Contains(r, "ip daddr 203.0.113.10 udp dport 53 accept") {
		t.Fatal(r)
	}
	if _, e := labRules(c, s); e == nil {
		t.Fatal("unsupported backend silently accepted")
	}
	c.Routed6 = "2001:db8:1::/64"
	s.Guard.IPv6 = map[string][]string{"10.100.1.2": {"2001:db8:1::2", "2001:db8:1::3"}}
	r, e = render(c, s)
	if e != nil || strings.Count(r, "limit rate over 20/second") != 3 {
		t.Fatal(e, r)
	}
	s.Leases = []Lease{}
	s.Guard.IPv6 = nil
	r, e = render(c, s)
	if e != nil || strings.Contains(r, "dport 53 accept") || strings.Count(r, "hook input") != 2 {
		t.Fatal(e, r)
	}
}
