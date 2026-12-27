"""Build the local tap inventory from trusted VM identities and live libvirt XML."""
import argparse
import fcntl
import sys
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time
import xml.etree.ElementTree as ET
from ipaddress import IPv4Network, IPv4Address, IPv6Address, IPv6Network


def domain_xml(name):
    return subprocess.check_output(['virsh', '-c', 'qemu:///system', 'dumpxml', name],
                                   timeout=5, text=True)


def collect(config, identities, read_xml=domain_xml, interfaces=Path('/sys/class/net'), bindings=None):
    now = int(time.time())
    if not -5 <= now - identities['generated'] <= 180:
        raise ValueError('Expired controller inventory')
    if identities.get('issues') or identities.get('_handoff'):
        raise ValueError('Incomplete or transitional inventory')
    subnet = IPv4Network(config['subnet'])
    rows = []
    seen = set()
    for service in identities['services'].values():
        if service['node'] != config['node']:
            continue
        name = service['vmid']
        ip = IPv4Address(service['ip'])
        if not re.fullmatch('kvm[1-9][0-9]{0,15}', name) or ip not in subnet or ip in (
                subnet.network_address, subnet.network_address+1, subnet.broadcast_address):
            raise ValueError('Invalid guest identity')
        doc = ET.fromstring(read_xml(name))
        if doc.findtext('name') != name:
            raise ValueError('Domain mismatch')
        if 'id' not in doc.attrib:
            continue
        taps = [i.find('target').get('dev') for i in doc.findall('./devices/interface')
                if i.get('type') == 'bridge' and i.find('source') is not None and
                i.find('source').get('bridge') == config['lan'] and i.find('target') is not None]
        if len(taps) != 1 or not re.fullmatch('[a-zA-Z][a-zA-Z0-9_.-]{0,14}', taps[0]):
            raise ValueError('Ambiguous NAT interface')
        tap = taps[0]
        index = int((interfaces / tap / 'ifindex').read_text())
        if (interfaces / tap / 'master').resolve().name != config['lan'] or index < 1:
            raise ValueError('Bridge mismatch')
        for key in (name, ip, index):
            if key in seen:
                raise ValueError('Duplicate inventory identity')
            seen.add(key)
        if bindings is not None:
            cards=[i for i in doc.findall('./devices/interface') if i.find('target') is not None and
                   i.find('target').get('dev')==tap]
            if len(cards)!=1 or cards[0].find('mac') is None:
                raise ValueError('Missing MAC')
            mac=cards[0].find('mac').get('address','').lower()
            if not re.fullmatch('[0-9a-f][02468ace](:[0-9a-f]{2}){5}',mac):
                raise ValueError('Invalid MAC')
            line=f'{tap} {index} {mac} {ip}'
            if config.get('routed6'):
                prefix=IPv6Network(config['routed6'])
                addresses=service['ipv6']
                if not isinstance(addresses,list) or len(addresses)>16:
                    raise ValueError('Invalid IPv6 inventory')
                verified=[]
                for value in addresses:
                    if '%' in value:
                        raise ValueError('Scoped IPv6 not permitted')
                    address=IPv6Address(value)
                    if address not in prefix or address in seen or address==prefix.network_address or str(address)!=value:
                        raise ValueError('Duplicate or invalid IPv6 binding')
                    seen.add(address)
                    verified.append(str(address))
                if verified:
                    line+=' '+','.join(verified)
            bindings.append(line)
        rows.append(dict(vmid=name, ip=str(ip), tap=tap, index=index))
    if time.time() - identities['generated'] > 180:
        raise ValueError('Inventory expired during collection')
    return dict(generated=min(now, identities['generated']), node=config['node'], guests=rows)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('inventory', type=Path)
    parser.add_argument('--config', type=Path, default=Path('/etc/cloudnat/node.json'))
    parser.add_argument('--output', type=Path, default=Path('/etc/cloudnat/guests.json'))
    parser.add_argument('--bridge-guard', action='store_true',
                        help='Enforce bindings on a dedicated static isolated bridge')
    parser.add_argument('--static6',action='store_true',help='Manage owned static IPv6 neighbors on a dedicated nft bridge')
    parser.add_argument('--bridge-backend', choices=['legacy','nft'])
    args = parser.parse_args()
    if args.bridge_backend and not args.bridge_guard:
        parser.error('--bridge-backend requires --bridge-guard')
    with open(args.output.parent/'.cloudnat-guest.lock','a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX)
        publish(args)


def publish(args):
    for path in [args.inventory, args.config]:
        if path.is_symlink() or not path.is_file() or path.stat().st_mode & 0o022:
            raise ValueError('Untrusted input file')
    if args.output.resolve() in (args.inventory.resolve(), args.config.resolve()):
        raise ValueError('Output must be separate')
    cfg = {k.lower(): v for k,v in json.loads(args.config.read_text()).items()}
    if getattr(args,'static6',False) and not (cfg.get('routed6') and args.bridge_guard and args.bridge_backend=='nft'):
        raise ValueError('static6 requires routed6 and native bridge protection')
    raw=args.inventory.read_bytes()
    bindings=[] if args.bridge_guard else None
    result=collect(cfg,json.loads(raw),bindings=bindings)
    def current():
        if args.inventory.read_bytes()!=raw or time.time()-result['generated']>180:
            raise ValueError('Inventory changed or expired during publication')
        if cfg!={k.lower():v for k,v in json.loads(args.config.read_text()).items()}:
            raise ValueError('Node configuration changed')
    stream=tempfile.NamedTemporaryFile(dir=args.output.parent,mode='w',delete=False)
    tmp=Path(stream.name)
    try:
        current()
        if args.bridge_guard:
            deploy=Path(__file__).resolve().parents[1]/'deploy'
            cmd=([sys.executable,'-I',str(deploy/'bridge-nft.py')] if args.bridge_backend=='nft'
                 else ['/bin/bash',str(deploy/'bridge-guard.sh')])
            if getattr(args,'static6',False):
                cmd.append('--static6')
            applied=subprocess.run(cmd+[cfg['lan']],check=True,input=''.join(line+'\n' for line in bindings),
                           text=True,timeout=120,stdout=subprocess.PIPE)
            if args.bridge_backend=='nft':
                digest=applied.stdout.strip()
                if not re.fullmatch('[a-f0-9]{64}',digest):
                    raise ValueError('Missing native bridge proof')
                result['bridgeDigest']=digest
        with stream:
            json.dump(result,stream)
            stream.flush()
            os.fsync(stream.fileno())
        current()
        os.replace(tmp,args.output)
    finally:
        stream.close()
        if tmp.exists():
            tmp.unlink()


if __name__ == '__main__':
    main()
