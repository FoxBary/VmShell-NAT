import contextlib
import io
import json
from pathlib import Path
import subprocess
import sys
from unittest.mock import patch
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'bin'))
import fail2ban_sync as sync

node = json.loads(Path('examples/node.json').read_text())
node.update(slots=5, reserved=[3002, 12100], slotEgress=['203.0.113.21'])
cfg = json.loads(Path('examples/fail2ban.json').read_text())
bans = '192.0.2.5 203.0.113.21 10.100.1.2 2001:db8::1 198.51.100.10 198.51.100.10'
rules = sync.render(node, cfg, bans)
assert 'elements = { 198.51.100.10 }' in rules
assert 'tcp dport { 3001, 3004, 3005 } tcp flags & (syn | ack) == syn ct state new counter drop' in rules
assert 'iifname "eth0" ip daddr 203.0.113.10' in rules
assert 'timeout 180s;' in rules and 'hook prerouting priority -111' in rules
assert sync.render(node,cfg,'') == sync.RESET and 'flush ruleset' not in rules
for n, c, b in [(dict(node,wan='";'),cfg,bans),(node,dict(cfg,jail='-f'),bans),
                (node,dict(cfg,protect=[]),bans),(node,dict(cfg,ttl=0),bans),
                (node,cfg,'malformed'),(node,dict(cfg,node='cn02'),bans)]:
    try:
        sync.render(n,c,b)
    except ValueError:
        continue
    raise AssertionError('unsafe input accepted')
for fail in (0,1,2):
    calls=[]
    def run(args,payload=None):
        calls.append((args,payload))
        if len(calls)==fail:
            raise subprocess.CalledProcessError(1,args)
        return bans
    with patch.object(sys,'argv',['check','--apply']), patch.object(sync,'run',run), \
            patch.object(sync,'load_secure',side_effect=[node,cfg]), contextlib.redirect_stdout(io.StringIO()):
        try:
            sync.main()
        except subprocess.CalledProcessError:
            assert fail
    assert len(calls)==(fail or 3)
    if not fail:
        assert calls[1]==([sync.NFT,'-c','-f','-'],rules)
        assert calls[2]==([sync.NFT,'-f','-'],rules)
print('PASS · local jail mirror, protected sources, reserved slots, TTL, failure and atomic apply order')
banked = dict(node,slots=7,slotsPerIngress=5,extraIngress=['203.0.113.12'])
rules = sync.render(banked,cfg,bans+' 203.0.113.12')
assert 'elements = { 198.51.100.10 }' in rules
assert 'ip daddr 203.0.113.12 ip saddr @banned tcp dport { 3001 }' in rules
assert 'ip daddr 203.0.113.10 ip saddr @banned tcp dport { 3001, 3004, 3005 }' in rules
