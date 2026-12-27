package main

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestRecovery(t *testing.T) {
	c, s := fixture()
	pub, key, _ := ed25519.GenerateKey(nil)
	c.PublicKey = base64.StdEncoding.EncodeToString(pub)
	dir := t.TempDir()
	path := filepath.Join(dir, "applied.json")
	sign := func(s Snapshot) []byte {
		data, _ := json.Marshal(s)
		raw, _ := json.Marshal(Envelope{data, ed25519.Sign(key, data)})
		return raw
	}
	reject := func(c Config) {
		t.Helper()
		if err := restoreSigned(c, dir, func(string) error { t.Fatal("unsafe restore"); return nil }); err == nil {
			t.Fatal("missing rejection")
		}
	}
	reject(c)
	rules, err := render(c, s)
	if err != nil {
		t.Fatal(err)
	}
	apply := func(text string) error {
		if text != rules {
			t.Fatal("different rules")
		}
		return nil
	}
	fail := func(string) error { return errors.New("test failure") }
	if installSigned(c, s, sign(s), rules, dir, fail) == nil {
		t.Fatal("unexpected success")
	}
	reject(c)
	if err := installSigned(c, s, sign(s), rules, dir, apply); err != nil {
		t.Fatal(err)
	}
	if err := restoreSigned(c, dir, apply); err != nil {
		t.Fatal(err)
	}
	changed := c
	changed.LAN = "other0"
	reject(changed)
	valid, _ := os.ReadFile(path)
	if err := os.Chmod(path, 0644); err != nil {
		t.Fatal(err)
	}
	reject(c)
	for _, age := range []int64{0, 301, -100} {
		old := s
		old.Issued = time.Now().Unix() - age
		data := sign(old)
		if age == 0 {
			data[len(data)-6] ^= 1
		}
		b, _ := json.Marshal(recoveryRecord{profileHash(c), data})
		if err := persist(dir, path, b); err != nil {
			t.Fatal(err)
		}
		reject(c)
	}
	if err := persist(dir, path, valid); err != nil {
		t.Fatal(err)
	}
	s.Revision++
	s.Digest = strings.Repeat("b", 64)
	if installSigned(c, s, sign(s), rules, dir, fail) == nil {
		t.Fatal("unexpected success")
	}
	reject(c)
	if err := installSigned(c, s, sign(s), rules, dir, apply); err != nil {
		t.Fatal(err)
	}
	if err := restoreSigned(c, dir, apply); err != nil {
		t.Fatal(err)
	}
}
