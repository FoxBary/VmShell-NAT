<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function ok6($value){if (!$value) throw new Exception('IPv6 assertion');}
function deny6($fn){try{$fn();}catch(RuntimeException $e){return;}throw new Exception('Expected IPv6 rejection');}
$base=CloudNAT\home();
$n=json_decode(file_get_contents($base.'/config.json'),true)['nodes'];
$n['cn02']=array_replace($n['cn01'],['server'=>8,'subnet'=>'10.100.2.0/24','ingress'=>'203.0.113.11','egress'=>'203.0.113.21']);
$file=$base.'/ipv6.db';
$p=new CloudNAT\Pool($file,$n);
$list="2001:db8::1\n2001:db8::2";
foreach (['::1','ff02::1','fe80::a','1.1.1.1','2001:db8::1 2001:db8::01'] as $bad)
    deny6(fn()=>$p->configureIPv6('cn01',1,1,$bad,1));
$p->configureIPv6('cn01',1,2,$list,1);
deny6(fn()=>$p->configureIPv6('cn02',1,1,$list,1));
deny6(fn()=>$p->configureIPv6('cn01',1,1,$list,1));
ok6($p->inventory()['cn01']['free']===1);
for ($i=0;$i<2;$i++) $p->provision(7,101,1,42,'10.100.1.2');
ok6(count($p->addresses(1,42))===2 && !$p->addresses(1,41));
$p->change(1,42,'suspended');
deny6(fn()=>$p->provision(7,101,2,43,'10.100.1.3'));
ok6(!$p->get(2) && $p->inventory()['cn01']['free']===0);
$p->change(1,42,'retired');
$rev=$p->syncState('cn01')['revision'];
deny6(fn()=>$p->configureIPv6('cn01',$rev,2,"2001:db8::2 2001:db8::3",1));
deny6(fn()=>$p->configureIPv6('cn01',$rev,1,$list,1));
(new PDO('sqlite:'.$file))->exec('UPDATE cn_leases SET release_at=1');
ok6(!$p->reclaim());
$proof=$p->snapshot('cn01');
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],true);
ok6($p->reclaim()===1 && $p->inventory()['cn01']['free']===1);
echo "PASS · IPv6 canonical uniqueness, quotas, ownership, rollback, acknowledged release\n";
