package echo

import (
	"errors"
	"net/http"
	"net/netip"
	"strings"
)

// Exact IPv4 addresses only. A proxy would invalidate the observation.
func Handler(list string) (http.Handler, error) {
	allowed := map[netip.Addr]bool{}
	for _, raw := range strings.Split(list, ",") {
		ip, err := netip.ParseAddr(strings.TrimSpace(raw))
		if err != nil || !ip.Is4() || ip.IsUnspecified() || ip.IsMulticast() || allowed[ip] {
			return nil, errors.New("invalid or duplicate source IPv4")
		}
		allowed[ip] = true
	}
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Cache-Control", "no-store")
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		w.Header().Set("X-Content-Type-Options", "nosniff")
		remote, e := netip.ParseAddrPort(r.RemoteAddr)
		if e != nil || !allowed[remote.Addr().Unmap()] {
			w.WriteHeader(403)
			return
		}
		if r.RequestURI != "/cloudnat-ip" {
			w.WriteHeader(404)
			return
		}
		if r.Method != http.MethodGet || r.ContentLength != 0 || len(r.TransferEncoding) != 0 {
			w.WriteHeader(405)
			return
		}
		w.Write([]byte(remote.Addr().Unmap().String() + "\n"))
	}), nil
}
