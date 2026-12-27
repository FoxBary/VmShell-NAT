package main

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"strings"
	"testing"
)

func TestGuestFeed(t *testing.T) {
	c, _ := fixture()
	pub, priv, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	c.PublicKey = base64.StdEncoding.EncodeToString(pub)
	nonce := strings.Repeat("c", 64)
	feed := guestFeed{"cloudnat-guests-v1", c.Node, nonce, 1000, map[string]guestEntry{"0": {c.Node, "kvm1", "10.100.1.2", []string{}}}}
	sign := func() []byte {
		b, _ := json.Marshal(feed)
		data, _ := json.Marshal(Envelope{b, ed25519.Sign(priv, b)})
		return data
	}
	raw := sign()
	if _, e := verifyGuests(c, raw, nonce, 1000); e != nil {
		t.Fatal(e)
	}
	reject := func(data []byte, n string, now int64) {
		if _, e := verifyGuests(c, data, n, now); e == nil {
			t.Fatal("unexpected acceptance")
		}
	}
	reject(raw, strings.Repeat("e", 64), 1000)
	reject(raw, nonce, 1181)
	reject(raw, nonce, 994)
	raw[20] ^= 1
	reject(raw, nonce, 1000)
	for _, item := range []guestEntry{
		{c.Node, "kvm1", "10.100.1.3", []string{}},
		{c.Node, "kvm2", "10.100.1.2", []string{}},
		{c.Node, "kvm2", "10.100.1.1", []string{}},
		{"other", "kvm2", "10.100.1.3", []string{}},
	} {
		feed.Services["1"] = item
		reject(sign(), nonce, 1000)
	}
}
