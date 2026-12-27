package main

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"
	"time"
)

func fixture() (Config, Snapshot) {
	c := Config{Node: "cn01", WAN: "eth0", LAN: "vmbr1", Ingress: "203.0.113.10", Egress: "203.0.113.20", Subnet: "10.100.1.0/24", Start: 10000, Size: 1000, Slots: 50, SSHStart: 3001}
	return c, Snapshot{22, 64, "both", 1, strings.Repeat("a", 64), Layout{c.Ingress, c.Egress, c.Subnet, c.SSHStart, c.Start, c.Size, c.Slots}, c.Node, time.Now().Unix(), []Lease{{0, "10.100.1.2", map[string]int{"tcp/10080": 80}, nil, 0}, {49, "10.100.1.51", nil, nil, 0}}, Guard{}}
}
func TestRules(t *testing.T) {
	c, s := fixture()
	r, err := render(c, s)
	if err != nil || !strings.Contains(r, "tcp dport 3050 dnat to 10.100.1.51:22") || !strings.Contains(r, "udp dport 59000-59999") || !strings.Contains(r, "snat to 203.0.113.20") || strings.Index(r, "tcp dport 10080 ") >= strings.Index(r, "tcp dport 10000-10999") {
		t.Fatal(err, r)
	}
	for _, l := range []Lease{{1, "10.100.1.2", nil, nil, 0}, {0, "10.100.1.3", nil, nil, 0}, {1, "10.100.2.2", nil, nil, 0}, {50, "10.100.1.3", nil, nil, 0}, {1, "10.100.1.3", map[string]int{"udp/10000": 22}, nil, 0}} {
		s.Leases[1] = l
		if _, err := render(c, s); err == nil {
			t.Fatal(l)
		}
	}
	c.Reserved = []int{10005}
	s.Leases = s.Leases[:1]
	if _, err := render(c, s); err == nil {
		t.Fatal("reserved")
	}
}
func TestSignature(t *testing.T) {
	c, s := fixture()
	pub, priv, _ := ed25519.GenerateKey(nil)
	c.PublicKey = base64.StdEncoding.EncodeToString(pub)
	data, _ := json.Marshal(s)
	env := Envelope{data, ed25519.Sign(priv, data)}
	raw, _ := json.Marshal(env)
	if _, e := verify(c, raw, s.Issued); e != nil {
		t.Fatal(e)
	}
	if _, e := verify(c, raw, s.Issued+181); e == nil {
		t.Fatal("expired")
	}
	c.Start++
	if _, e := verify(c, raw, s.Issued); e == nil {
		t.Fatal("layout mismatch")
	}
	c.Start--
	env.Signature[0] ^= 1
	raw, _ = json.Marshal(env)
	if _, e := verify(c, raw, s.Issued); e == nil {
		t.Fatal("tamper")
	}
}

func TestRevisionFence(t *testing.T) {
	_, s := fixture()
	dir := t.TempDir()
	calls := 0
	apply := func(string) error { calls++; return nil }
	if e := install(s, "rules", dir, apply); e != nil {
		t.Fatal(e)
	}
	s.Revision = 2
	if e := install(s, "rules", dir, apply); e != nil {
		t.Fatal(e)
	}
	if e := install(s, "rules", dir, apply); e != nil {
		t.Fatal(e)
	}
	s.Digest = strings.Repeat("b", 64)
	if install(s, "rules", dir, apply) == nil {
		t.Fatal("conflict accepted")
	}
	s.Revision = 1
	if install(s, "rules", dir, apply) == nil || calls != 3 {
		t.Fatal("rollback accepted")
	}
}

func TestPolicy(t *testing.T) {
	c, s := fixture()
	s.Protocol = "tcp"
	s.GuestSSH = 2222
	r, e := render(c, s)
	if e != nil || !strings.Contains(r, "10.100.1.2:2222") || strings.Contains(r, "udp dport") {
		t.Fatal(e, r)
	}
	s.Protocol = "udp"
	if _, e = render(c, s); e == nil {
		t.Fatal("tcp override on udp-only lease")
	}
}

func TestIsolatedLab(t *testing.T) {
	c, s := fixture()
	out, e := labRules(c, s)
	if e != nil || !strings.Contains(out, "--dport 10000:10999") || !strings.Contains(out, "--to-source 203.0.113.20") || strings.Index(out, "--dport 10080 ") < 0 || strings.Index(out, "--dport 10080 ") > strings.Index(out, "--dport 10000:10999") {
		t.Fatal(e, out)
	}
	s.Leases[1].Slot = 0
	if _, err := labRules(c, s); err == nil {
		t.Fatal("duplicate slot")
	}
}

func TestPrivateRulesFile(t *testing.T) {
	for _, fail := range []bool{false, true} {
		var path string
		calls := 0
		e := applyFile("sample", func(args ...string) error {
			calls++
			name := args[len(args)-1]
			if calls == 1 {
				path = name
				if args[0] != "-c" {
					t.Fatal("no precheck")
				}
			} else if name != path || args[0] != "-f" {
				t.Fatal("different file")
			}
			info, err := os.Stat(name)
			if err != nil || info.Mode().Perm() != 0600 {
				t.Fatal(err)
			}
			if data, err := os.ReadFile(name); err != nil || string(data) != "sample" {
				t.Fatal(err)
			}
			if fail {
				return errors.New("rejected")
			}
			return nil
		})
		if (fail && (e == nil || calls != 1)) || (!fail && (e != nil || calls != 2)) {
			t.Fatal(e, calls)
		}
		if _, err := os.Stat(path); !os.IsNotExist(err) {
			t.Fatal("stale file")
		}
	}
}

func TestPlanIsolation(t *testing.T) {
	c, s := fixture()
	s.Leases[0].Ports = 200
	nft, err := render(c, s)
	if err != nil || !strings.Contains(nft, "udp dport 10000-10199 ") || strings.Contains(nft, "10000-10999") {
		t.Fatal(nft, err)
	}
	lab, err := labRules(c, s)
	if err != nil || !strings.Contains(lab, "10000:10199") {
		t.Fatal(lab, err)
	}
	for _, n := range []int{-1, 1001, 80} {
		s.Leases[0].Ports = n
		if _, err := render(c, s); err == nil {
			t.Fatal("invalid width or override", n)
		}
	}
}

func TestGuardInput(t *testing.T) {
	c, s := fixture()
	for _, bad := range []string{"0.0.0.0/0", "192.0.2.2/24", "::1/128", "192.0.2.3/32;"} {
		s.Guard.Deny = []string{bad}
		if _, err := render(c, s); err == nil {
			t.Fatal(bad)
		}
		s.Guard.Deny = nil
		s.Leases[0].Sources = []string{bad}
		if _, err := render(c, s); err == nil {
			t.Fatal(bad)
		}
		s.Leases[0].Sources = nil
	}
}

func TestBandwidth(t *testing.T) {
	c, s := fixture()
	s.Guard.Rates = map[string]int{"10.100.1.2": 50}
	out, e := render(c, s)
	if e != nil || strings.Count(out, "limit rate over 6250000 bytes/second") != 2 {
		t.Fatal(e, out)
	}
	if _, e = labRules(c, s); e == nil {
		t.Fatal("lab renderer silently dropped bandwidth policy")
	}
	for _, rates := range []map[string]int{{"10.100.1.5": 1}, {"10.100.1.2": 10001}, {"10.100.1.2": 0}} {
		s.Guard.Rates = rates
		if _, e = render(c, s); e == nil {
			t.Fatal("unexpected rate accepted")
		}
	}
}

func TestRouted6(t *testing.T) {
	c, s := fixture()
	c.Routed6 = "2001:db8:1::/64"
	ip := s.Leases[0].IP
	s.Guard.IPv6 = map[string][]string{ip: {"2001:db8:1::2"}}
	r, err := render(c, s)
	if err != nil || !strings.Contains(r, "ip6 daddr 2001:db8:1::2 jump down_0") {
		t.Fatal(err, r)
	}
	for _, list := range [][]string{{"2001:db8:2::1"}, {"2001:db8:1::2", "2001:db8:1::02"}, {"::1"}, {"2001:db8:1::"}} {
		s.Guard.IPv6[ip] = list
		if _, e := render(c, s); e == nil {
			t.Fatal(list)
		}
	}
}

func TestEpochFence(t *testing.T) {
	c, s := fixture()
	c.SessionFence = true
	if _, e := render(c, s); e == nil {
		t.Fatal("missing epochs")
	}
	s.Guard.Epochs = map[string]uint32{"10.100.1.2": 1, "10.100.1.51": 1}
	if _, e := render(c, s); e == nil {
		t.Fatal("reused epoch")
	}
	s.Guard.Epochs["10.100.1.51"] = 2
	r, e := render(c, s)
	if e != nil || strings.Count(r, "jump fence_") != 4 || !strings.Contains(r, "ct mark != 2 counter drop") {
		t.Fatal(e, r)
	}
	c.SessionFence = false
	if _, e := render(c, s); e == nil {
		t.Fatal("agent opt-in missing")
	}
}

func TestRiskIPv6(t *testing.T) {
	c, s := fixture()
	s.Guard.Deny6 = []string{"2001:db8:2::2/128"}
	if _, e := render(c, s); e == nil {
		t.Fatal("no local route")
	}
	c.Routed6 = "2001:db8:1::/64"
	s.Guard.IPv6 = map[string][]string{s.Leases[0].IP: {"2001:db8:1::2"}}
	r, e := render(c, s)
	if e != nil {
		t.Fatal(e)
	}
	for _, k := range []string{"saddr", "daddr"} {
		drop := strings.Index(r, "ip6 "+k+" 2001:db8:2::2 counter drop")
		if drop < 0 || drop > strings.Index(r, "ip6 saddr 2001:db8:1::2 jump") {
			t.Fatal(r)
		}
	}
	for _, bad := range []string{"::1/128", "2001:db8:1::2/128", "2001:db8:2::/64", "fd11::/128", "invalid"} {
		s.Guard.Deny6 = []string{bad}
		if _, e := render(c, s); e == nil {
			t.Fatal(bad)
		}
	}
}

func TestClosedPorts(t *testing.T) {
	c, s := fixture()
	s.Leases[0].Maps = map[string]int{"tcp/10000": -1, "udp/10999": -1}
	nft, e := render(c, s)
	if e != nil || !strings.Contains(nft, "hook prerouting priority -110") || strings.Count(nft, "ct direction original tcp dport 10000 counter drop") != 1 || !strings.Contains(nft, "ct direction original udp dport 10999 counter drop") || strings.Contains(nft, ":-1") || !strings.Contains(nft, "tcp dport 3001 dnat") {
		t.Fatal(e, nft)
	}
	lab, e := labRules(c, s)
	if e != nil || !strings.Contains(lab, "--dport 10000 -m conntrack --ctdir ORIGINAL -j DROP") || strings.Contains(lab, ":-1") {
		t.Fatal(e, lab)
	}
	for _, k := range []string{"tcp/3001", "tcp/11000", "udp/9999", "icmp/10000"} {
		s.Leases[0].Maps = map[string]int{k: -1}
		if _, err := render(c, s); err == nil {
			t.Fatal("invalid port", k)
		}
	}
}
