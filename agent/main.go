package main

import (
	"bytes"
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"net/netip"
	"os"
	"os/exec"
	"regexp"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"time"
)

type Config struct {
	ExtraIngress                                       []string
	SlotsPerIngress                                    int
	EchoPeers                                          []string
	AllowFallback                                      bool
	SlotEgress                                         []string
	FlowSamples                                        bool
	IsolateGateway, GatewayDNS, GatewayNTP             bool
	MaxNewTCP                                          int
	SessionFence                                       bool
	Routed6                                            string
	MaxAge                                             int
	ClockSkew                                          *int
	Node, PublicKey, WAN, LAN, Ingress, Egress, Subnet string
	Start, Size, Slots, SSHStart                       int
	Reserved                                           []int
}
type Lease struct {
	Slot    int
	IP      string
	Maps    map[string]int
	Sources []string
	Ports   int `json:"ports,omitempty"`
}

func (l Lease) width(c Config) int {
	if l.Ports == 0 {
		return c.Size
	}
	return l.Ports
}

type Layout struct {
	Ingress, Egress, Subnet      string
	SSHStart, Start, Size, Slots int
}
type Snapshot struct {
	GuestSSH, MaxMaps int
	Protocol          string
	Revision          int64
	Digest            string
	Layout            Layout
	Node              string
	Issued            int64
	Leases            []Lease
	Guard             Guard
}
type Envelope struct{ Payload, Signature []byte }

func decode(data []byte, v any) error {
	d := json.NewDecoder(bytes.NewReader(data))
	d.DisallowUnknownFields()
	if err := d.Decode(v); err != nil {
		return err
	}
	if d.Decode(new(any)) != io.EOF {
		return errors.New("trailing JSON")
	}
	return nil
}
func verify(c Config, raw []byte, now int64) (Snapshot, error) {
	var env Envelope
	var s Snapshot
	key, err := base64.StdEncoding.DecodeString(c.PublicKey)
	if err != nil || len(key) != ed25519.PublicKeySize || decode(raw, &env) != nil || !ed25519.Verify(key, env.Payload, env.Signature) {
		return s, errors.New("invalid signature")
	}
	age, skew := c.MaxAge, 15
	if age == 0 {
		age = 180
	}
	if c.ClockSkew != nil {
		skew = *c.ClockSkew
	}
	if age < 30 || age > 300 || skew < 0 || skew > 30 {
		return s, errors.New("invalid clock limits")
	}
	if decode(env.Payload, &s) != nil || s.Node != c.Node || s.Layout != (Layout{c.Ingress, c.Egress, c.Subnet, c.SSHStart, c.Start, c.Size, c.Slots}) || s.Issued < now-int64(age) || s.Issued > now+int64(skew) || s.Leases == nil {
		return s, errors.New("invalid node, payload or timestamp")
	}
	return s, nil
}

func (c Config) outlet(slot int) string {
	if slot >= 0 && slot < len(c.SlotEgress) {
		return c.SlotEgress[slot]
	}
	return c.Egress
}

func (c Config) activeOutlet(s Snapshot, slot int) string {
	ip := c.outlet(slot)
	for _, failed := range s.Guard.Fallback {
		if ip == failed {
			return c.Egress
		}
	}
	return ip
}

func render(c Config, s Snapshot) (string, error) {
	if s.GuestSSH < 1 || s.GuestSSH > 65535 || s.MaxMaps < 0 || s.MaxMaps > 64 || (s.Protocol != "both" && s.Protocol != "tcp" && s.Protocol != "udp") {
		return "", errors.New("invalid forwarding policy")
	}
	valid := regexp.MustCompile("^[a-zA-Z0-9_.-]{1,15}$")
	prefix, err := netip.ParsePrefix(c.Subnet)
	a, ea := netip.ParseAddr(c.Ingress)
	b, eb := netip.ParseAddr(c.Egress)
	if err != nil || !prefix.Addr().Is4() || !prefix.Addr().IsPrivate() || prefix.Bits() != 24 || prefix != prefix.Masked() ||
		ea != nil || eb != nil || !a.Is4() || !b.Is4() || !a.IsGlobalUnicast() || !b.IsGlobalUnicast() || prefix.Contains(a) || prefix.Contains(b) || a == b ||
		!valid.MatchString(c.LAN) || !valid.MatchString(c.WAN) || c.LAN == c.WAN ||
		c.Slots < 1 || c.Slots > 253 || c.Size < 1 || c.Size > 65535 || c.SSHStart < 1024 || c.SSHStart > 65535 ||
		c.validateInlets(s.Guard, prefix) != nil || c.Start < c.SSHStart+c.ingressWidth() || c.Start > 65535 || c.Start+c.Size*c.ingressWidth() > 65536 {
		return "", errors.New("unsafe local layout")
	}
	if len(c.SlotEgress) > c.Slots || len(s.Guard.SlotEgress) != len(c.SlotEgress) {
		return "", errors.New("egress profile mismatch")
	}
	for i, raw := range c.SlotEgress {
		ip, e := netip.ParseAddr(raw)
		if e != nil || !ip.Is4() || !ip.IsGlobalUnicast() || ip.As4()[0] == 0 || prefix.Contains(ip) || ip == a || raw != s.Guard.SlotEgress[i] {
			return "", errors.New("invalid or unapproved slot egress")
		}
	}
	seenFallback := map[string]bool{}
	for _, ip := range s.Guard.Fallback {
		found := false
		for _, assigned := range c.SlotEgress {
			if ip == assigned {
				found = true
				break
			}
		}
		if !c.AllowFallback || !found || ip == c.Egress || seenFallback[ip] {
			return "", errors.New("unapproved egress failover")
		}
		seenFallback[ip] = true
	}
	var out strings.Builder
	w := func(format string, v ...any) { fmt.Fprintf(&out, format+"\n", v...) }
	w("add table ip cloudnat")
	w("delete table ip cloudnat")
	w("table ip cloudnat {")
	var closed []string
	w(" chain inbound { type nat hook prerouting priority -101; policy accept;")
	seen := map[int]bool{}
	ips := map[string]bool{}
	for _, l := range s.Leases {
		ip, e := netip.ParseAddr(l.IP)
		if e != nil || !prefix.Contains(ip) || ip.As4()[3] < 2 || ip.As4()[3] == 255 || ips[l.IP] || seen[l.Slot] || l.Slot < 0 || l.Slot >= c.Slots || len(l.Maps) > s.MaxMaps {
			return "", errors.New("invalid or duplicate guest")
		}
		seen[l.Slot] = true
		ips[l.IP] = true
		ssh, lo := c.SSHStart+c.offset(l.Slot), c.Start+c.offset(l.Slot)*c.Size
		if l.width(c) < 1 || l.width(c) > c.Size {
			return "", errors.New("invalid plan port count")
		}
		hi := lo + l.width(c) - 1
		for _, p := range c.Reserved {
			if p == ssh || p >= lo && p < lo+c.Size {
				return "", errors.New("reserved port conflict")
			}
		}
		in := fmt.Sprintf("  iifname %q ip daddr %s", c.WAN, c.inlet(l.Slot))
		w("%s tcp dport %d dnat to %s:%d", in, ssh, ip, s.GuestSSH)
		keys := []string{}
		for k := range l.Maps {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		for _, k := range keys {
			proto, str, _ := strings.Cut(k, "/")
			p, e := strconv.Atoi(str)
			dest := l.Maps[k]
			if e != nil || strconv.Itoa(p) != str || p < lo || p > hi || (dest != -1 && dest < 1) || dest > 65535 || (proto != "tcp" && proto != "udp") || (s.Protocol != "both" && s.Protocol != proto) {
				return "", errors.New("invalid override")
			}
			if dest == -1 {
				closed = append(closed, fmt.Sprintf("%s ct direction original %s dport %d counter drop", in, proto, p))
				continue
			}
			w("%s %s dport %d dnat to %s:%d", in, proto, p, ip, dest)
		}
		for _, proto := range []string{"tcp", "udp"} {
			if s.Protocol != "both" && proto != s.Protocol {
				continue
			}
			w("%s %s dport %d-%d dnat to %s", in, proto, lo, hi, ip)
		}
	}
	w(" }")
	if len(closed) > 0 {
		w(" chain closed_ports { type filter hook prerouting priority -110; policy accept;")
		for _, line := range closed {
			w("%s", line)
		}
		w(" }")
	}
	w(" chain outbound { type nat hook postrouting priority 99; policy accept;")
	for _, l := range s.Leases {
		w("  iifname %q oifname %q ip saddr %s snat to %s", c.LAN, c.WAN, l.IP, c.activeOutlet(s, l.Slot))
	}
	w(" }")
	if err := guardChains(w, c, s); err != nil {
		return "", err
	}
	for _, l := range s.Leases {
		w("  iifname %q oifname %q ip saddr %s accept", c.LAN, c.WAN, l.IP)
		w("  iifname %q oifname %q ip daddr %s ct state established,related accept", c.WAN, c.LAN, l.IP)
		w("  iifname %q oifname %q ip daddr %s ct status dnat accept", c.WAN, c.LAN, l.IP)
	}
	w("  iifname %q drop", c.LAN)
	w("  oifname %q drop", c.LAN)
	w(" }")
	w("}")
	if err := routedIPv6(w, c, s); err != nil {
		return "", err
	}
	return out.String(), nil
}
func run() error {
	config := flag.String("config", "node.json", "local node configuration")
	restore := flag.Bool("restore", false, "restore last verified rules at boot")
	pull := flag.String("pull", "", "mTLS connection configuration")
	apply := flag.Bool("apply", false, "apply in dedicated Linux lab only")
	lab := flag.Bool("lab-iptables", false, "print disposable namespace fixture only")
	probe := flag.Bool("probe-egress", false, "read-only HTTPS outlet checks")
	inventory := flag.Bool("inventory", false, "fetch signed node inventory only")
	preview := flag.Bool("preview-pull", false, "verify remote policy and print nft rules without applying or acknowledging")
	flag.Parse()
	if *preview && (*pull == "" || *apply || *lab || *restore || *probe || *inventory || flag.NArg() != 0) {
		return errors.New("preview requires -pull only")
	}
	if *lab && (*apply || *pull != "") {
		return errors.New("lab output cannot be applied by agent")
	}
	data, err := os.ReadFile(*config)
	if err != nil {
		return err
	}
	var c Config
	if err = decode(data, &c); err != nil {
		return err
	}
	if *preview {
		rules, err := previewPull(c, *pull)
		if err != nil {
			return err
		}
		_, err = fmt.Print(rules)
		return err
	}
	if *inventory {
		if *probe || *restore || *apply || *lab || *pull == "" || flag.NArg() != 0 {
			return errors.New("inventory requires -pull only")
		}
		var link Link
		data, e := os.ReadFile(*pull)
		if e != nil || decode(data, &link) != nil {
			return errors.New("invalid inventory link")
		}
		return fetchGuests(c, link, "/var/lib/cloudnat-inventory")
	}
	if *probe {
		if *restore || *lab || *apply || *pull != "" || flag.NArg() != 0 {
			return errors.New("probe mode cannot modify rules")
		}
		return preflight(c, os.Stdout, echoFrom)
	}
	if *restore {
		if *pull != "" || !*apply || runtime.GOOS != "linux" || os.Geteuid() != 0 {
			return errors.New("restore requires Linux root and -apply only")
		}
		return restoreSigned(c, "/var/lib/cloudnat-agent", nftApply)
	}
	if *pull != "" {
		if *apply {
			return pullOnce(c, *pull)
		}
		return errors.New("pull requires -apply")
	}
	raw, err := io.ReadAll(io.LimitReader(os.Stdin, 1048577))
	if err != nil || len(raw) > 1048576 {
		return errors.New("invalid input length")
	}
	snap, err := verify(c, raw, time.Now().Unix())
	if err != nil {
		return err
	}
	if *lab {
		text, e := labRules(c, snap)
		if e == nil {
			fmt.Print(text)
		}
		return e
	}
	rules, err := render(c, snap)
	if err != nil {
		return err
	}
	if !*apply {
		fmt.Print(rules)
		return nil
	}
	if runtime.GOOS != "linux" || os.Geteuid() != 0 {
		return errors.New("Linux root required")
	}
	return installSigned(c, snap, raw, rules, "/var/lib/cloudnat-agent", nftApply)
}
func nftApply(rules string) error {
	// nft 0.8 treats "-" as a literal filename. Both passes must read
	// the exact same private file and never change the system ruleset on error.
	return applyFile(rules, func(args ...string) error {
		cmd := exec.Command("/usr/sbin/nft", args...)
		cmd.Stderr = os.Stderr
		return cmd.Run()
	})
}
func applyFile(rules string, run func(...string) error) error {
	f, err := os.CreateTemp("", "cloudnat-*.nft")
	if err != nil {
		return err
	}
	defer os.Remove(f.Name())
	_, err = f.WriteString(rules)
	closeErr := f.Close()
	if err != nil {
		return err
	}
	if closeErr != nil {
		return closeErr
	}
	for _, args := range [][]string{{"-c", "-f", f.Name()}, {"-f", f.Name()}} {
		if err := run(args...); err != nil {
			return err
		}
	}
	return nil
}
func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}
