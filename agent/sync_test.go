package main

import (
	"errors"
	"os"
	"strings"
	"testing"
)

func TestLocalTLS(t *testing.T) {
	home := os.Getenv("CN_TEST_HOME")
	if home == "" {
		t.Skip("run tests/transport.py")
	}
	var c Config
	var l Link
	read := func(file string, v any) {
		data, e := os.ReadFile(home + "/" + file)
		if e != nil {
			t.Fatal(e)
		}
		if e = decode(data, v); e != nil {
			t.Fatal(e)
		}
	}
	read("node.json", &c)
	read("link.json", &l)
	if rules, err := previewPull(c, home+"/link.json"); err != nil || len(rules) == 0 {
		t.Fatal("empty preview", err)
	}
	target := t.TempDir()
	if e := fetchGuests(c, l, target); e != nil {
		t.Fatal(e)
	}
	var feed guestFeed
	data, e := os.ReadFile(target + "/node.json")
	if e != nil || decode(data, &feed) != nil || len(feed.Services) != 4 || len(feed.Nonce) != 64 {
		t.Fatal("wrong inventory", e)
	}
	saved := c.Node
	c.Node = "unregistered"
	if e := fetchGuests(c, l, target); e == nil {
		t.Fatal("wrong node accepted")
	}
	if after, e := os.ReadFile(target + "/node.json"); e != nil || string(after) != string(data) {
		t.Fatal("previous feed changed")
	}
	if e := syncOnce(c, l, t.TempDir(), func(string) error { t.Fatal("wrong node"); return nil }); e == nil || !strings.Contains(e.Error(), "403") {
		t.Fatal(e)
	}
	c.Node = saved
	dir := t.TempDir()
	failed := errors.New("simulated nft failure")
	if e := syncOnce(c, l, dir, func(string) error { return failed }); !errors.Is(e, failed) {
		t.Fatal(e)
	}
	applied := false
	e = syncOnce(c, l, dir, func(rules string) error {
		if !strings.Contains(rules, "10.100.1.2:80") || strings.Contains(rules, "10.100.1.4") {
			t.Fatal("incorrect rules")
		}
		applied = true
		return nil
	})
	if e != nil || !applied {
		t.Fatal(e)
	}

	var live string
	readTable := func(family string) (string, error) { return "table " + family + " cloudnat { " + live + " }", nil }
	for _, before := range []string{"", "changed", "normal"} {
		live = before
		if err := syncChecked(c, l, dir, func(string) error { live = "normal"; return nil }, readTable); err != nil {
			t.Fatal(err)
		}
	}
}
