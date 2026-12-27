"""Build one cloud-init user-data file from a protected, verified local guest feed."""
import argparse
import base64
import ipaddress
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import time
import uuid
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]


def trusted(path):
    if not path.is_absolute() or path.resolve()!=path:
        raise ValueError('absolute, nonsymlink input required')
    for item in (path,*path.parents):
        info=item.stat()
        if info.st_uid or info.st_mode & 0o022:
            raise ValueError('untrusted input path')
    if not stat.S_ISREG(path.stat().st_mode) or path.stat().st_size>1048576:
        raise ValueError('invalid input file')
    return path.read_bytes()


def mac(value):
    if not re.fullmatch('[0-9a-f][02468ace](:[0-9a-f]{2}){5}',value) or value=='00:00:00:00:00:00':
        raise ValueError('invalid MAC')
    return value


def tenant(cfg,feed,xml,vmid,domain,private,gateway,router,now):
    node=cfg['node']
    if (feed.get('kind')!='cloudnat-guests-v1' or feed.get('node')!=node or
            not re.fullmatch('[0-9a-f]{64}',feed['nonce']) or not -5<=now-feed['generated']<=180 or
            feed.get('issues') or feed.get('_handoff') or not isinstance(feed['services'],dict)):
        raise ValueError('stale or unverified guest feed')
    prefix=ipaddress.IPv6Network(cfg['routed6'])
    subnet=ipaddress.IPv4Network(cfg['subnet'])
    if (prefix.prefixlen<32 or not prefix.subnet_of(ipaddress.IPv6Network('2000::/3'))
            or subnet.prefixlen!=24 or not subnet.is_private):
        raise ValueError('invalid guest networks')
    def address(raw):
        addr=ipaddress.IPv6Address(raw)
        if '%' in raw or str(addr)!=raw or addr not in prefix or addr==prefix.network_address:
            raise ValueError('invalid tenant address')
        return raw
    addresses=None
    seen={address(gateway)}
    for item in feed['services'].values():
        ip=ipaddress.IPv4Address(item['ip'])
        if (item['node']!=node or not re.fullmatch('kvm[1-9][0-9]{0,15}',item['vmid']) or
                ip not in subnet or not 2<=int(ip)-int(subnet.network_address)<=254 or
                not isinstance(item['ipv6'],list) or len(item['ipv6'])>16):
            raise ValueError('invalid guest entry')
        for value in [item['vmid'],str(ip),*map(address,item['ipv6'])]:
            if value in seen:
                raise ValueError('duplicate identity or gateway conflict')
            seen.add(value)
        if item['vmid']==vmid and str(ip)==private:
            addresses=item['ipv6']
    doc=ET.fromstring(xml)
    if (not addresses or doc.findtext('name')!=vmid or doc.findtext('uuid')!=domain or
            str(uuid.UUID(domain))!=domain or doc.get('id') is not None):
        raise ValueError('expected a stopped, matching domain with an IPv6 assignment')
    cards=[i for i in doc.findall('./devices/interface') if i.get('type')=='bridge'
           and i.find('source') is not None and i.find('source').get('bridge')==cfg['lan']]
    if len(cards)!=1 or cards[0].find('mac') is None:
        raise ValueError('ambiguous tenant interface')
    guest=mac(cards[0].find('mac').get('address',''))
    if guest==mac(router):
        raise ValueError('router MAC conflict')
    return dict(interface='auto',mac=guest,routerMAC=router,prefix=str(prefix),gateway=gateway,addresses=addresses)


def render(config,script,unit):
    files=[]
    for path,data,mode in [('/etc/cloudnat/tenant6.json',json.dumps(config).encode(),'0600'),
            ('/opt/cloudnat/deploy/guest6.py',script,'0755'),
            ('/etc/systemd/system/cloudnat-tenant6.service',unit,'0644')]:
        files.append(dict(path=path,owner='root:root',permissions=mode,encoding='b64',
                          content=base64.b64encode(data).decode('ascii')))
    # cloud-final may still be starting. Queue the unit without waiting on other boot jobs.
    payload=dict(write_files=files,runcmd=[['systemctl','daemon-reload'],
            ['systemctl','enable','--now','--no-block','cloudnat-tenant6.service']])
    return '#cloud-config\n'+json.dumps(payload,indent=2)+'\n'


def main():
    p=argparse.ArgumentParser()
    for field in ['vmid','uuid','ipv4','gateway','output']:
        p.add_argument(field)
    args=p.parse_args()
    if not re.fullmatch('kvm[1-9][0-9]{0,15}',args.vmid):
        raise ValueError('invalid VMID')
    def command(*cmd):
        return subprocess.check_output(cmd,timeout=8,text=True,env={'PATH':'/usr/sbin:/usr/bin:/sbin:/bin','LC_ALL':'C'})
    def read():
        cfg={k.lower():v for k,v in json.loads(trusted(Path('/etc/cloudnat/node.json'))).items()}
        feed=json.loads(trusted(Path('/var/lib/cloudnat-inventory/node.json')))
        lan=cfg['lan']
        if not re.fullmatch('[a-zA-Z][a-zA-Z0-9_.-]{0,14}',lan) or not (Path('/sys/class/net')/lan/'bridge').is_dir():
            raise ValueError('invalid tenant bridge')
        router=(Path('/sys/class/net')/lan/'address').read_text().strip()
        gateway=args.gateway+'/'+str(ipaddress.IPv6Network(cfg['routed6']).prefixlen)
        if not any(row.split()[:2]==['inet6',gateway] and not {'tentative','dadfailed','deprecated'} & set(row.split())
                   for row in command('ip','-6','addr','show','dev',lan).splitlines()):
            raise ValueError('gateway not present on bridge')
        domain=command('virsh','-c','qemu:///system','dumpxml',args.vmid)
        return tenant(cfg,feed,domain,args.vmid,args.uuid,args.ipv4,args.gateway,router,int(time.time()))
    c=read()
    payload=render(c,trusted(ROOT/'deploy/guest6.py'),trusted(ROOT/'deploy/cloudnat-tenant6.service'))
    if read()!=c:
        raise ValueError('guest identity changed')
    os.umask(0o077)
    with open(args.output,'x') as f:
        f.write(payload)
        f.flush()
        os.fsync(f.fileno())


if __name__=='__main__':
    main()
