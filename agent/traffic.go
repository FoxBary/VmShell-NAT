package main

import (
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

type binding struct {
	VMID, IP, Tap string
	Index         int
}
type topology struct {
	Generated    int64
	Node         string
	Guests       []binding
	BridgeDigest string
}
type counters struct {
	VMID  string `json:"vmid"`
	IP    string `json:"ip"`
	Index int    `json:"index"`
	Up    int64  `json:"up"`
	Down  int64  `json:"down"`
}

var vmName = regexp.MustCompile("^kvm[1-9][0-9]{0,15}$")
var tapName = regexp.MustCompile("^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$")

// Use the host view of a tap: RX is guest upload, TX is guest download.
func traffic(root string, c Config, s Snapshot) []counters {
	path := filepath.Join(root, "etc/cloudnat/guests.json")
	st, err := os.Lstat(path)
	if err != nil || !st.Mode().IsRegular() || st.Mode().Perm()&0022 != 0 || st.Size() > 65536 {
		return nil
	}
	data, err := os.ReadFile(path)
	var t topology
	now := time.Now().Unix()
	if err != nil || decode(data, &t) != nil || t.Node != c.Node || t.Generated < now-180 || t.Generated > now+5 || len(t.Guests) > 253 {
		return nil
	}
	seen := map[string]bool{}
	active := map[string]bool{}
	for _, l := range s.Leases {
		active[l.IP] = true
	}
	var rows []counters
	for _, b := range t.Guests {
		if !vmName.MatchString(b.VMID) || !tapName.MatchString(b.Tap) || b.Tap == c.WAN || b.Tap == c.LAN || b.Index <= 0 {
			return nil
		}
		for _, k := range []string{"vm/" + b.VMID, "ip/" + b.IP, "dev/" + b.Tap, "index/" + strconv.Itoa(b.Index)} {
			if seen[k] {
				return nil
			}
			seen[k] = true
		}
		if !active[b.IP] {
			continue
		}
		base := filepath.Join(root, "sys/class/net", b.Tap)
		read := func(name string) int64 {
			raw, e := os.ReadFile(filepath.Join(base, name))
			if e != nil {
				return -1
			}
			v, e := strconv.ParseInt(strings.TrimSpace(string(raw)), 10, 64)
			if e != nil {
				return -1
			}
			return v
		}
		master, e := os.Readlink(filepath.Join(base, "master"))
		if e != nil || filepath.Base(master) != c.LAN || read("ifindex") != int64(b.Index) {
			continue
		}
		up, down := read("statistics/rx_bytes"), read("statistics/tx_bytes")
		if up < 0 || down < 0 || read("ifindex") != int64(b.Index) {
			continue
		}
		rows = append(rows, counters{b.VMID, b.IP, b.Index, up, down})
	}
	return rows
}
