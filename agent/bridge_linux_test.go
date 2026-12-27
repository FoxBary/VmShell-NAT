package main

import (
	"os"
	"os/exec"
	"testing"
)

func TestNativeBridge(t *testing.T) {
	if os.Getenv("CLOUDNAT_BRIDGE_TEST") != "1" {
		t.Skip()
	}
	n, _ := os.Readlink("/proc/self/ns/net")
	parent, _ := os.Readlink("/proc/1/ns/net")
	if n == "" || parent == "" || n == parent {
		t.Fatal("requires isolated netns")
	}
	c, _ := fixture()
	c.LAN = "vmbr1"
	root := os.Getenv("CLOUDNAT_BRIDGE_ROOT")
	if root == "" {
		t.Fatal("missing test root")
	}
	check := func(expected string) {
		if s := bridgeStatus(root, c, nftTable); s != expected {
			t.Fatalf("got %s expected %s", s, expected)
		}
	}
	check("matched")
	nft := func(args ...string) {
		if b, e := exec.Command("/usr/sbin/nft", args...).CombinedOutput(); e != nil {
			t.Fatalf("%v %s", e, b)
		}
	}
	nft("add", "rule", "bridge", "cloudnat_l2_766d627231", "tenants", "counter")
	check("changed")
	nft("delete", "table", "bridge", "cloudnat_l2_766d627231")
	check("unreadable")
}
