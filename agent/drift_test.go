package main

import (
	"errors"
	"os"
	"path/filepath"
	"testing"
)

func TestRuntimeTables(t *testing.T) {
	dir := t.TempDir()
	var status string
	const good = "table ip cloudnat {\n chain test { counter packets 10 bytes 20 drop }\n}\n"
	const dual = "table ip6 cloudnat { chain v6 { drop } }"
	current := ""
	read := func(f string) (string, error) {
		if f == "ip6" {
			return dual, nil
		}
		return current, nil
	}
	run := func(policy, value, want string, success bool) {
		t.Helper()
		err := checkedApply(dir, policy, func(string) error { current = value; return nil }, read, &status)
		if status != want || (err == nil) != success {
			t.Fatalf("want %s, got %s %v", want, status, err)
		}
	}
	run("A", good, "initial", true)
	current = "table ip cloudnat {\n chain test { counter packets 5000 bytes 10000 drop }\n}\n"
	run("A", good, "matched", true)
	current = "table ip cloudnat { chain test { accept } }"
	run("A", good, "changed-before", true)
	current = ""
	run("A", good, "unreadable-before", true)
	run("A", "table ip cloudnat { }", "mismatch-after", false)
	run("A", good, "changed-before", true)
	run("A", "", "unreadable-after", false)
	current = good
	run("B\ntable ip6 cloudnat {", good, "updated", true)
	if e := checkedApply(dir, "C", func(string) error { return errors.New("failure") }, read, &status); e == nil || status != "apply-failed" {
		t.Fatal(status)
	}
	if err := os.WriteFile(filepath.Join(dir, "tables.json"), []byte("bad"), 0600); err != nil {
		t.Fatal(err)
	}
	run("C", good, "invalid-proof", false)
}
