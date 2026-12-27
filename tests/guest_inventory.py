from pathlib import Path
import tempfile,runpy,time
collect=runpy.run_path(str(Path(__file__).resolve().parents[1]/'bin/guest_inventory.py'))['collect']
with tempfile.TemporaryDirectory() as tmp:
    root=Path(tmp)
    (root/'vnet1').mkdir()
    (root/'vnet1/ifindex').write_text('19')
    (root/'vnet1/master').symlink_to('../vmbr1')
    cfg=dict(node='cn01',subnet='10.100.1.0/24',lan='vmbr1')
    data={'generated':int(time.time()),'services':{'1':dict(node='cn01',ip='10.100.1.2',vmid='kvm81')}}
    xml='<domain id="9"><name>kvm81</name><devices><interface type="bridge"><mac address="02:00:00:00:00:01"/><source bridge="vmbr1"/><target dev="vnet1"/></interface></devices></domain>'
    bindings=[]
    result=collect(cfg,data,lambda _:xml,root,bindings)
    assert bindings==['vnet1 19 02:00:00:00:00:01 10.100.1.2']
    assert result['guests']==[dict(vmid='kvm81',tap='vnet1',ip='10.100.1.2',index=19)]
    for invalid in [xml.replace('kvm81','kvm82'),xml.replace('vmbr1','vmbr2')]:
        try:collect(cfg,data,lambda _:invalid,root)
        except ValueError:continue
        raise AssertionError('invalid guest accepted')
    print('PASS · libvirt domain, tap and bridge identity')

    cfg['routed6']='2001:db8:1::/64'
    bindings=[]
    data['services']['1']['ipv6']=['2001:db8:1::2']
    collect(cfg,data,lambda _:xml,root,bindings)
    assert bindings[0].endswith(' 2001:db8:1::2')
    data['services']['1']['ipv6']=['2001:db8:2::3']
    try:collect(cfg,data,lambda _:xml,root,[])
    except ValueError:pass
    else:raise AssertionError('foreign IPv6 address accepted')
    print('PASS · guest IPv6 binding scope')

import json, subprocess
from types import SimpleNamespace
from unittest.mock import patch
publish=collect.__globals__['publish']
with tempfile.TemporaryDirectory() as tmp:
    folder=Path(tmp)
    args=SimpleNamespace(inventory=folder/'inventory.json',config=folder/'node.json',
                         output=folder/'guests.json',bridge_guard=True,bridge_backend='nft')
    args.inventory.write_text(json.dumps({'services':{},'generated':int(time.time())}))
    args.config.write_text(json.dumps(cfg))
    args.output.write_text('old')
    def changed(*a,**kw):
        args.inventory.write_text(args.inventory.read_text()+' ')
        return subprocess.CompletedProcess([],0,stdout='a'*64)
    for failure in [subprocess.CalledProcessError(1,'guard'),changed]:
        with patch.object(subprocess,'run',side_effect=failure):
            try: publish(args)
            except (subprocess.CalledProcessError,ValueError): pass
            else: raise AssertionError('unsafe publication')
        assert args.output.read_text()=='old' and len(list(folder.iterdir()))==3
    with patch.object(subprocess,'run') as proc:
        proc.return_value.stdout='a'*64
        publish(args)
        assert proc.call_args.args[0][-2].endswith('/bridge-nft.py')
    assert json.loads(args.output.read_text())['bridgeDigest']=='a'*64
    for ip in ['10.100.1.0','10.100.1.1','10.100.1.255']:
        data['services']['1']['ip']=ip
        data['generated']=int(time.time())
        try:collect(cfg,data,lambda _:xml,folder)
        except ValueError:pass
        else:raise AssertionError('reserved address accepted')
    print('PASS · guest publication guard failure, inventory race, cleanup and gateway exclusion')
