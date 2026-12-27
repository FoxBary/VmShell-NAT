package main

import (
	"os"
	"path/filepath"
	"strconv"
	"strings"
)

// Missing kernel counters are omitted, never treated as zero.
func collectMetrics(root, wan string) map[string]any {
	m := map[string]any{"wan": wan}
	read := func(name string) string {
		data, err := os.ReadFile(filepath.Join(root, name))
		if err != nil {
			return ""
		}
		return strings.TrimSpace(string(data))
	}
	put := func(name, value string) {
		if v, err := strconv.ParseInt(value, 10, 64); err == nil && v >= 0 {
			m[name] = v
		}
	}
	if boot := read("proc/sys/kernel/random/boot_id"); len(boot) == 36 {
		m["boot"] = boot
	}
	if filepath.Base(wan) == wan && wan != "." && wan != ".." {
		for _, key := range []string{"rx_bytes", "tx_bytes", "rx_dropped", "tx_dropped"} {
			put(key, read("sys/class/net/"+wan+"/statistics/"+key))
		}
	}
	for _, key := range []string{"count", "max"} {
		put("ct_"+key, read("proc/sys/net/netfilter/nf_conntrack_"+key))
	}
	for _, line := range strings.Split(read("proc/meminfo"), "\n") {
		f := strings.Fields(line)
		if len(f) != 3 || f[2] != "kB" {
			continue
		}
		switch f[0] {
		case "MemTotal:":
			put("mem_total", f[1])
		case "MemAvailable:":
			put("mem_available", f[1])
		}
	}
	if f := strings.Fields(read("proc/loadavg")); len(f) > 0 {
		if load, err := strconv.ParseFloat(f[0], 64); err == nil && load >= 0 && load < 1e8 {
			m["load100"] = int64(load*100 + 0.5)
		}
	}
	if f := strings.Fields(read("proc/stat")); len(f) >= 9 && f[0] == "cpu" {
		var total, idle int64
		for i, v := range f[1:9] {
			n, err := strconv.ParseInt(v, 10, 64)
			if err != nil || n < 0 {
				return m
			}
			total += n
			if i == 3 || i == 4 {
				idle += n
			}
		}
		m["cpu_ticks"] = total
		m["idle_ticks"] = idle
	}
	return m
}
