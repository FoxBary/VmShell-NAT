package main

import (
	"bufio"
	"encoding/json"
	"io"
	"net/netip"
	"os"
	"strconv"
	"strings"
	"time"
)

// Sample answered IPv4 SNAT entries only. The kernel conntrack mark must
// match the current activation. Never collect socket payload or process data.
func outbound(line string, c Config, s Snapshot) []any {
	f := strings.Fields(line)
	if len(f) < 14 || f[0] != "ipv4" || (f[2] != "tcp" && f[2] != "udp") {
		return nil
	}
	if f[2] == "tcp" && f[5] != "ESTABLISHED" {
		return nil
	}
	var src, dst, sp, dp []string
	var mark string
	for _, part := range f {
		if part == "[UNREPLIED]" {
			return nil
		}
		k, v, _ := strings.Cut(part, "=")
		switch k {
		case "src":
			src = append(src, v)
		case "dst":
			dst = append(dst, v)
		case "sport":
			sp = append(sp, v)
		case "dport":
			dp = append(dp, v)
		case "mark":
			mark = v
		}
	}
	if len(src) != 2 || len(dst) != 2 || len(sp) != 2 || len(dp) != 2 || src[1] != dst[0] || dp[0] != sp[1] {
		return nil
	}
	if len(c.SlotEgress) == 0 {
		if dst[1] != c.Egress {
			return nil
		}
	} else {
		matched := false
		for _, lease := range s.Leases {
			if lease.IP == src[0] {
				matched = dst[1] == c.outlet(lease.Slot) || (c.AllowFallback && dst[1] == c.Egress)
				break
			}
		}
		if !matched {
			return nil
		}
	}
	peer, e := netip.ParseAddr(dst[0])
	if e != nil || !peer.Is4() || !peer.IsGlobalUnicast() {
		return nil
	}
	epoch := s.Guard.Epochs[src[0]]
	if epoch == 0 || mark != strconv.FormatUint(uint64(epoch), 10) {
		return nil
	}
	out := []any{f[2], src[0], epoch, dst[0]}
	for _, raw := range []string{sp[0], dp[0], dp[1]} {
		p, e := strconv.ParseUint(raw, 10, 16)
		if e != nil || p == 0 {
			return nil
		}
		out = append(out, p)
	}
	if c.AllowFallback {
		out = append(out, dst[1])
	}
	return out
}

func sampleFlows(r io.Reader, c Config, s Snapshot) ([][]any, string) {
	rows := make([][]any, 0, 96)
	scanner := bufio.NewScanner(io.LimitReader(r, 16<<20))
	deadline := time.Now().Add(750 * time.Millisecond)
	bytes := 0
	for scanner.Scan() {
		bytes += len(scanner.Bytes()) + 1
		if bytes >= 16<<20 || time.Now().After(deadline) {
			return rows, "partial"
		}
		if row := outbound(scanner.Text(), c, s); row != nil {
			if len(rows) == cap(rows) {
				return rows, "partial"
			}
			rows = append(rows, row)
		}
	}
	if scanner.Err() != nil {
		return rows, "partial"
	}
	return rows, "sampled"
}

func attachFlows(m map[string]any, c Config, s Snapshot) {
	if !c.FlowSamples {
		return
	}
	m["flow_status"] = "unavailable"
	f, e := os.Open("/proc/net/nf_conntrack")
	if e != nil {
		return
	}
	defer f.Close()
	rows, status := sampleFlows(f, c, s)
	m["flow_at"] = time.Now().Unix()
	m["flow_status"] = status
	m["flows"] = rows
	if data, err := json.Marshal(m); err != nil || len(data) > 64000 {
		delete(m, "flows")
		m["flow_status"] = "partial"
	}
}
