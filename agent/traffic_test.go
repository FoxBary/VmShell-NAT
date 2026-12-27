package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestTapCounters(t *testing.T) {
	c, s := fixture()
	d := t.TempDir()
	write := func(p, v string) {
		file := filepath.Join(d, p)
		if e := os.MkdirAll(filepath.Dir(file), 0700); e != nil {
			t.Fatal(e)
		}
		if e := os.WriteFile(file, []byte(v), 0600); e != nil {
			t.Fatal(e)
		}
	}
	b := binding{"kvm99", "10.100.1.2", "tap9", 19}
	set := func(age int64, bs ...binding) {
		raw, _ := json.Marshal(topology{time.Now().Unix() - age, c.Node, bs, ""})
		write("etc/cloudnat/guests.json", string(raw))
	}
	set(0, b)
	write("sys/class/net/tap9/ifindex", "19")
	write("sys/class/net/tap9/statistics/rx_bytes", "818")
	write("sys/class/net/tap9/statistics/tx_bytes", "919")
	if e := os.Symlink("../../vmbr1", filepath.Join(d, "sys/class/net/tap9/master")); e != nil {
		t.Fatal(e)
	}
	got := traffic(d, c, s)
	if len(got) != 1 || got[0].Up != 818 || got[0].Down != 919 {
		t.Fatal(got)
	}
	set(0, b, b)
	if len(traffic(d, c, s)) > 0 {
		t.Fatal("duplicate")
	}
	set(185, b)
	if len(traffic(d, c, s)) > 0 {
		t.Fatal("stale")
	}
	set(0, b)
	write("sys/class/net/tap9/ifindex", "20")
	if len(traffic(d, c, s)) > 0 {
		t.Fatal("reused tap")
	}
}
