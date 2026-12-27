import http.server, ssl, threading, tempfile, subprocess, urllib.parse, json, pathlib

class Handler(http.server.BaseHTTPRequestHandler):
    def handle(self):
        try: super().handle()
        except ConnectionResetError: pass
    def log_message(self,*a): pass
    def do_POST(self):
        form=urllib.parse.parse_qs(self.rfile.read(int(self.headers['Content-Length'])).decode())
        assert form==dict(action=['node-virtualservers'],id=['sample'],key=['dummy'],nodeid=['13'],rdtype=['json'])
        self.send_response(self.server.code)
        self.send_header("Content-Length",str(len(self.server.payload)))
        self.end_headers()
        self.wfile.write(self.server.payload)

with tempfile.TemporaryDirectory() as tmp:
    cert=tmp+'/cert.pem'
    key=tmp+'/key.pem'
    pathlib.Path(tmp+'/config').write_text('[req]\ndistinguished_name=dn\nx509_extensions=ext\n[dn]\n[ext]\nsubjectAltName=IP:127.0.0.1\n')
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-config',tmp+'/config',
                    '-subj','/CN=localhost','-keyout',key,'-out',cert],check=True,stderr=subprocess.PIPE)
    ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(cert,key)
    with http.server.HTTPServer(('127.0.0.1',0),Handler) as server:
        server.socket=ctx.wrap_socket(server.socket,server_side=True)
        threading.Thread(target=server.serve_forever,daemon=True).start()
        def run(code,body,ca=cert):
            server.code,server.payload=code,body
            cfg=dict(url=f'https://127.0.0.1:{server.server_port}/api/admin/command.php',id='sample',key='dummy',ca=ca)
            return subprocess.run(['php','-r',r"""require 'control/SolusInventory.php';
            try {echo json_encode(CloudNAT\SolusInventory::fetch(json_decode($argv[1],true),13));}
            catch(RuntimeException|JsonException $e){fwrite(STDERR,$e->getMessage());exit(2);}""",json.dumps(cfg)],capture_output=True)
        ok=b'{"status":"success","virtualservers":[{"type":"kvm"}]}'
        result=run(200,ok)
        assert result.stdout==b'[{"type":"kvm"}]',result
        assert run(200,ok,'').returncode==2
        for code,body in [(302,ok),(500,ok),(200,b'bad'),(200,b'{"status":"error","virtualservers":[]}')]:
            assert run(code,body).returncode==2
        server.shutdown()
print('PASS · local SolusVM HTTPS transport, CA, protocol, response checks')
