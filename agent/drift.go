package main

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

var packetCounts = regexp.MustCompile(`counter packets [0-9]+ bytes [0-9]+`)

type tableProof struct {
	Policy, Live [32]byte
	Dual         bool
}

func nftList(family string) (string, error) { return nftTable(family, "cloudnat") }
func nftTable(family, table string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, "/usr/sbin/nft", "-n", "list", "table", family, table)
	cmd.Env = []string{"LC_ALL=C"}
	b, err := cmd.Output()
	return string(b), err
}

func tableDigest(dual bool, read func(string) (string, error)) ([32]byte, error) {
	families := []string{"ip"}
	if dual {
		families = append(families, "ip6")
	}
	var out strings.Builder
	for _, f := range families {
		raw, err := read(f)
		if err != nil || !strings.HasPrefix(strings.TrimSpace(raw), "table "+f+" cloudnat {") || !strings.HasSuffix(strings.TrimSpace(raw), "}") {
			return [32]byte{}, errors.New("managed table unreadable")
		}
		out.WriteString(packetCounts.ReplaceAllString(raw, "counter"))
		out.WriteByte(0)
	}
	return sha256.Sum256([]byte(out.String())), nil
}

// Called inside installSigned's process lock. Do not replace an existing
// reference if reapplying the same input produces different kernel output.
func checkedApply(dir, rules string, apply func(string) error, read func(string) (string, error), status *string) error {
	path := filepath.Join(dir, "tables.json")
	var old tableProof
	err := readState(path, 4096, &old)
	known := err == nil && old.Policy != [32]byte{} && old.Live != [32]byte{}
	corrupt := !known && !os.IsNotExist(err)
	next := tableProof{Policy: sha256.Sum256([]byte(rules)), Dual: strings.Contains(rules, "\ntable ip6 cloudnat {")}
	*status = "initial"
	if known {
		before, e := tableDigest(old.Dual, read)
		switch {
		case e != nil:
			*status = "unreadable-before"
		case before != old.Live:
			*status = "changed-before"
		default:
			*status = "matched"
		}
	}
	if e := apply(rules); e != nil {
		*status = "apply-failed"
		return e
	}
	next.Live, err = tableDigest(next.Dual, read)
	if err != nil {
		*status = "unreadable-after"
		return err
	}
	if corrupt {
		*status = "invalid-proof"
		return errors.New("invalid local table proof")
	}
	if known && next.Policy == old.Policy {
		if next.Live != old.Live {
			*status = "mismatch-after"
			return errors.New("unexpected managed table after apply")
		}
		return nil
	}
	if known && *status == "matched" {
		*status = "updated"
	}
	data, _ := json.Marshal(next)
	if err = persist(dir, path, data); err != nil {
		*status = "write-failed"
	}
	return err
}
