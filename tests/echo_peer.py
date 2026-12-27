"""Exercise the packaged TLS peer only on loopback."""
from pathlib import Path
import http.client, socket, ssl, subprocess, tempfile, time
root=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as work:
    peer=Path(work)/'peer'
    subprocess.run(['go','build','-o',peer,'./cmd/cloudnat-echo'],cwd=root/'agent',check=True)
    (Path(work)/'cert.conf').write_text('[req]\nprompt=no\ndistinguished_name=dn\nx509_extensions=x\n[dn]\nCN=localhost\n[x]\nsubjectAltName=IP:127.0.0.1\n')
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-config','cert.conf','-nodes','-days','1','-keyout','peer.key','-out','peer.pem'],cwd=work,check=True,stderr=subprocess.PIPE)
    ctx=ssl.create_default_context(cafile=str(Path(work)/'peer.pem'))
    for allowed,status in [('127.0.0.1',200),('192.0.2.1',403)]:
        with socket.socket() as s:
            s.bind(('127.0.0.1',0))
            port=s.getsockname()[1]
        proc=subprocess.Popen([peer,'-listen',f'127.0.0.1:{port}','-allow',allowed,'-cert','peer.pem','-key','peer.key'],cwd=work)
        try:
            for attempt in range(50):
                conn=http.client.HTTPSConnection('127.0.0.1',port,context=ctx,timeout=2)
                try:
                    conn.connect()
                    break
                except ConnectionRefusedError:
                    if proc.poll() is not None: raise
                    time.sleep(.04)
            else: raise RuntimeError('TLS startup failed')
            for method,path,expected in [('GET','/cloudnat-ip',status),('GET','/other',404 if status==200 else 403),('POST','/cloudnat-ip',405 if status==200 else 403)]:
                conn.request(method,path,headers={'X-Forwarded-For':'192.0.2.1'})
                r=conn.getresponse()
                assert r.status==expected and r.getheader('Cache-Control')=='no-store'
                assert r.read()==(b'127.0.0.1\n' if expected==200 else b'')
            conn.close()
        finally:
            proc.terminate()
            proc.wait(timeout=5)
print('PASS · compiled HTTPS echo server, TLS identity, allowlist, untrusted headers, methods and exact route')
