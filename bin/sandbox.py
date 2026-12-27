"""A temporary loopback-only WHMCS addon harness. Does not call SolusVM or nft."""
import json, os, shutil, subprocess, tempfile, sys
from pathlib import Path

root = Path(__file__).resolve().parents[1]
port = int(sys.argv[1]) if len(sys.argv)>1 else 8787
if not 1024<=port<=65535:
    raise ValueError('Invalid port')
with tempfile.TemporaryDirectory() as folder:
    d = Path(folder)
    config = json.loads((root/'examples/config.json').read_text())
    nodes = config['nodes']
    nodes['cn02'] = dict(nodes['cn01'],server=8,products=[102],subnet='10.100.2.0/24',
                         ingress='203.0.113.30',egress='203.0.113.40')
    nodes['cn01'].update(slotEgress=['203.0.113.21'], allowFallback=True)
    deploy = json.loads((root/'examples/deployment.json').read_text())
    deploy['cn02'] = deploy['cn01']
    (d/'config.json').write_text(json.dumps(config))
    (d/'deployment.json').write_text(json.dumps(deploy))
    (d/'access.json').write_text('{"1":"owner"}')
    env = dict(os.environ,CLOUDNAT_ADMIN_ACCESS=str(d/'access.json'),CLOUDNAT_HOME=folder,CLOUDNAT_SECRETS=str(d/'unused'),CLOUDNAT_DEMO='1')
    subprocess.run(['php','bin/cloudnat.php','preview'],cwd=root,env=env,stdout=subprocess.DEVNULL,check=True)
    try:
        subprocess.run(['php','-S',f'127.0.0.1:{port}','-t',folder,str(root/'tests/local/router.php')],
                       cwd=root,env=env,check=True)
    except KeyboardInterrupt:
        pass
