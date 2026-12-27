from pathlib import Path
import base64
import json
import runpy
import copy

seed=runpy.run_path('bin/tenant6_seed.py')
domain='f7dbbb75-bbbe-4868-b91a-f8cd7444bd1b'
xml=f'''<domain><name>kvm12</name><uuid>{domain}</uuid><devices>
<interface type="bridge"><source bridge="vmbr1"/><mac address="02:00:00:00:00:02"/></interface>
</devices></domain>'''
cfg={'node':'cn01','lan':'vmbr1','subnet':'10.100.1.0/24','routed6':'2001:db8:1::/64',
     'publicKey':'MUST_NOT_LEAK'}
feed={'node':'cn01','kind':'cloudnat-guests-v1','nonce':'a'*64,'generated':1000,'services':{
    '0':dict(node='cn01',vmid='kvm12',ip='10.100.1.2',ipv6=['2001:db8:1::2']),
    '1':dict(node='cn01',vmid='kvm99',ip='10.100.1.3',ipv6=['2001:db8:1::3'])}}
def build(doc=xml,inventory=feed,now=1010,private='10.100.1.2',router='02:00:00:00:00:01'):
    return seed['tenant'](cfg,inventory,doc,'kvm12',domain,private,'2001:db8:1::1',router,now)
expected=json.loads(Path('examples/tenant6.json').read_text())
expected['interface']='auto'
assert build()==expected
for change in [dict(now=1181),dict(now=990),dict(private='10.100.1.3'),dict(doc=xml.replace(domain,'wrong')),
               dict(doc=xml.replace('vmbr1','bad')),dict(doc=xml.replace('<domain>', '<domain id="12">')),
               dict(inventory=dict(feed,node='cn02')),dict(router='02:00:00:00:00:02')]:
    try:build(**change)
    except ValueError:continue
    raise AssertionError(change)
for bad in ['2001:db8:1::2','2001:db8:1::1','2001:db8:2::4']:
    changed=copy.deepcopy(feed)
    changed['services']['1']['ipv6']=[bad]
    try:build(inventory=changed)
    except ValueError:continue
    raise AssertionError('unsafe assignment')
script=Path('deploy/guest6.py').read_bytes()
unit=Path('deploy/cloudnat-tenant6.service').read_bytes()
payload=seed['render'](build(),script,unit)
assert payload.startswith('#cloud-config\n')
data=json.loads(payload.split('\n',1)[1])
files={f['path']:base64.b64decode(f['content'],validate=True) for f in data['write_files']}
assert len(files)==3 and json.loads(files['/etc/cloudnat/tenant6.json'])==expected
assert files['/opt/cloudnat/deploy/guest6.py']==script and files['/etc/systemd/system/cloudnat-tenant6.service']==unit
assert data['runcmd'][-1]==['systemctl','enable','--now','--no-block','cloudnat-tenant6.service']
for bad in [b'2001:db8:1::3',b'kvm99',b'MUST_NOT_LEAK',b'a'*64,b'10.100.1.3']:
    assert bad not in b''.join(files.values())+payload.encode()
print('PASS · single tenant seed, stopped domain, binding, freshness and disclosure checks')
