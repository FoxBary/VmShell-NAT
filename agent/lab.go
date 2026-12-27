package main

import (
	"fmt"
	"sort"
	"strings"
)

// labRules targets an empty, disposable network namespace only. Never pipe
// these fixtures into a host firewall. No host apply mode is provided.
func labRules(c Config, s Snapshot) (string, error) {
	if _, e := render(c, s); e != nil {
		return "", e
	}
	if c.IsolateGateway || c.MaxNewTCP != 0 {
		return "", fmt.Errorf("gateway protections require nftables")
	}
	if c.SessionFence {
		return "", fmt.Errorf("session fence requires nftables")
	}
	if c.Routed6 != "" || len(s.Guard.Rates) > 0 {
		return "", fmt.Errorf("rate policing requires nftables")
	}
	var b strings.Builder
	line := func(f string, a ...any) { fmt.Fprintf(&b, f+"\n", a...) }
	var drops []string
	line("*nat")
	line(":PREROUTING ACCEPT [0:0]")
	line(":POSTROUTING ACCEPT [0:0]")
	for _, l := range s.Leases {
		dn := func(proto, ports, to string) {
			line("-A PREROUTING -i %s -d %s -p %s --dport %s -j DNAT --to-destination %s", c.WAN, c.inlet(l.Slot), proto, ports, to)
		}
		dn("tcp", fmt.Sprint(c.SSHStart+c.offset(l.Slot)), fmt.Sprintf("%s:%d", l.IP, s.GuestSSH))
		keys := []string{}
		for k := range l.Maps {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		for _, k := range keys {
			proto, port, _ := strings.Cut(k, "/")
			if l.Maps[k] == -1 {
				drops = append(drops, fmt.Sprintf("-A PREROUTING -i %s -d %s -p %s --dport %s -m conntrack --ctdir ORIGINAL -j DROP", c.WAN, c.inlet(l.Slot), proto, port))
				continue
			}
			dn(proto, port, fmt.Sprintf("%s:%d", l.IP, l.Maps[k]))
		}
		lo := c.Start + c.offset(l.Slot)*c.Size
		for _, proto := range []string{"tcp", "udp"} {
			if s.Protocol == "both" || s.Protocol == proto {
				dn(proto, fmt.Sprintf("%d:%d", lo, lo+l.width(c)-1), l.IP)
			}
		}
		line("-A POSTROUTING -o %s -s %s -j SNAT --to-source %s", c.WAN, l.IP, c.activeOutlet(s, l.Slot))
	}
	line("COMMIT")
	line("*mangle")
	line(":PREROUTING ACCEPT [0:0]")
	for _, rule := range drops {
		line("%s", rule)
	}
	line("COMMIT")
	line("*filter")
	line(":FORWARD DROP [0:0]")
	for _, l := range s.Leases {
		if len(l.Sources) > 0 {
			line(":SSH%d - [0:0]", l.Slot)
		}
	}
	for _, p := range s.Guard.Deny {
		line("-A FORWARD -i %s -o %s -s %s -j DROP", c.WAN, c.LAN, p)
		line("-A FORWARD -i %s -o %s -d %s -j DROP", c.LAN, c.WAN, p)
	}
	if s.Guard.SMTP {
		line("-A FORWARD -i %s -o %s -p tcp --dport 25 -m conntrack --ctdir ORIGINAL -j DROP", c.LAN, c.WAN)
	}
	for _, l := range s.Leases {
		if len(l.Sources) == 0 {
			continue
		}
		for _, p := range l.Sources {
			line("-A SSH%d -s %s -j RETURN", l.Slot, p)
		}
		line("-A SSH%d -j DROP", l.Slot)
		line("-A FORWARD -i %s -o %s -d %s -p tcp --dport %d -m conntrack --ctdir ORIGINAL -j SSH%d", c.WAN, c.LAN, l.IP, s.GuestSSH, l.Slot)
	}
	for _, l := range s.Leases {
		line("-A FORWARD -i %s -o %s -s %s -j ACCEPT", c.LAN, c.WAN, l.IP)
		line("-A FORWARD -i %s -o %s -d %s -m conntrack --ctstate ESTABLISHED,RELATED,DNAT -j ACCEPT", c.WAN, c.LAN, l.IP)
	}
	line("COMMIT")
	return b.String(), nil
}
