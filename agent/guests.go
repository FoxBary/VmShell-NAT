package main

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"net/netip"
	"path/filepath"
	"time"
)

type guestEntry struct {
	Node, VMID, IP string
	IPv6           []string
}
type guestFeed struct {
	Kind, Node, Nonce string
	Generated         int64
	Services          map[string]guestEntry
}

func verifyGuests(c Config, raw []byte, nonce string, now int64) ([]byte, error) {
	bad := errors.New("untrusted guest inventory")
	key, e := base64.StdEncoding.DecodeString(c.PublicKey)
	var env Envelope
	var feed guestFeed
	if e != nil || len(key) != ed25519.PublicKeySize || decode(raw, &env) != nil || !ed25519.Verify(key, env.Payload, env.Signature) ||
		decode(env.Payload, &feed) != nil || feed.Kind != "cloudnat-guests-v1" || feed.Node != c.Node || feed.Nonce != nonce ||
		feed.Generated > now+5 || feed.Generated < now-180 || feed.Services == nil || len(feed.Services) > c.Slots {
		return nil, bad
	}
	subnet, e := netip.ParsePrefix(c.Subnet)
	if e != nil || !subnet.Addr().Is4() || subnet.Bits() != 24 || subnet != subnet.Masked() {
		return nil, bad
	}
	seen := map[string]bool{}
	for _, item := range feed.Services {
		addr, err := netip.ParseAddr(item.IP)
		if item.Node != c.Node || !vmName.MatchString(item.VMID) || err != nil || !subnet.Contains(addr) || addr.As4()[3] < 2 || addr.As4()[3] == 255 || len(item.IPv6) > 16 || item.IPv6 == nil {
			return nil, bad
		}
		for _, k := range append([]string{item.VMID, item.IP}, item.IPv6...) {
			if seen[k] {
				return nil, bad
			}
			seen[k] = true
		}
		for _, ip := range item.IPv6 {
			a, err := netip.ParseAddr(ip)
			if err != nil || !a.Is6() || a.Is4In6() || a.Zone() != "" || a.String() != ip {
				return nil, bad
			}
		}
	}
	return env.Payload, nil
}
func fetchGuests(c Config, l Link, dir string) error {
	client, e := makeClient(l)
	if e != nil {
		return e
	}
	defer client.CloseIdleConnections()
	return underLock(dir, func() error {
		var challenge [32]byte
		if _, e := rand.Read(challenge[:]); e != nil {
			return e
		}
		nonce := hex.EncodeToString(challenge[:])
		raw, e := postSync(client, l, map[string]any{"action": "guests", "node": c.Node, "nonce": nonce})
		if e != nil {
			return e
		}
		payload, e := verifyGuests(c, raw, nonce, time.Now().Unix())
		if e != nil {
			return e
		}
		return persist(dir, filepath.Join(dir, "node.json"), payload)
	})
}
