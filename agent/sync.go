package main

import (
	"bytes"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"runtime"
	"syscall"
	"time"
)

type Link struct {
	URL, CA, Cert, Key string
	Timeout            int
}

const agentVersion = "0.9.37"

type checkpoint struct {
	Revision int64
	Digest   string
}

// Persist the highest signed revision before mutation. An interrupted apply may
// retry exactly that revision, but never an earlier assignment.
func install(s Snapshot, rules, dir string, apply func(string) error) error {
	if digest, e := hex.DecodeString(s.Digest); e != nil || len(digest) != 32 || s.Revision < 1 {
		return errors.New("missing revision proof")
	}
	return underLock(dir, func() error {
		name := filepath.Join(dir, "checkpoint.json")
		saved, e := os.ReadFile(name)
		next := checkpoint{s.Revision, s.Digest}
		if e == nil {
			var prev checkpoint
			if decode(saved, &prev) != nil || prev.Revision < 1 || prev.Revision > next.Revision || prev.Revision == next.Revision && prev != next {
				return errors.New("stale or conflicting revision")
			}
		} else if !os.IsNotExist(e) {
			return e
		}
		data, _ := json.Marshal(next)
		if !bytes.Equal(saved, data) {
			if e := persist(dir, name, data); e != nil {
				return e
			}
		}
		return apply(rules)
	})
}

func underLock(dir string, work func() error) error {
	if err := os.MkdirAll(dir, 0700); err != nil {
		return err
	}
	lock, e := os.OpenFile(filepath.Join(dir, "lock"), os.O_CREATE|os.O_RDWR, 0600)
	if e != nil {
		return e
	}
	defer lock.Close()
	if e = syscall.Flock(int(lock.Fd()), syscall.LOCK_EX); e != nil {
		return e
	}
	return work()
}

func persist(dir, name string, data []byte) error {
	f, e := os.CreateTemp(dir, "stage-*")
	if e != nil {
		return e
	}
	defer os.Remove(f.Name())
	_, e = f.Write(data)
	if e == nil {
		e = f.Sync()
	}
	closeErr := f.Close()
	if e != nil {
		return e
	}
	if closeErr != nil {
		return closeErr
	}
	if e = os.Rename(f.Name(), name); e != nil {
		return e
	}
	d, e := os.Open(dir)
	if e != nil {
		return e
	}
	defer d.Close()
	if e = d.Sync(); e != nil {
		return e
	}
	return nil
}

func makeClient(l Link) (*http.Client, error) {
	u, e := url.Parse(l.URL)
	if e != nil || u.Scheme != "https" || u.Host == "" || u.User != nil || u.RawQuery != "" || u.Fragment != "" {
		return nil, errors.New("invalid HTTPS endpoint")
	}
	ca, e := os.ReadFile(l.CA)
	if e != nil {
		return nil, e
	}
	roots := x509.NewCertPool()
	if !roots.AppendCertsFromPEM(ca) {
		return nil, errors.New("invalid CA")
	}
	cert, e := tls.LoadX509KeyPair(l.Cert, l.Key)
	if e != nil {
		return nil, e
	}
	if l.Timeout == 0 {
		l.Timeout = 15
	}
	if l.Timeout < 2 || l.Timeout > 60 {
		return nil, errors.New("invalid timeout")
	}
	return &http.Client{Timeout: time.Duration(l.Timeout) * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport: &http.Transport{TLSClientConfig: &tls.Config{MinVersion: tls.VersionTLS12, RootCAs: roots, Certificates: []tls.Certificate{cert}}}}, nil
}
func syncOnce(c Config, l Link, dir string, apply func(string) error) error {
	return syncChecked(c, l, dir, apply, nil)
}
func syncChecked(c Config, l Link, dir string, apply func(string) error, read func(string) (string, error)) error {
	client, e := makeClient(l)
	if e != nil {
		return e
	}
	defer client.CloseIdleConnections()
	post := func(msg map[string]any) ([]byte, error) { return postSync(client, l, msg) }
	snap, raw, e := fetchPolicy(c, l, client)
	if e != nil {
		return e
	}
	var status string
	if read != nil {
		underlying := apply
		apply = func(text string) error { return checkedApply(dir, text, underlying, read, &status) }
	}
	rules, applyErr := render(c, snap)
	if applyErr == nil {
		applyErr = installSigned(c, snap, raw, rules, dir, apply)
	}
	m := collectMetrics("/", c.WAN)
	m["agent_version"] = agentVersion
	m["closed_ports"] = true
	if read != nil {
		m["bridge_status"] = bridgeStatus("/", c, nftTable)
	}
	if status != "" {
		m["table_status"] = status
	}
	if applyErr == nil {
		m["isolateGateway"] = c.IsolateGateway
		m["gatewayDNS"] = c.GatewayDNS
		m["gatewayNTP"] = c.GatewayNTP
		m["maxNewTCP"] = c.MaxNewTCP
		m["sessionFence"] = c.SessionFence
		if samples := traffic("/", c, snap); len(samples) > 0 {
			m["guests"] = samples
			m["sample_ms"] = time.Now().UnixMilli()
		}
		attachFlows(m, c, snap)
		if scores := probeOutlets(c, echoFrom); scores != nil {
			m["echo"] = scores
			m["echo_at"] = time.Now().Unix()
			m["peers"] = c.EchoPeers
		}
	}
	raw, e = post(map[string]any{"action": "receipt", "node": c.Node, "revision": snap.Revision, "digest": snap.Digest, "ok": applyErr == nil, "metrics": m})
	if applyErr != nil {
		return applyErr
	}
	if e != nil {
		return e
	}
	var r struct{ Accepted bool }
	if decode(raw, &r) != nil || !r.Accepted {
		return errors.New("unconfirmed receipt")
	}
	return nil
}
func pullOnce(c Config, path string) error {
	if runtime.GOOS != "linux" || os.Geteuid() != 0 {
		return errors.New("Linux root required")
	}
	data, e := os.ReadFile(path)
	if e != nil {
		return e
	}
	var l Link
	if e = decode(data, &l); e != nil {
		return e
	}
	return syncChecked(c, l, "/var/lib/cloudnat-agent", nftApply, nftList)
}

func postSync(client *http.Client, l Link, msg map[string]any) ([]byte, error) {
	data, e := json.Marshal(msg)
	if e != nil {
		return nil, e
	}
	res, e := client.Post(l.URL, "application/json", bytes.NewReader(data))
	if e != nil {
		return nil, e
	}
	defer res.Body.Close()
	if res.StatusCode != 200 {
		return nil, errors.New("sync rejected: " + res.Status)
	}
	raw, e := io.ReadAll(io.LimitReader(res.Body, 1048577))
	if len(raw) > 1048576 {
		return nil, errors.New("oversized response")
	}
	return raw, e
}

func fetchPolicy(c Config, l Link, client *http.Client) (Snapshot, []byte, error) {
	raw, e := postSync(client, l, map[string]any{"action": "pull", "node": c.Node})
	if e != nil {
		return Snapshot{}, nil, e
	}
	snap, e := verify(c, raw, time.Now().Unix())
	if e != nil {
		return Snapshot{}, nil, e
	}

	return snap, raw, nil
}
func previewPull(c Config, path string) (string, error) {
	data, e := os.ReadFile(path)
	if e != nil {
		return "", e
	}
	var l Link
	if e = decode(data, &l); e != nil {
		return "", e
	}
	client, e := makeClient(l)
	if e != nil {
		return "", e
	}
	defer client.CloseIdleConnections()
	snap, _, e := fetchPolicy(c, l, client)
	if e != nil {
		return "", e
	}
	return render(c, snap)
}
