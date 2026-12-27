import importlib.util
import tempfile
from pathlib import Path

spec=importlib.util.spec_from_file_location('bridge','deploy/bridge-nft.py')
bridge=importlib.util.module_from_spec(spec)
spec.loader.exec_module(bridge)
with tempfile.TemporaryDirectory() as work:
    bridge.NET=Path(work)
    base=bridge.NET/'vmbr1'
    (base/'bridge').mkdir(parents=True)
    rows=[]
    for i in [1,2]:
        tap='tap%d'%i
        (bridge.NET/tap).mkdir()
        (bridge.NET/tap/'ifindex').write_text(str(i+4))
        (base/'brif'/tap).mkdir(parents=True)
        (base/'brif'/tap/'isolated').write_text('1')
        rows.append(f'{tap} {i+4} 02:00:00:00:00:0{i} 10.0.0.{i+1} 2001:db8::{i}')
    rules=bridge.render('vmbr1',rows)
    assert 'arp saddr ether 02:00:00:00:00:01 arp saddr ip 10.0.0.2' in rules
    assert 'iif 6 iifname "tap2"' in rules and 'flush ruleset' not in rules
    def reject(lines):
        try:
            bridge.render('vmbr1',lines)
        except ValueError:
            return
        raise AssertionError('unexpected acceptance')
    reject(rows[:1])
    for old,new in [(' 6 ',' 7 '),('::2','::1'),('::2','::2%tap2'),
                    ('10.0.0.3','10.0.0.2'),(':02 ',':01 '),('::2','::2/64')]:
        reject([rows[0],rows[1].replace(old,new)])
    (base/'brif/tap2/isolated').write_text('0')
    reject(rows)
print('PASS · bridge port inventory, MAC, IPv4, IPv6, interface index and isolation validation')

a='2001:db8:1::2'
b='2001:db8:1::3'
m='02:00:00:00:00:01'
other='02:00:00:00:00:02'
assert bridge.neighbor_plan({a:m},{},{b:other})==({},{a:m})
assert bridge.neighbor_plan({a:m},{a:m},{a:m,b:other})==({},{})
assert bridge.neighbor_plan({},{a:m},{a:m,b:other})==({a:m},{})
for owned,live in [({}, {a:m}),({a:m},{a:other}),({a:m},{a:None})]:
    try: bridge.neighbor_plan({a:m},owned,live)
    except ValueError: continue
    raise AssertionError('neighbor collision ignored')
print('PASS · static neighbor ownership, conflict and withdrawal')

import json
import subprocess
import sys
from unittest.mock import patch
spec=importlib.util.spec_from_file_location('tenant','deploy/guest6.py')
tenant=importlib.util.module_from_spec(spec)
spec.loader.exec_module(tenant)
cfg=json.loads(Path('examples/tenant6.json').read_text())
link='  link/ether '+cfg['mac']+' brd ff:ff:ff:ff:ff:ff'
with patch.object(subprocess,'check_output',return_value=link):
    for existing in ['default via 2001:db8:1::3 dev ens3','2001:db8:1::1 lladdr 02:00:00:00:00:03 PERMANENT']:
        with patch.object(tenant,'ip',return_value=existing):
            try:tenant.plan(cfg)
            except ValueError:continue
            raise AssertionError('existing settings overwritten')
    calls=[]
    def fail(*cmd):
        calls.append(cmd[:2])
        if cmd[:2]==('route','add'):
            raise subprocess.CalledProcessError(1,cmd)
        return ''
    with patch.object(tenant,'ip',side_effect=fail),patch.object(sys,'argv',['guest6','examples/tenant6.json','--apply']):
        try:tenant.main()
        except subprocess.CalledProcessError:pass
        else:raise AssertionError('failed add treated as success')
    assert calls[-2:]==[('neigh','del'),('addr','del')]
print('PASS · guest router conflicts and rollback of new entries only')
