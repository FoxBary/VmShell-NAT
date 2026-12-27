import http.client,subprocess,socket,time,sys,re,urllib.parse
from pathlib import Path
root=Path(__file__).resolve().parents[1]
with socket.socket() as s:
    s.bind(('127.0.0.1',0))
    port=s.getsockname()[1]
import os,signal
proc=subprocess.Popen([sys.executable,'bin/sandbox.py',str(port)],cwd=root,start_new_session=True)
try:
    for i in range(50):
        if proc.poll()!=None:raise RuntimeError('sandbox stopped')
        try:
            with socket.create_connection(('127.0.0.1',port),timeout=.2):break
        except OSError:time.sleep(.05)
    cookie=''
    def page(data=None,headers=None):
        global cookie
        c=http.client.HTTPConnection('127.0.0.1',port,timeout=3)
        c.request('GET' if data is None else 'POST','/',None if data is None else urllib.parse.urlencode(data),
                  {**(headers or {}),'Cookie':cookie,'Content-Type':'application/x-www-form-urlencoded'})
        r=c.getresponse()
        cookie=r.getheader('Set-Cookie',cookie).split(';')[0]
        html=r.read().decode()
        assert r.status==200 and 'Warning:' not in html and 'Fatal error' not in html,html[-300:]
        c.close()
        return html
    def fields(html):
        return dict(re.findall('name="([^"]+)"[^>]*?value="([^"]*)"',html))
    html=page()
    form=next(f for f in html.split('<form method="post">') if 'value="cn02"' in f and 'config[start]' in f)
    target=fields(form.split('</form>')[0])
    shared={k:target[k] for k in ('cn_admin_token','cn_policy','cn_version')}
    target.update({'cn_action':'preview','config[start]':'12000'})
    for token in ('bad',shared['cn_admin_token']):
        fragment=page(headers={'X-CloudNAT-Overview':token})
        assert ('data-cn-summary' in fragment)==(token!='bad')
        assert '<form' not in fragment and 'cn_admin_token' not in fragment and '<script' not in fragment
    import tempfile,shutil
    chrome=os.environ.get('CHROME') or shutil.which('chromium') or '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'
    with tempfile.TemporaryDirectory() as profile:
        result=subprocess.run([chrome,'--headless','--disable-background-networking','--no-first-run','--disable-extensions',
            f'--user-data-dir={profile}','--virtual-time-budget=35000','--dump-dom',f'http://127.0.0.1:{port}/'],
            capture_output=True,text=True,timeout=40,check=True)
        assert 'aria-live="polite">🟢 概览更新' in result.stdout, re.findall('aria-live="polite">.{0,120}',result.stdout)
    print('PASS · Chrome live overview, session token and read-only fragment')
    html=page(target)
    assert '变更预览' in html
    html=page(dict(shared,cn_action='commit',cn_ticket=fields(html)['cn_ticket']))
    assert '版本已保存' in html and '12000–61999' in html
    assert '12000–61999' in page()
    form=next(f for f in page().split('<form method="post">') if 'value="cn02"' in f and 'name="product"' in f)
    package=fields(form.split('</form>')[0])
    package.update(cn_action='plan',name='Basic',ports=200,maps=5,limit=7,ipv6=0)
    assert '请求验证失败' in page(dict(package,cn_admin_token='bad'))
    assert '可售 7 台' in page(package)
    assert '请刷新后重试' in page(package)
    assert '#102 · Basic' in page()
    package.update(cn_action='reset-plan',cn_version=int(package['cn_version'])+1)
    assert '#102 · Basic' not in page(package)
    trace=dict(cn_trace=1,trace_ip='203.0.113.10',trace_port=10080,trace_proto='tcp',trace_at='2020-01-01 02:03:04',cn_admin_token=shared['cn_admin_token'])
    assert '没有有效回执' in page(trace)
    assert '请刷新页面后重新查询' in page(dict(trace,cn_admin_token='invalid'))
    print('PASS · trace no evidence and wrong token')
    print('PASS · product form, CSRF, stale revision, reset')
    for mode in ('failover','restore'):
        html=page()
        form=next(f for f in html.split('<form class="cn-grid" method="post">')[1:] if 'value="outlet-preview"' in f.split('</form>')[0])
        data=fields(form.split('</form>')[0])
        data.update(cn_action='outlet-preview',primary='203.0.113.21',mode=mode,reason='lab')
        review=page(data)
        assert '确认提交' in review
        saved=page(dict(data,cn_action='outlet-commit',cn_ticket=fields(review)['cn_ticket']))
        assert '出口策略已保存' in saved
        assert ('203.0.113.21 → 203.0.113.20' in page())==(mode=='failover')
    print('PASS · HTTP outlet switch and restore across reloads')
    print('PASS · local HTTP, session, node selection, preview, save and reload')
finally:
    if proc.poll() is None:os.killpg(proc.pid,signal.SIGINT)
    proc.wait(timeout=5)
