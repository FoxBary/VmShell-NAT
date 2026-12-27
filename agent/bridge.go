package main

import (
	"crypto/sha256"
	"encoding/hex"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

func bridgeStatus(root string, c Config, read func(string, string) (string, error)) string {
	path := filepath.Join(root, "etc/cloudnat/guests.json")
	st, e := os.Lstat(path)
	if os.IsNotExist(e) {
		return "missing"
	}
	if e != nil || !st.Mode().IsRegular() || st.Mode().Perm()&0022 != 0 || st.Size() > 65536 {
		return "invalid"
	}
	data, e := os.ReadFile(path)
	var g topology
	if e != nil || decode(data, &g) != nil || g.Node != c.Node {
		return "invalid"
	}
	if g.BridgeDigest == "" {
		return "unverified"
	}
	now := time.Now().Unix()
	if g.Generated < now-180 || g.Generated > now+5 {
		return "stale"
	}
	if !tapName.MatchString(c.LAN) || len(g.Guests) == 0 || len(g.Guests) > c.Slots {
		return "invalid"
	}
	base := filepath.Join(root, "sys/class/net")
	ports, err := os.ReadDir(filepath.Join(base, c.LAN, "brif"))
	if err != nil || len(ports) != len(g.Guests) {
		return "ports-changed"
	}
	seen := map[string]bool{}
	for _, guest := range g.Guests {
		if seen[guest.Tap] || !tapName.MatchString(guest.Tap) || guest.Index <= 0 {
			return "invalid"
		}
		seen[guest.Tap] = true
		idx, e := os.ReadFile(filepath.Join(base, guest.Tap, "ifindex"))
		if e != nil || strings.TrimSpace(string(idx)) != strconv.Itoa(guest.Index) {
			return "ports-changed"
		}
		isolated, e := os.ReadFile(filepath.Join(base, c.LAN, "brif", guest.Tap, "isolated"))
		if e != nil || strings.TrimSpace(string(isolated)) != "1" {
			return "isolation-lost"
		}
	}
	name := "cloudnat_l2_" + hex.EncodeToString([]byte(c.LAN))
	raw, e := read("bridge", name)
	if e != nil || !strings.HasPrefix(raw, "table bridge "+name+" {") {
		return "unreadable"
	}
	sum := sha256.Sum256([]byte(packetCounts.ReplaceAllString(raw, "counter")))
	if hex.EncodeToString(sum[:]) != g.BridgeDigest {
		return "changed"
	}
	return "matched"
}
