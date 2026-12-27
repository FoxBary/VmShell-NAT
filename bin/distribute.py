"""Offline distribution. Never include the local operator's configuration."""
import os, subprocess, tempfile
from release import ROOT, VERSION, Path, archive, sources

PREFIX = 'VmShell-CloudNAT-' + VERSION + '-'
MODULE = 'modules/addons/vmshell_nat/'

def distribute(root):
    files = sources(root)
    module = {k:v for k,v in files.items() if k.startswith(MODULE) and k.endswith('.php')}
    for entry in ['hooks.php','vmshell_nat.php','src/bootstrap.php']:
        if MODULE+entry not in module:
            raise ValueError(entry)
    module[MODULE+'LICENSE']=files['LICENSE']
    archive(root, PREFIX+'whmcs.zip', module)
    node = {'opt/cloudnat/LICENSE':files['LICENSE']}
    for k,v in files.items():
        if k in ('bin/guest_inventory.py','bin/fail2ban_sync.py','deploy/bridge-nft.py','deploy/bridge-guard.sh','deploy/guest-pull.conf','deploy/guest-static6.conf'):
            node['opt/cloudnat/'+k] = v
        if k.startswith('deploy/cloudnat-') and k.split('-')[1].split('.')[0] in ('agent','restore','guests','fail2ban') and k.endswith(('.service','.timer')):
            node['etc/systemd/system/'+Path(k).name] = v
    with tempfile.TemporaryDirectory() as tmp:
        tmp = Path(tmp)
        for k,v in files.items():
            if k.startswith('agent/'):
                (tmp/k).parent.mkdir(exist_ok=True,parents=True)
                (tmp/k).write_bytes(v)
        for arch,machine in [('amd64',62),('arm64',183)]:
            env=dict(os.environ,GOOS='linux',GOARCH=arch,CGO_ENABLED='0',GOFLAGS='',GOWORK='off',
                     GOENV='off',GOPROXY='off',GOTOOLCHAIN='local',GOAMD64='v1',GOARM64='v8.0')
            binary=tmp/'cloudnat'
            subprocess.run(['go','build','-trimpath','-buildvcs=false','-ldflags=-s -w -buildid=','-o',binary,'.'],
                           cwd=tmp/'agent',env=env,check=True)
            data=binary.read_bytes()
            if data[:6]!=b'\x7fELF\x02\x01' or int.from_bytes(data[18:20],'little')!=machine:
                raise ValueError(arch)
            archive(root,PREFIX+'linux-'+arch+'.zip',{**node,'usr/local/sbin/cloudnat':data})

if __name__=='__main__':
    distribute(ROOT)
