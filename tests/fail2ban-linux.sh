#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
[ "$(uname -s)" = Linux ] && [ "$(id -u)" = 0 ] || exit 2
unshare --net -- python3 - <<'PY'
import json, sys
from pathlib import Path
sys.path.insert(0,'bin')
import fail2ban_sync as sync
node=json.loads(Path('examples/node.json').read_text())
cfg=json.loads(Path('examples/fail2ban.json').read_text())
sync.run([sync.NFT,'add','table','ip','cloudnat'])
for ban in ['198.51.100.20','198.51.100.30','','']:
    rules=sync.render(node,cfg,ban)
    sync.run([sync.NFT,'-c','-f','-'],rules)
    sync.run([sync.NFT,'-f','-'],rules)
    result=sync.run([sync.NFT,'-n','list','ruleset'])
    assert 'table ip cloudnat {' in result
    assert (sync.TABLE in result)==bool(ban)
    for addr in ['198.51.100.20','198.51.100.30']:
        assert (addr in result)==(ban==addr)
print('PASS · isolated kernel add, replace, unban, repeated clear and base table preservation')
PY
unshare --net -- python3 tests/fail2ban-traffic.py
