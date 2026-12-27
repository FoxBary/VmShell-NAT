package main

import (
	"crypto/sha256"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"time"
)

type recoveryRecord struct {
	Profile [32]byte
	Signed  []byte
}

func profileHash(c Config) [32]byte {
	data, _ := json.Marshal(c)
	return sha256.Sum256(data)
}

// The checkpoint is written first. Only a successful nft transaction may
// replace the boot copy. Both writes use the same cross-process lock.
func installSigned(c Config, s Snapshot, raw []byte, rules, dir string, apply func(string) error) error {
	return install(s, rules, dir, func(text string) error {
		if _, err := verify(c, raw, time.Now().Unix()); err != nil {
			return err
		}
		if err := apply(text); err != nil {
			return err
		}
		data, err := json.Marshal(recoveryRecord{profileHash(c), raw})
		if err != nil {
			return err
		}
		return persist(dir, filepath.Join(dir, "applied.json"), data)
	})
}

func readState(path string, max int64, v any) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode().Perm()&0077 != 0 || info.Size() > max {
		return errors.New("unsafe recovery file")
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	return decode(b, v)
}

func restoreSigned(c Config, dir string, apply func(string) error) error {
	return underLock(dir, func() error {
		var record recoveryRecord
		var high checkpoint
		if err := readState(filepath.Join(dir, "checkpoint.json"), 4096, &high); err != nil {
			return err
		}
		if err := readState(filepath.Join(dir, "applied.json"), 1500000, &record); err != nil {
			return err
		}
		if record.Profile != profileHash(c) {
			return errors.New("local node profile changed")
		}
		s, err := verify(c, record.Signed, time.Now().Unix())
		if err != nil {
			return err
		}
		if high.Revision < 1 || high.Revision != s.Revision || high.Digest != s.Digest {
			return errors.New("cached revision superseded")
		}
		rules, err := render(c, s)
		if err != nil {
			return err
		}
		return apply(rules)
	})
}
