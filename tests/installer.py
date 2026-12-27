"""Exercise the actual installer payload in temporary paths, without root."""
import hashlib, os, subprocess, sys, tempfile, zipfile, json
from pathlib import Path
root=Path(__file__).resolve().parents[1]
script=(root/'install.sh').read_text()
subprocess.run(['bash','-n',root/'install.sh'],check=True)
version=script.split('version=',1)[1].splitlines()[0]
for arch in ('arm64','amd64'):
    archive=root/f'VmShell-CloudNAT-{version}-linux-{arch}.zip'
    sha=hashlib.sha256(archive.read_bytes()).hexdigest()
    assert f'arch={arch}; digest={sha}' in script
payload=script.split("<<'PY'\n")[1].split('\nPY\n')[0]
with tempfile.TemporaryDirectory() as d:
    base=Path(d).resolve()
    test=base/'installer.py'
    code=payload.replace('str(p)[1:]', 'str(p.relative_to(tmp))').replace('st.st_uid==0','st.st_uid==os.getuid()')
    for prefix in ['/etc/','/usr/local/','/opt/','/proc/']:
        code=code.replace("Path('"+prefix,"Path('"+str(base)+prefix)
    # Stand in for systemd, controller, iproute and nft, never invoke real tools.
    code=code.replace('return subprocess.run(args,check=True,**kwargs)', '''
    with open("calls","a") as f: print(*args,file=f)
    if args[0]=="ip":
        data=[{"addr_info":[{"local":a} for a in ["203.0.113.10","203.0.113.20","10.100.1.1"]]}]
        out=json.dumps(data).encode()
    elif "-preview-pull" in args:out=b"rules"
    elif args[0]=="/usr/sbin/nft":
        assert args[1:]==("-c","-f","-") and kwargs["input"]==b"rules"
        if os.getenv("REJECT"):raise SystemExit(2)
        out=b""
    elif "--property=FragmentPath" in args:out=str(units/args[-1]).encode()
    else:out=b""
    return subprocess.CompletedProcess(args,0,out)
''')
    test.write_text(code)
    log=base/'calls'
    def run(mode,ok=True,reject=False):
        log.write_text('')
        r=subprocess.run([sys.executable,test,str(base),sha,mode],cwd=d,capture_output=True,env=dict(os.environ,REJECT='1' if reject else ''))
        assert (r.returncode==0)==ok,r.stderr
        return log.read_text()
    a=base/'node.zip'
    a.write_bytes(b'bad')
    assert not run('--install',False)
    a.write_bytes(archive.read_bytes())
    assert not run('--verify')
    assert run('--install')=='systemctl daemon-reload\n'
    assert 'systemctl start' not in run('--enable',False)
    cfg=base/'etc/cloudnat'
    for name in ['node.json','link.json']:
        (cfg/name).write_text((root/'examples'/name).read_text().replace('/etc/cloudnat/',str(cfg)+'/'))
    for name in ['client.key','ca.pem','client.pem']:
        (cfg/name).touch(mode=0o600)
    ip=base/'proc/sys/net/ipv4/ip_forward'
    ip.parent.mkdir(parents=True)
    ip.write_text('1')
    calls=run('--enable',False,True)
    assert 'nft -c' in calls and 'systemctl start' not in calls
    calls=run('--enable')
    assert calls.index('-preview-pull')<calls.index('nft -c')<calls.index('systemctl start')<calls.index('enable --now')
    binary=base/'usr/local/sbin/cloudnat'
    binary.write_bytes(b'custom')
    assert not run('--install',False) and binary.read_bytes()==b'custom'
print('PASS installer archives, tamper, staging, missing config, rejected rules, activation order and collision')
