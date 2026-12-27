package main

import (
	"os"
	"strings"
	"testing"
	"time"
)

func TestFlows(t *testing.T) {
	c, s := fixture()
	c.FlowSamples = true
	if _, e := render(c, s); e == nil {
		t.Fatal("missing fence")
	}
	c.SessionFence = true
	s.Guard.Epochs = map[string]uint32{"10.100.1.2": 42}
	line := "ipv4 2 tcp 6 120 ESTABLISHED src=10.100.1.2 dst=198.51.100.2 sport=8000 dport=443 packets=1 src=198.51.100.2 dst=203.0.113.20 sport=443 dport=9000 [ASSURED] mark=42 use=1"
	row := outbound(line, c, s)
	if len(row) != 7 || row[6] != uint64(9000) {
		t.Fatal(row)
	}
	for old, newValue := range map[string]string{"mark=42": "mark=8", "203.0.113.20": "203.0.113.10", "ESTABLISHED": "SYN_SENT", "[ASSURED]": "[UNREPLIED]", "dport=9000": "dport=99999", "sport=443": "sport=22"} {
		if outbound(strings.Replace(line, old, newValue, 1), c, s) != nil {
			t.Fatal(old)
		}
	}
	rows, status := sampleFlows(strings.NewReader(strings.Repeat(line+"\n", 101)), c, s)
	if len(rows) != 96 || status != "partial" {
		t.Fatal(status)
	}
}

func TestLabFlow(t *testing.T) {
	if os.Getenv("CLOUDNAT_FLOW_LAB") != "1" {
		t.Skip("requires tests/netlab.sh")
	}
	ns, _ := os.Readlink("/proc/self/ns/net")
	host, _ := os.Readlink("/proc/1/ns/net")
	if ns == "" || host == "" || ns == host {
		t.Fatal("requires isolated netns")
	}
	var c Config
	cfg, e := os.ReadFile("node.json")
	if e != nil || decode(cfg, &c) != nil {
		t.Fatal("config")
	}
	raw, e := os.ReadFile("active.json")
	if e != nil {
		t.Fatal(e)
	}
	snap, e := verify(c, raw, time.Now().Unix())
	if e != nil {
		t.Fatal(e)
	}
	c.FlowSamples = true
	m := map[string]any{}
	attachFlows(m, c, snap)
	if m["flow_status"] != "sampled" {
		t.Fatal(m["flow_status"])
	}
	for _, r := range m["flows"].([][]any) {
		if r[0] == "udp" && r[1] == "10.100.1.2" && r[3] == "203.0.113.50" && r[5] == uint64(8080) {
			return
		}
	}
	t.Fatal("missing test flow")
}

func TestSlotEgress(t *testing.T) {
	c, s := fixture()
	c.SlotEgress = []string{"203.0.113.21"}
	if _, err := render(c, s); err == nil {
		t.Fatal("missing signed binding")
	}
	s.Guard.SlotEgress = []string{"203.0.113.21"}
	rules, err := render(c, s)
	if err != nil || !strings.Contains(rules, "saddr 10.100.1.2 snat to 203.0.113.21") || !strings.Contains(rules, "saddr 10.100.1.51 snat to 203.0.113.20") {
		t.Fatal("incorrect slot NAT", err)
	}
	s.Guard.Epochs = map[string]uint32{"10.100.1.2": 42}
	line := "ipv4 2 tcp 6 120 ESTABLISHED src=10.100.1.2 dst=198.51.100.2 sport=8000 dport=443 packets=1 src=198.51.100.2 dst=203.0.113.21 sport=443 dport=9000 [ASSURED] mark=42 use=1"
	if outbound(line, c, s) == nil || outbound(strings.Replace(line, "113.21", "113.20", 1), c, s) != nil {
		t.Fatal("wrong egress sampled")
	}
	s.Guard.Epochs = nil
	for _, bad := range []string{"203.0.113.22", c.Ingress, "10.100.1.22", "::1", "127.0.0.1"} {
		s.Guard.SlotEgress[0] = bad
		if bad != "203.0.113.22" {
			c.SlotEgress[0] = bad
		}
		if _, err := render(c, s); err == nil {
			t.Fatal("accepted", bad)
		}
	}
}

func TestFallback(t *testing.T) {
	c, s := fixture()
	c.SlotEgress = []string{"203.0.113.21"}
	s.Guard.SlotEgress = c.SlotEgress
	s.Guard.Fallback = []string{"203.0.113.21"}
	if _, err := render(c, s); err == nil {
		t.Fatal("disabled fallback accepted")
	}
	c.AllowFallback = true
	rules, err := render(c, s)
	if err != nil || !strings.Contains(rules, "saddr 10.100.1.2 snat to 203.0.113.20") {
		t.Fatal(err)
	}
	for _, bad := range [][]string{{c.Ingress}, {c.Egress}, {"203.0.113.21", "203.0.113.21"}} {
		s.Guard.Fallback = bad
		if _, err := render(c, s); err == nil {
			t.Fatal(bad)
		}
	}
	s.Guard.Fallback = nil
	s.Guard.Epochs = map[string]uint32{"10.100.1.2": 42}
	for _, ip := range []string{"203.0.113.21", c.Egress} {
		line := "ipv4 2 tcp 6 120 ESTABLISHED src=10.100.1.2 dst=198.51.100.2 sport=8000 dport=443 packets=1 src=198.51.100.2 dst=" + ip + " sport=443 dport=9000 [ASSURED] mark=42 use=1"
		if row := outbound(line, c, s); len(row) != 8 || row[7] != ip {
			t.Fatal(row)
		}
	}
}
