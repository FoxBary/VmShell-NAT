"""Mirror a local jail to CloudNAT SSH mappings only. Never edit jail state."""
import argparse
import ipaddress as ip
import json
import os
import re
import stat
import subprocess
import sys

NFT = '/usr/sbin/nft'
CLIENT = '/usr/bin/fail2ban-client'
TABLE = 'cloudnat_f2b_ssh'
RESET = 'add table ip {0}\ndelete table ip {0}\n'.format(TABLE)


def load_secure(path):
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)) as f:
        meta = os.fstat(f.fileno())
        if (not stat.S_ISREG(meta.st_mode) or meta.st_uid or meta.st_mode & 0o022
                or meta.st_size > 65536):
            raise ValueError('unsafe configuration')
        return json.load(f)


def validate(node, cfg):
    if set(cfg) != {'node', 'jail', 'protect', 'ttl'} or cfg['node'] != node['node']:
        raise ValueError('wrong node or schema')
    if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,63}', cfg['jail']):
        raise ValueError('invalid jail')
    if not re.fullmatch(r'[A-Za-z0-9_.-]{1,15}', node['wan']):
        raise ValueError('invalid WAN')
    if type(cfg['ttl']) is not int or not 90 <= cfg['ttl'] <= 600:
        raise ValueError('invalid expiry')
    first, count, business = node['sshStart'], node['slots'], node['start']
    width = node.get('slotsPerIngress', count)
    extra = node.get('extraIngress', [])
    if (any(type(x) is not int for x in (first, count, business, width)) or
            not isinstance(extra, list) or not 1 <= width <= count or
            len(extra) != (count-1)//width or
            not (1 <= count <= 253 and 1024 <= first < first + width <= business <= 65535)):
        raise ValueError('invalid SSH segment')
    reserved = node['reserved']
    if not isinstance(reserved, list) or any(type(p) is not int or not 1 <= p <= 65535 for p in reserved):
        raise ValueError('bad reserved ports')
    if not isinstance(cfg['protect'], list) or not cfg['protect']:
        raise ValueError('explicit management exemptions required')
    protected = [ip.IPv4Network(x) for x in cfg['protect']]
    if any(x.prefixlen == 0 for x in protected):
        raise ValueError('invalid protection range')
    local = [node['ingress'], node['egress'], node['subnet']]
    protected += [ip.IPv4Network(x) for x in local + node.get('slotEgress', []) + node.get('echoPeers', [])]
    for address in [node['ingress']] + extra:
        if str(ip.IPv4Address(address)) != address:
            raise ValueError('invalid ingress')
        protected.append(ip.IPv4Network(address))
    return protected


def render(node, cfg, bans):
    protect = validate(node, cfg)
    if len(bans) > 262144:
        raise ValueError('oversized jail reply')
    addresses = set()
    for token in bans.split():
        addr = ip.ip_address(token)
        if addr.version == 6:
            continue
        if str(addr) != token or addr.is_multicast or addr.is_unspecified or addr.is_loopback:
            raise ValueError('unexpected ban address')
        if not any(addr in subnet for subnet in protect):
            addresses.add(addr)
    if len(addresses) > 4096:
        raise ValueError('too many bans')
    reserved = set(node['reserved'])
    width = node.get('slotsPerIngress', node['slots'])
    ports = []
    for bank, addr in enumerate([node['ingress']] + node.get('extraIngress', [])):
        segment = [str(node['sshStart'] + i) for i in range(min(width,node['slots']-bank*width))
                   if node['sshStart'] + i not in reserved and
                   not any(node['start'] + i * node['size'] <= p < node['start'] + (i+1) * node['size'] for p in reserved)]
        if segment:
            ports.append((addr, ', '.join(segment)))
    if not addresses or not ports:
        return RESET
    lines = [RESET, 'table ip %s {' % TABLE,
             ' set banned { type ipv4_addr; flags timeout; timeout %ds;' % cfg['ttl'],
             '  elements = { %s }' % ', '.join(map(str, sorted(addresses))), ' }',
             ' chain ssh { type filter hook prerouting priority -111; policy accept;',
    ]
    for addr, segment in ports:
        lines.append('  iifname "%s" ip daddr %s ip saddr @banned tcp dport { %s } tcp flags & (syn | ack) == syn ct state new counter drop' %
             (node['wan'], addr, segment))
    lines += [' }', '}', '']
    return '\n'.join(lines)


def run(args, payload=None):
    r = subprocess.run(args, input=payload, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                       universal_newlines=True, timeout=8, check=True)
    return r.stdout


def main():
    parser = argparse.ArgumentParser()
    group = parser.add_mutually_exclusive_group()
    group.add_argument('--apply', action='store_true')
    group.add_argument('--clear', action='store_true')
    opts = parser.parse_args()
    rules = RESET
    if not opts.clear:
        node = load_secure('/etc/cloudnat/node.json')
        cfg = load_secure('/etc/cloudnat/fail2ban.json')
        validate(node, cfg)
        rules = render(node, cfg, run([CLIENT, 'get', cfg['jail'], 'banip']))
    run([NFT, '-c', '-f', '-'], rules)
    if opts.apply or opts.clear:
        run([NFT, '-f', '-'], rules)
    print('CloudNAT Fail2ban: ' + ('cleared' if opts.clear else 'applied' if opts.apply else 'validated'))


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, TypeError, KeyError, subprocess.SubprocessError) as exc:
        sys.exit('CloudNAT Fail2ban: sync failed (%s), existing entries expire independently' % type(exc).__name__)
