"""Opt-in static IPv6 for one Linux tenant. No address or route replacement."""
import argparse
import ipaddress
import json
import re
import subprocess
from pathlib import Path


def ip(*args):
    return subprocess.check_output(['ip','-6',*args],text=True,timeout=5,
        env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LC_ALL':'C'})


def plan(c):
    if set(c)!={'interface','mac','gateway','routerMAC','addresses','prefix'}:
        raise ValueError('unknown or missing field')
    dev=c['interface']
    if dev=='auto':
        links=subprocess.check_output(['ip','-o','link','show'],text=True,timeout=5,
            env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LC_ALL':'C'})
        devices=[]
        for line in links.splitlines():
            tokens=line.split()
            if 'link/ether' in tokens and tokens[tokens.index('link/ether')+1]==c['mac']:
                devices.append(tokens[1].rstrip(':').split('@')[0])
        if len(devices)!=1:
            raise ValueError('expected one interface with the assigned MAC')
        dev=devices[0]
    if not re.fullmatch('[a-zA-Z][a-zA-Z0-9_.-]{0,14}',dev) or dev=='lo':
        raise ValueError('invalid interface')
    for mac in [c['mac'],c['routerMAC']]:
        if not re.fullmatch('[a-f0-9][02468ace](:[a-f0-9]{2}){5}',mac) or mac=='00:00:00:00:00:00':
            raise ValueError('invalid MAC')
    if c['mac']==c['routerMAC']:
        raise ValueError('gateway identity conflict')
    prefix=ipaddress.IPv6Network(c['prefix'])
    if prefix.prefixlen<32 or not prefix.subnet_of(ipaddress.IPv6Network('2000::/3')):
        raise ValueError('invalid tenant prefix')
    addrs=c['addresses']
    if not isinstance(addrs,list) or not 1<=len(addrs)<=16:
        raise ValueError('expected 1–16 addresses')
    gw=c['gateway']
    seen=set()
    for raw in [gw]+addrs:
        a=ipaddress.IPv6Address(raw)
        if '%' in raw or str(a)!=raw or a not in prefix or a==prefix.network_address or raw in seen:
            raise ValueError('invalid address assignment')
        seen.add(raw)
    cards=ip('addr','show').splitlines()
    link=subprocess.check_output(['ip','link','show','dev',dev],text=True,timeout=5,
        env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LC_ALL':'C'})
    if not any(line.split()[:2]==['link/ether',c['mac']] for line in link.splitlines()):
        raise ValueError('interface identity mismatch')
    todo=[]
    current=None
    for line in cards:
        if re.match(r'^\d+: ',line):
            current=line.split(': ',1)[1].split(':')[0].split('@')[0]
        fields=line.split()
        if fields and fields[0]=='inet6':
            addr=fields[1].split('/')[0]
            if addr not in seen:
                continue
            if current!=dev or addr==gw or fields[1]!=addr+'/'+str(prefix.prefixlen) or {'tentative','dadfailed','deprecated'} & set(fields):
                raise ValueError('address conflict')
            seen.remove(addr)
    for addr in addrs:
        if addr in seen:
            todo.append((['addr','add',addr+'/'+str(prefix.prefixlen),'dev',dev,'nodad'],
                         ['addr','del',addr+'/'+str(prefix.prefixlen),'dev',dev]))
    neigh=ip('neigh','show','dev',dev).splitlines()
    match=[line.split() for line in neigh if line.split() and line.split()[0]==gw]
    if match:
        if len(match)!=1 or c['routerMAC'] not in match[0] or 'PERMANENT' not in match[0]:
            raise ValueError('existing gateway neighbor differs')
    else:
        todo.append((['neigh','add',gw,'lladdr',c['routerMAC'],'nud','permanent','dev',dev],
                     ['neigh','del',gw,'dev',dev]))
    defaults=[line.split() for line in ip('route','show','default').splitlines() if line.startswith('default ')]
    if defaults:
        if len(defaults)!=1 or defaults[0][:5]!=['default','via',gw,'dev',dev]:
            raise ValueError('different default route')
    else:
        todo.append((['route','add','default','via',gw,'dev',dev],
                     ['route','del','default','via',gw,'dev',dev]))
    return todo


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('config',type=Path)
    parser.add_argument('--apply',action='store_true')
    args=parser.parse_args()
    if args.config.is_symlink() or not args.config.is_file() or args.config.stat().st_mode & 0o022:
        raise ValueError('unsafe configuration')
    cfg=json.loads(args.config.read_text())
    todo=plan(cfg)
    if not args.apply:
        print(json.dumps([cmd for cmd,_ in todo]))
        return
    undo=[]
    try:
        for cmd,rollback in todo:
            ip(*cmd)
            undo.append(rollback)
        if plan(cfg):
            raise RuntimeError('configuration incomplete')
    except Exception:
        for rollback in reversed(undo):
            try:
                ip(*rollback)
            except subprocess.SubprocessError:
                print('Review rollback',rollback)
        raise
    print('Verified IPv6 guest configuration')


if __name__=='__main__':
    main()
