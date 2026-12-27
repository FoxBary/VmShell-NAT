"""Loopback TLS proxy simulating the two FastCGI TLS parameters, no real network changes."""
from pathlib import Path
import os, subprocess, tempfile, json, ssl, http.server, threading, hashlib, urllib.parse, http.client, socket, time, sqlite3
root=Path(__file__).resolve().parents[1]
os.chdir(root)
with tempfile.TemporaryDirectory() as tmp:
    d=Path(tmp)
    (d/'secrets').mkdir(mode=0o700)
    env=dict(os.environ,CLOUDNAT_SECRETS=str(d/'secrets'),CLOUDNAT_HOME=tmp,CN_TEST_HOME=tmp,CLOUDNAT_DEMO='1')
    def run(*args):
        return subprocess.check_output(args,env=env,text=True).strip()
    (d/'config.json').write_text(Path('examples/config.json').read_text())
    key=run('php','bin/cloudnat.php','init')
    digest=run('php','-r',r"""require 'modules/addons/vmshell_nat/src/PlacementConfig.php';
        echo CloudNAT\PlacementConfig::digest(json_decode(file_get_contents('examples/config.json'),true)['nodes']);""")
    inventory=d/'inventory.json'
    inventory.write_text(json.dumps(dict(generated=int(time.time()),placementDigest=digest,services={
        str(i):dict(vmid='kvm'+str(i),server=7,node='cn01',owner=i,product=101,ip='10.100.1.'+str(i+1)) for i in range(1,5)})))
    inventory.chmod(0o600)
    env['CLOUDNAT_INVENTORY']=str(inventory)
    run('php','bin/cloudnat.php','preview')
    (d/'node.json').write_text(Path('examples/node.json').read_text().replace('REPLACE_WITH_INIT_OUTPUT',key))
    def openssl(*args):
        subprocess.run(['openssl',*args],cwd=d,check=True,stderr=subprocess.PIPE)
    openssl('req','-new','-x509','-newkey','ec','-pkeyopt','ec_paramgen_curve:P-256','-nodes','-days','1','-keyout','ca.key','-out','ca.pem','-subj','/CN=Local test CA','-addext','basicConstraints=critical,CA:TRUE')
    for name in ['server','client']:
        openssl('req','-new','-newkey','ec','-pkeyopt','ec_paramgen_curve:P-256','-nodes','-keyout',name+'.key','-out',name+'.csr','-subj','/CN='+name)
        (d/'ext').write_text('subjectAltName=IP:127.0.0.1\nextendedKeyUsage='+name+'Auth\n')
        openssl('x509','-req','-in',name+'.csr','-CA','ca.pem','-CAkey','ca.key','-CAcreateserial','-days','1','-extfile','ext','-out',name+'.pem')
    cert=ssl.PEM_cert_to_DER_cert((d/'client.pem').read_text())
    (d/'secrets/clients.json').write_text(json.dumps({hashlib.sha256(cert).hexdigest():'cn01'}))
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port=sock.getsockname()[1]
    (d/'router.php').write_text("""<?php
    $_SERVER['SSL_CLIENT_VERIFY']='SUCCESS';
    $_SERVER['SSL_CLIENT_ESCAPED_CERT']=rawurlencode(file_get_contents(getenv('CN_TEST_HOME').'/client.pem'));
    require getcwd().'/control/sync.php';
    """)
    receipts=[]
    drift=[]
    class Proxy(http.server.BaseHTTPRequestHandler):
        def do_POST(self):
            assert self.connection.getpeercert(binary_form=True)==cert
            data=self.rfile.read(int(self.headers['Content-Length']))
            conn=http.client.HTTPConnection('127.0.0.1',port,timeout=4)
            conn.request('POST','/sync',data,{'Content-Type':'application/json'})
            res=conn.getresponse()
            body=res.read()
            if res.status==200 and json.loads(data)['action']=='receipt':
                with sqlite3.connect(d/'leases.sqlite') as db:
                    assert db.execute("select count(*) from cn_metrics where node='cn01' and json_extract(data,'$.wan') is not null").fetchone()[0]>0
                    version,closed=db.execute('select version,closed_ports from cn_agent where node=?',('cn01',)).fetchone()
                    assert version and closed==int(json.loads(data)['ok'])
                    drift.append(db.execute("select count(*) from cn_alerts where kind='tables' and closed is null").fetchone()[0])
                    receipts.append(db.execute('select error,revision=acknowledged from cn_sync').fetchone())
            self.send_response(res.status)
            self.end_headers()
            self.wfile.write(body)
            conn.close()
    ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(d/'server.pem',d/'server.key')
    ctx.load_verify_locations(d/'ca.pem')
    ctx.verify_mode=ssl.CERT_REQUIRED
    with http.server.HTTPServer(('127.0.0.1',0),Proxy) as server:
        server.socket=ctx.wrap_socket(server.socket,server_side=True)
        (d/'link.json').write_text(json.dumps(dict(url='https://127.0.0.1:%s/sync'%server.server_port,ca=str(d/'ca.pem'),cert=str(d/'client.pem'),key=str(d/'client.key'))))
        proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}',str(d/'router.php')],env=env,stderr=subprocess.DEVNULL)
        try:
            threading.Thread(target=server.serve_forever,daemon=True).start()
            for i in range(50):
                if proc.poll()!=None:raise RuntimeError('PHP failed to start')
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1):break
                except OSError:time.sleep(.05)
            subprocess.run(['go','test','-count=1','-run','TestLocalTLS'],env=env,cwd=root/'agent',check=True)
            assert receipts==[('node_apply_failed',0)]+[(None,1)]*4,receipts
            assert drift==[0,0,0,1,0],drift
            print('PASS · simulated table drift via mTLS, SQLite alert and verified recovery')
            print('PASS · mTLS, node binding, failure receipt, retry, SQLite confirmation')
        finally:
            proc.terminate()
            proc.wait()
            server.shutdown()
