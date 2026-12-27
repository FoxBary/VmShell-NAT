package main

import (
	"os"
	"path/filepath"
	"testing"
)

func TestMetrics(t *testing.T) {
	d := t.TempDir()
	for path, body := range map[string]string{
		"proc/meminfo":                           "MemAvailable: 100 kB\nMemTotal: 500 kB",
		"proc/loadavg":                           "1.09 0.95 1.00 1/5 456",
		"proc/stat":                              "cpu  10 20 30 40 50 60 70 80 90 100\ncpu0 1 1",
		"sys/class/net/eth0/statistics/rx_bytes": "1234\n",
		"proc/sys/net/netfilter/nf_conntrack_count": "0",
	} {
		p := filepath.Join(d, path)
		if err := os.MkdirAll(filepath.Dir(p), 0700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(body), 0600); err != nil {
			t.Fatal(err)
		}
	}
	m := collectMetrics(d, "eth0")
	for k, v := range map[string]int64{"cpu_ticks": 360, "idle_ticks": 90, "load100": 109, "mem_total": 500, "mem_available": 100, "rx_bytes": 1234, "ct_count": 0} {
		if m[k] != v {
			t.Fatal(m)
		}
	}
	if _, ok := m["tx_bytes"]; ok {
		t.Fatal("missing counter reported")
	}
}
