package main

import (
	"net"
	"os"
	"os/exec"
	"testing"
)

// Run only in a new, empty network namespace created for this test.
func TestKernelDrift(t *testing.T) {
	if os.Getenv("CLOUDNAT_KERNEL_TEST") != "1" {
		t.Skip("explicit Linux lab only")
	}
	self, err := os.Readlink("/proc/self/ns/net")
	if err != nil {
		t.Fatal(err)
	}
	if parent := os.Getenv("CLOUDNAT_PARENT_NET"); parent == "" {
		cmd := exec.Command("unshare", "--net", os.Args[0], "-test.run=^TestKernelDrift$", "-test.v")
		cmd.Env = append(os.Environ(), "CLOUDNAT_PARENT_NET="+self)
		if out, err := cmd.CombinedOutput(); err != nil {
			t.Fatalf("%v: %s", err, out)
		}
		return
	} else if parent == self {
		t.Fatal("namespace unchanged")
	}
	initNS, err := os.Readlink("/proc/1/ns/net")
	if err != nil || self == initNS {
		t.Fatal("unsafe namespace")
	}
	interfaces, err := net.Interfaces()
	if err != nil || len(interfaces) != 1 || interfaces[0].Name != "lo" {
		t.Fatal("expected empty namespace")
	}
	if out, err := exec.Command("/usr/sbin/nft", "list", "tables").Output(); err != nil || len(out) != 0 {
		t.Fatal("expected empty ruleset")
	}
	c, s := fixture()
	c.IsolateGateway = true
	rules, err := render(c, s)
	if err != nil {
		t.Fatal(err)
	}
	dir := t.TempDir()
	run := func(want string) {
		t.Helper()
		var status string
		if err := checkedApply(dir, rules, nftApply, nftList, &status); err != nil || status != want {
			t.Fatalf("%v %s wanted %s", err, status, want)
		}
	}
	run("initial")
	run("matched")
	for _, f := range []string{"ip", "ip6"} {
		if err := nftApply("add chain " + f + " cloudnat drift_fixture\n"); err != nil {
			t.Fatal(err)
		}
		run("changed-before")
		run("matched")
		if err := nftApply("delete table " + f + " cloudnat\n"); err != nil {
			t.Fatal(err)
		}
		run("unreadable-before")
		run("matched")
	}
}
