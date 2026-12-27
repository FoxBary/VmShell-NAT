package main

import (
	"bytes"
	"cloudnat.local/agent/internal/echo"
	"crypto/x509"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestEcho(t *testing.T) {
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/ok":
			w.Write([]byte("127.0.0.1\n"))
		case "/redirect":
			http.Redirect(w, r, "/ok", 302)
		default:
			w.Write([]byte("127.0.0.2"))
		}
	}))
	defer server.Close()
	roots := x509.NewCertPool()
	roots.AddCert(server.Certificate())
	for _, path := range []string{"/ok", "/redirect", "/wrong"} {
		if echoFrom("127.0.0.1", server.URL+path, roots) != (path == "/ok") {
			t.Fatal(path)
		}
	}
	c, _ := fixture()
	c.AllowFallback = true
	c.EchoPeers = []string{"192.0.2.1", "192.0.2.2"}
	c.SlotEgress = []string{"203.0.113.21", "203.0.113.21"}
	fn := func(ip, url string, _ *x509.CertPool) bool {
		return ip == c.Egress || url == "https://192.0.2.2/cloudnat-ip"
	}
	m := probeOutlets(c, fn)
	if len(m) != 2 || m[c.Egress] != 2 || m[c.SlotEgress[0]] != 1 {
		t.Fatal(m)
	}
	c.EchoPeers[0] = "127.0.0.1"
	if probeOutlets(c, fn) != nil {
		t.Fatal("loopback peer")
	}
}

func TestRealEchoPeer(t *testing.T) {
	for _, bad := range []string{"", "0.0.0.0", "::1", "192.0.2.0/24", "127.0.0.1,127.0.0.1"} {
		if _, e := echo.Handler(bad); e == nil {
			t.Fatal(bad)
		}
	}
	handler, e := echo.Handler("127.0.0.1")
	if e != nil {
		t.Fatal(e)
	}
	srv := httptest.NewTLSServer(handler)
	defer srv.Close()
	roots := x509.NewCertPool()
	roots.AddCert(srv.Certificate())
	if !echoFrom("127.0.0.1", srv.URL+"/cloudnat-ip", roots) {
		t.Fatal("echo failed")
	}
	for _, ip := range []string{"127.0.0.1", "127.0.0.2"} {
		req := httptest.NewRequest("GET", "/cloudnat-ip", nil)
		req.Header.Set("X-Forwarded-For", "127.0.0.1")
		req.RemoteAddr = ip + ":40000"
		rec := httptest.NewRecorder()
		handler.ServeHTTP(rec, req)
		if rec.Header().Get("Cache-Control") != "no-store" || (ip == "127.0.0.2" && rec.Code != 403) || (ip == "127.0.0.1" && rec.Code != 200) {
			t.Fatal(rec)
		}
	}
	c, _ := fixture()
	c.AllowFallback = true
	c.SlotEgress = []string{"203.0.113.21"}
	c.EchoPeers = []string{"192.0.2.1", "192.0.2.2"}
	var b bytes.Buffer
	fake := func(ip, url string, _ *x509.CertPool) bool { return ip == c.Egress }
	if preflight(c, &b, fake) == nil || strings.Count(b.String(), "false") != 2 || strings.Count(b.String(), "true") != 2 {
		t.Fatal(b.String())
	}
	if preflight(c, io.Discard, func(ip, url string, _ *x509.CertPool) bool { return true }) != nil {
		t.Fatal("healthy peers")
	}
}
