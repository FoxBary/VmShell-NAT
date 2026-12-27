package main

import "errors"

// Only dedicated gateways may reserve all 32 conntrack mark bits.
// A TCP retransmission from before suspension cannot enrol as a fresh SYN.
func epochRules(w func(string, ...any), tag uint32) {
	if tag == 0 {
		return
	}
	w("  ct state invalid counter drop")
	w("  ct state new ct mark 0 tcp flags & (syn | ack) != syn counter drop")
	w("  ct state new ct mark 0 ct mark set %d", tag)
	w("  ct mark != %d counter drop", tag)
}

func checkEpochs(c Config, s Snapshot) error {
	if !c.SessionFence && len(s.Guard.Epochs) == 0 {
		return nil
	}
	if !c.SessionFence || len(s.Guard.Epochs) != len(s.Leases) {
		return errors.New("session fence profile mismatch")
	}
	seen := map[uint32]bool{}
	for _, l := range s.Leases {
		mark := s.Guard.Epochs[l.IP]
		if mark == 0 || seen[mark] {
			return errors.New("missing or duplicate connection epoch")
		}
		seen[mark] = true
	}
	return nil
}
