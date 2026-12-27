"""Render isolated WHMCS samples and verify client interactions at two widths."""
import os, subprocess, tempfile, shutil
from pathlib import Path
root=Path(__file__).resolve().parents[1]
chrome=os.environ.get('CHROME') or shutil.which('chromium') or '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'
with tempfile.TemporaryDirectory() as tmp:
    d=Path(tmp)
    shutil.copy(root/'examples/config.json',d)
    env=dict(os.environ,CLOUDNAT_HOME=tmp,CLOUDNAT_DEMO='1')
    env.pop('CLOUDNAT_INVENTORY',None)
    def render(*args):
        return subprocess.check_output(['php',*args],cwd=root,env=env,text=True)
    admin=render('bin/cloudnat.php','preview')
    assert '可售 46 组' in admin and 'IPv6 地址池' in admin
    client=render('-r',"""require 'modules/addons/vmshell_nat/src/bootstrap.php';
    $p=CloudNAT\\pool();$id=1;$client=1;$nonce='';$msg='';
    $snap=$p->snapshot('cn01');
    $p->acknowledge('cn01',$snap['revision'],$snap['digest'],true,['agent_version'=>'0.9.10','closed_ports'=>true]);
    $r=$p->get(1);$n=$p->nodes()['cn01'];$_SESSION=['Language'=>'chinese'];
    require 'modules/addons/vmshell_nat/src/client.php';""")
    client='<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CloudNAT · 客户演示</title><p>本地演示 · 不提交改动</p>'+client.replace('<form method="post"', '<form onsubmit="return false" method="post"')
    assert '自定义转发' in client and 'ssh -p 3001' in client
    for width in [390,1440]:
        page=d/'check.html'
        page.write_text(admin+'''<script>
        const find=q=>document.querySelector(q);
        const tab=name=>find('[data-page="'+name+'"]').click();
        const rows=()=>document.querySelectorAll('tr[data-state]:not([hidden])').length;
        find('[data-jump]').click();
        const search=find('[data-search]');
        search.value='10555'; search.oninput();
        if(rows()!==1 || !find('[data-node]').offsetWidth)throw Error('range');
        search.value='65535'; search.oninput();
        if(rows()!==0)throw Error('empty');
        find('[data-clear]').click();
        if(rows()!==4)throw Error('clear');
        tab('packages');
        const catalog=find('[data-capacity-product]');
        catalog.value='101';catalog.onchange();
        if(!find('[data-capacity-total]').textContent.includes('46 组') ||
          !find('[data-capacity-node]').textContent.includes('14000 – 14999'))throw Error('capacity');
        tab('settings');
        const input=find('[data-view=settings] form input:not([type=hidden])');
        input.value='27';input.dispatchEvent(new Event('input',{bubbles:true}));
        for(const a of document.querySelectorAll('[data-page]')){
            a.click();
            if(!a.hasAttribute('aria-current') || document.documentElement.scrollWidth>innerWidth)throw Error(a.dataset.page);
        }
        tab('settings');
        if(input.value==='27'&&!find('.cn-dirty').hidden)document.body.dataset.test='passed';
        </script>''')
        result=subprocess.run([chrome,'--headless','--disable-background-networking','--no-first-run','--disable-extensions',f'--user-data-dir={d}/profile',f'--window-size={width},900','--dump-dom',page.as_uri()],capture_output=True,text=True,timeout=30,check=True)
        assert 'data-test="passed"' in result.stdout,result.stderr[-300:]
        print('PASS admin navigation, lease search, unsaved form, layout',width)
        page.write_text(client+'''<script>
        const form=document.querySelector('[name=cn_src]').form;
        document.querySelector('[data-value="80"]').click();
        if(form.cn_src.value!='10080'||form.cn_dst.value!='80')throw Error('edit');
        document.querySelector('[data-value=""]').click();
        if(form.cn_dst.value!=''||document.documentElement.scrollWidth>innerWidth)throw Error('reset/layout');
        form.cn_close.click();
        if(!form.cn_dst.disabled)throw Error('close');
        document.querySelector('[data-value=""]').click();
        if(form.cn_dst.disabled||form.cn_close.checked)throw Error('reopen');
        const batch=document.querySelector('[name=cn_lines]');
        batch.closest('details').open=true;
        if(!batch.value.includes('tcp 10080 80')||document.documentElement.scrollWidth>innerWidth)throw Error('batch');
        let exported=false;
        HTMLAnchorElement.prototype.click=function(){exported=this.download==='CloudNAT-1.txt'};
        document.querySelector('[data-export]').click();
        if(exported)document.body.dataset.test='passed';
        </script>''')
        result=subprocess.run([chrome,'--headless','--disable-background-networking','--no-first-run','--disable-extensions',f'--user-data-dir={d}/profile',f'--window-size={width},900','--dump-dom',page.as_uri()],capture_output=True,text=True,timeout=30,check=True)
        assert 'data-test="passed"' in result.stdout
        print('PASS client layout, edit, reset, export',width)
    for name,html in [('preview',admin),('client',client)]:
        (root/'docs'/f'{name}.html').write_text(html)
