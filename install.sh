#!/usr/bin/env bash
# VmShell-NAT Linux node installer. No credentials are read from GitHub.
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
version=0.9.37
deps=no
if [[ ${1:-} == --with-deps ]]; then deps=yes; shift; fi
mode=${1:---install}
case "$mode" in
  --help|-h) echo 'bash install.sh [--with-deps] [--install | --enable | --verify [amd64|arm64]]'; exit 0;;
  --install|--enable) [[ $# -le 1 && $(uname -s) == Linux && $EUID == 0 ]] || { echo 'Linux root required' >&2; exit 1; };;
  --verify) [[ $# -le 2 ]] || exit 2;;
  *) echo 'Unknown option' >&2; exit 2;;
esac
case "${2:-$(uname -m)}" in
  x86_64|amd64) arch=amd64; digest=7d28b363871d2d6e288f971c0883814fa854b2291caff7127be433a0563bede5;;
  aarch64|arm64) arch=arm64; digest=e09ee641f304dcc229edeabef386b2e47966a8fdaf625e345adca041ea93c526;;
  *) echo 'Unsupported architecture' >&2; exit 1;;
esac
if [[ $mode != --verify ]]; then
  [[ -d /run/systemd/system ]] || { echo 'systemd required' >&2; exit 1; }
  if [[ $deps == yes ]]; then
    if command -v apt-get >/dev/null; then
      apt-get update
      DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends python3 iproute2 nftables curl ca-certificates util-linux
    elif command -v dnf >/dev/null; then
      dnf install -y python3 iproute nftables curl ca-certificates util-linux
    else
      echo 'Automatic dependencies require apt-get or dnf' >&2
      exit 1
    fi
  fi
  if ! command -v python3 >/dev/null || ! command -v ip >/dev/null || [[ ! -x /usr/sbin/nft ]]; then
    echo "Retry with --with-deps on a dedicated test node." >&2
    echo 'Install python3, iproute2 (RHEL: iproute), nftables and curl first.' >&2
    exit 1
  fi
  exec 9>/run/cloudnat-install.lock
  flock -n 9 || { echo 'Installer busy' >&2; exit 1; }
fi
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
name=VmShell-CloudNAT-$version-linux-$arch.zip
curl -q --proto '=https' --proto-redir '=https' --max-time 180 --retry 3 -fsSL \
  "https://github.com/FoxBary/VmShell-NAT/releases/download/v$version/$name" -o "$tmp/node.zip"
python3 -I - "$tmp" "$digest" "$mode" <<'PY'
import hashlib, ipaddress, json, os, stat, subprocess, sys, tempfile, zipfile
from pathlib import Path
tmp, digest, mode = sys.argv[1:]
archive = Path(tmp)/'node.zip'
def require(ok, msg):
    if not ok:
        raise SystemExit(msg)
require(hashlib.sha256(archive.read_bytes()).hexdigest()==digest,'SHA-256 mismatch')
agent=Path('/usr/local/sbin/cloudnat')
base=Path('/etc/cloudnat')
units=Path('/etc/systemd/system')
service=units/'cloudnat-agent.service'
timer=units/'cloudnat-agent.timer'
license_file=Path('/opt/cloudnat/LICENSE')
with zipfile.ZipFile(archive) as z:
    files={p:z.read(str(p)[1:]) for p in (agent,service,timer,license_file)}
print('Verified',digest,flush=True)
if mode=='--verify':
    sys.exit(0)
def secure(p, directory=False):
    st=p.lstat()
    require((stat.S_ISDIR(st.st_mode) if directory else stat.S_ISREG(st.st_mode))
            and st.st_uid==0 and not st.st_mode & 0o022, 'Unsafe path: '+str(p))
def run(*args,**kwargs):
    return subprocess.run(args,check=True,**kwargs)
for p in [base,agent.parent,units,license_file.parent]:
    p.mkdir(parents=True,exist_ok=True,mode=0o700 if p==base else 0o755)
    secure(p,True)
    require(p.resolve()==p,'Unexpected symlink: '+str(p))
# Refuse collisions before writing any executable or unit.
for p,data in files.items():
    if p.exists() or p.is_symlink():
        secure(p)
        require(p.read_bytes()==data,'Existing installation differs; refusing overwrite: '+str(p))
        if p==agent:require(os.access(p,os.X_OK),'Existing agent not executable')
def put(p,data,perm):
    if p.exists():return
    with tempfile.NamedTemporaryFile(dir=p.parent,delete=False) as f:
        try:
            f.write(data)
            f.flush()
            os.fchmod(f.fileno(),perm)
            os.fsync(f.fileno())
            os.link(f.name,p)
        finally:
            os.unlink(f.name)
for p,data in files.items():
    put(p,data,0o755 if p==agent else 0o644)
run('systemctl','daemon-reload')
print('Agent installed. Existing credentials and firewall preserved.',flush=True)
if mode!='--enable':
    print('Prepare /etc/cloudnat/node.json, link.json and mTLS files, then run with --enable.')
    sys.exit(0)
node,link=base/'node.json',base/'link.json'
for p in (node,link):secure(p)
cfg=json.loads(node.read_text())
conn=json.loads(link.read_text())
for field in ('ca','cert','key'):
    p=Path(conn[field])
    require(p.parent==base,'Certificate paths must be in /etc/cloudnat')
    secure(p)
    if field=='key':require(not p.stat().st_mode & 0o077,'Client key must be private')
require(1<=int(conn.get('timeout',15))<=15,'Custom timeout requires the matching bin/bundle.php units')
require(Path('/proc/sys/net/ipv4/ip_forward').read_text().strip()=='1','Enable IPv4 forwarding on the dedicated gateway first')
def addresses(dev):
    result=run('ip','-j','-4','addr','show','dev',dev,stdout=subprocess.PIPE)
    return {a['local'] for row in json.loads(result.stdout) for a in row['addr_info']}
wan=addresses(cfg['wan'])
lan=addresses(cfg['lan'])
require(cfg['wan']!=cfg['lan'] and str(ipaddress.ip_network(cfg['subnet'])[1]) in lan,'Check dedicated LAN gateway')
require({cfg['ingress'],cfg['egress'],*cfg.get('extraIngress',[]),*cfg.get('slotEgress',[])}<=wan,'Missing WAN IPv4')
rules=run(str(agent),'-config',str(node),'-pull',str(link),'-preview-pull',stdout=subprocess.PIPE).stdout
require(rules,'Empty policy')
run('/usr/sbin/nft','-c','-f','-',input=rules)
for unit in (service,timer):
    actual=run('systemctl','show','--property=FragmentPath','--value',unit.name,stdout=subprocess.PIPE).stdout.decode().strip()
    require(actual==str(unit),'Unexpected systemd unit')
    require(not run('systemctl','show','--property=DropInPaths','--value',unit.name,stdout=subprocess.PIPE).stdout.strip(),'Review systemd overrides first')
run('systemctl','start',service.name)
run('systemctl','enable','--now',timer.name)
run('systemctl','is-active','--quiet',timer.name)
run('systemctl','is-enabled','--quiet',timer.name)
print('First sync succeeded. cloudnat-agent.timer active and enabled.')
PY
