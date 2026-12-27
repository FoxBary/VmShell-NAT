import hashlib, json, os, subprocess, sys, tempfile, zipfile
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'bin'))
from distribute import ROOT, PREFIX, MODULE, distribute

def verify(kind):
    path=ROOT/(PREFIX+kind+'.zip')
    assert Path(str(path)+'.sha256').read_text().split()[0]==hashlib.sha256(path.read_bytes()).hexdigest()
    with zipfile.ZipFile(path) as z:
        members=z.namelist()
        assert len(members)==len(set(members))
        hashes=z.read('SHA256SUMS').decode().splitlines()
        assert hashes==[hashlib.sha256(z.read(k)).hexdigest()+'  '+k for k in sorted(set(members)-{'SHA256SUMS'})]
        assert z.read((MODULE if kind=='whmcs' else 'opt/cloudnat/')+'LICENSE')==(ROOT/'LICENSE').read_bytes()
        if kind=='whmcs':
            assert all(k.startswith(MODULE) and (k.endswith('.php') or k==MODULE+'LICENSE') for k in members if k!='SHA256SUMS')
            z.extractall(tmp)
        else:
            assert all(k.startswith(('etc/systemd/system/','usr/local/sbin/','opt/cloudnat/')) for k in members if k!='SHA256SUMS')
            assert z.getinfo('usr/local/sbin/cloudnat').external_attr>>16 & 0o111
            for k in members:
                if k.endswith('.service'):
                    for line in z.read(k).decode().splitlines():
                        if line.startswith('ExecStart='):
                            for arg in line.split('=',1)[1].split():
                                if arg.startswith(('/opt/','/usr/local/')):assert arg[1:] in members
    return path.read_bytes()

with tempfile.TemporaryDirectory() as d:
    tmp=Path(d)
    distribute(ROOT)
    verify('whmcs')
    for arch in ['amd64','arm64']:verify('linux-'+arch)
    home=tmp/'state'
    home.mkdir(mode=0o700)
    roles=tmp/'access.json'
    roles.write_text('{"1":"owner"}')
    config=home/'config.json'
    nodes=json.loads((ROOT/'examples/config.json').read_text())
    config.write_text(json.dumps(nodes))
    config.chmod(0o600)
    env=dict(os.environ,CLOUDNAT_HOME=str(home),CLOUDNAT_ADMIN_ACCESS=str(roles))
    (tmp/'bin').mkdir()
    pre=tmp/'bin/preflight.php'
    pre.write_bytes((ROOT/'bin/preflight.php').read_bytes())
    def check(ok,admin='1'):
        r=subprocess.run(['php',pre,admin],env=env,capture_output=True)
        assert r.returncode==(0 if ok else 1),(r.stdout,r.stderr)
        assert not (home/'leases.sqlite').exists()
    check(True)
    check(False,'2')
    config.chmod(0o644)
    check(False)
    config.chmod(0o600)
    nodes['nodes']['cn02']=nodes['nodes']['cn01']
    config.write_text(json.dumps(nodes))
    check(False)
    config.write_text((ROOT/'examples/config.json').read_text())
    subprocess.run(['php','-r',"""define('WHMCS',true);function add_hook(...$args){}
        require 'hooks.php'; require 'vmshell_nat.php';
        umask(0022); if (vmshell_nat_activate()['status']!=='success' || umask()!==0022) exit(1);"""],cwd=tmp/MODULE,env=env,check=True)
    assert (home/'leases.sqlite').stat().st_mode & 0o777 == 0o600
    subprocess.run(['php',pre,'1'],env=env,check=True)
print('PASS distribution and preflight')
