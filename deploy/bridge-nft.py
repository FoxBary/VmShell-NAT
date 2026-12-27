"""Native bridge source validation for a dedicated, isolated tenant bridge."""
import fcntl
import hashlib
import os
import ipaddress
from pathlib import Path
import re
import subprocess
import sys

NET = Path('/sys/class/net')


def interface(name):
    if not re.fullmatch('[a-zA-Z][a-zA-Z0-9_.-]{0,14}', name):
        raise ValueError('invalid interface')
    return NET / name


def render(bridge, lines):
    base = interface(bridge)
    if not (base / 'bridge').is_dir():
        raise ValueError('bridge missing')
    table = 'cloudnat_l2_' + bridge.encode().hex()
    rules = ['add table bridge ' + table, 'delete table bridge ' + table,
             'table bridge ' + table + ' {',
             ' chain tenants { type filter hook prerouting priority -300; policy accept;',
             '  meta ibrname != "%s" return' % bridge]
    ports = {p.name for p in (base / 'brif').iterdir()}
    used = set()
    seen = set()
    for line in lines:
        tap, idx, mac, v4, *v6 = line.split()
        dev = interface(tap)
        if (tap not in ports or tap in used or len(v6)>1 or not re.fullmatch('[1-9][0-9]*',idx)
                or (dev / 'ifindex').read_text().strip()!=idx
                or (base / 'brif' / tap / 'isolated').read_text().strip()!='1'):
            raise ValueError('unverified tenant port')
        used.add(tap)
        if (not re.fullmatch('[a-f0-9][02468ace](:[a-f0-9]{2}){5}',mac)
                or mac=='00:00:00:00:00:00' or mac in seen):
            raise ValueError('invalid MAC')
        addr=ipaddress.IPv4Address(v4)
        if str(addr)!=v4 or addr in seen or not any(addr in ipaddress.IPv4Network(x)
                for x in ('10.0.0.0/8','172.16.0.0/12','192.168.0.0/16')):
            raise ValueError('invalid private address')
        seen.update([mac,addr])
        match='  iif %s iifname "%s" ether saddr %s ' % (idx,tap,mac)
        rules += [match+'ether type ip ip saddr '+v4+' return',
                  match+'ether type arp arp saddr ether '+mac+' arp saddr ip '+v4+' return']
        for raw in (v6[0].split(',') if v6 else []):
            addr=ipaddress.IPv6Address(raw)
            if '%' in raw or addr in seen or addr not in ipaddress.IPv6Network('2000::/3'):
                raise ValueError('invalid routed IPv6')
            seen.add(addr)
            rules.append(match+'ether type ip6 ip6 saddr '+str(addr)+' return')
        rules.append('  iifname "%s" counter drop' % tap)
    if not used or used!=ports:
        raise ValueError('incomplete tenant inventory')
    return '\n'.join(rules+['  counter drop',' }','}',''])


def neighbor_plan(wanted, owned, live):
    # Never adopt or delete an operator-managed entry, even for the same MAC.
    remove, add = {}, {}
    for addr, mac in owned.items():
        if addr in live and live[addr] != mac:
            raise ValueError('managed neighbor changed: '+addr)
        if wanted.get(addr) != mac and addr in live:
            remove[addr] = mac
    for addr, mac in wanted.items():
        if addr in live and addr not in owned:
            raise ValueError('unmanaged neighbor conflict: '+addr)
        if live.get(addr) != mac:
            add[addr] = mac
    return remove, add


def reconcile_neighbors(bridge, lines, check_only=False):
    import json
    import tempfile
    idx = int((interface(bridge)/'ifindex').read_text())
    state = Path('/run')/('cloudnat-static6-'+bridge+'-'+str(idx)+'.json')
    owned = {}
    if state.is_symlink():
        raise ValueError('unsafe neighbor state')
    if state.exists():
        if state.stat().st_uid != 0 or state.stat().st_mode & 0o077 or not state.is_file():
            raise ValueError('unsafe neighbor state')
        owned = json.loads(state.read_text())
    wanted = {}
    for line in lines:
        _, _, mac, _, *v6 = line.split()
        for raw in (v6[0].split(',') if v6 else []):
            wanted[str(ipaddress.IPv6Address(raw))] = mac
    for addr, mac in owned.items():
        if (str(ipaddress.IPv6Address(addr)) != addr or '%' in addr or
                not re.fullmatch('[a-f0-9][02468ace](:[a-f0-9]{2}){5}', mac)):
            raise ValueError('invalid neighbor state')

    def ip(*args):
        if int((interface(bridge)/'ifindex').read_text()) != idx:
            raise ValueError('bridge replaced')
        return subprocess.check_output(['ip','-6',*args],text=True,timeout=5,
            env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LC_ALL':'C'})

    def inspect():
        current = {}
        for row in ip('neigh','show','dev',bridge).splitlines():
            fields = row.split()
            if not fields:
                continue
            addr = str(ipaddress.IPv6Address(fields[0]))
            if addr in current:
                raise ValueError('ambiguous neighbor')
            current[addr] = (fields[fields.index('lladdr')+1]
                             if 'lladdr' in fields and 'PERMANENT' in fields else None)
        return current

    def save():
        with tempfile.NamedTemporaryFile(dir='/run',mode='w',delete=False) as f:
            json.dump(owned,f)
        os.replace(f.name,state)

    for line in ip('addr','show').splitlines():
        fields=line.split()
        if fields and fields[0]=='inet6' and fields[1].split('/')[0] in wanted:
            raise ValueError('tenant address overlaps host')
    remove, add = neighbor_plan(wanted,owned,inspect())
    if check_only:
        return
    for addr, mac in remove.items():
        if inspect().get(addr) != mac:
            raise ValueError('neighbor changed during removal')
        ip('neigh','del',addr,'dev',bridge)
        del owned[addr]
        save()
    for addr, mac in add.items():
        ip('neigh','add',addr,'lladdr',mac,'nud','permanent','dev',bridge)
        owned[addr]=mac
        save()
    final=inspect()
    if any(final.get(addr)!=mac for addr,mac in wanted.items()) or any(
            addr in final for addr in remove if addr not in wanted):
        raise RuntimeError('neighbor verification failed')
    if owned!=wanted:
        owned=wanted
        save()


def main():
    static6 = sys.argv[1:2]==['--static6']
    bridge,=sys.argv[2:] if static6 else sys.argv[1:]
    lines=sys.stdin.readlines()
    with open('/run/cloudnat-ebtables.lock','a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX)
        script=render(bridge,lines)
        if static6:
            reconcile_neighbors(bridge,lines,True)
        for args in (['-c'],[]):
            if script!=render(bridge,lines):
                raise RuntimeError('bridge inventory changed')
            subprocess.run(['/usr/sbin/nft',*args,'-f','-'],input=script,text=True,check=True,timeout=10)

        table='cloudnat_l2_'+bridge.encode().hex()
        live=subprocess.check_output(['/usr/sbin/nft','-n','list','table','bridge',table],
                                     env=dict(os.environ,LC_ALL='C'),timeout=5)
        if not live.startswith(('table bridge '+table+' {').encode()) or script!=render(bridge,lines):
            raise RuntimeError('failed to verify bridge table')
        if static6:
            reconcile_neighbors(bridge,lines)
            if script!=render(bridge,lines):
                raise RuntimeError('bridge inventory changed after neighbor update')
        stable=re.sub(rb'counter packets [0-9]+ bytes [0-9]+',b'counter',live)
        print(hashlib.sha256(stable).hexdigest())


if __name__=='__main__':
    main()
