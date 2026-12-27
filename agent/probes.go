package main

import (
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/netip"
	"strings"
	"time"
)

// No proxy, redirects, cookies, management certificates or DNS lookups.
func echoFrom(ip, endpoint string, roots *x509.CertPool) bool {
	d := net.Dialer{LocalAddr: &net.TCPAddr{IP: net.ParseIP(ip)}}
	tr := &http.Transport{DialContext: d.DialContext, DisableKeepAlives: true, DisableCompression: true, MaxResponseHeaderBytes: 8192, TLSClientConfig: &tls.Config{MinVersion: tls.VersionTLS12, RootCAs: roots}}
	client := http.Client{Transport: tr, Timeout: 3 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	res, e := client.Get(endpoint)
	if e != nil {
		return false
	}
	defer res.Body.Close()
	b, e := io.ReadAll(io.LimitReader(res.Body, 33))
	return e == nil && res.StatusCode == 200 && len(b) <= 32 && strings.TrimSpace(string(b)) == ip
}

func probeOutlets(c Config, check func(string, string, *x509.CertPool) bool) map[string]int {
	if !c.AllowFallback || len(c.EchoPeers) != 2 || c.EchoPeers[0] == c.EchoPeers[1] {
		return nil
	}
	ips := map[string]int{c.Egress: 0}
	for _, ip := range c.SlotEgress {
		ips[ip] = 0
	}
	if len(ips) > 9 || len(ips) < 2 {
		return nil
	}
	for ip := range ips {
		a, e := netip.ParseAddr(ip)
		if e != nil || !a.Is4() || !a.IsGlobalUnicast() || a.As4()[0] == 0 || c.isInlet(ip) {
			return nil
		}
	}
	for _, peer := range c.EchoPeers {
		addr, e := netip.ParseAddr(peer)
		if e != nil || !addr.Is4() || !addr.IsGlobalUnicast() || addr.IsPrivate() || addr.As4()[0] == 0 || c.isInlet(peer) {
			return nil
		}
		if _, ok := ips[peer]; ok {
			return nil
		}
	}
	type result struct {
		ip string
		ok bool
	}
	ch := make(chan result, 2*len(ips))
	for ip := range ips {
		for _, peer := range c.EchoPeers {
			go func(ip, peer string) { ch <- result{ip, check(ip, "https://"+peer+"/cloudnat-ip", nil)} }(ip, peer)
		}
	}
	for i := 0; i < 2*len(ips); i++ {
		r := <-ch
		if r.ok {
			ips[r.ip]++
		}
	}
	return ips
}

func preflight(c Config, w io.Writer, check func(string, string, *x509.CertPool) bool) error {
	type result struct {
		Source, Peer string
		OK           bool
	}
	rows := make(chan result, 18)
	scores := probeOutlets(c, func(ip, url string, roots *x509.CertPool) bool {
		ok := check(ip, url, roots)
		rows <- result{ip, url, ok}
		return ok
	})
	if scores == nil {
		return errors.New("invalid or disabled echo configuration")
	}
	close(rows)
	matrix := map[string]map[string]bool{}
	pass := true
	for r := range rows {
		if matrix[r.Source] == nil {
			matrix[r.Source] = map[string]bool{}
		}
		matrix[r.Source][r.Peer] = r.OK
		pass = pass && r.OK
	}
	if err := json.NewEncoder(w).Encode(matrix); err != nil {
		return err
	}
	if !pass {
		return errors.New("one or more outlet checks failed")
	}
	return nil
}
