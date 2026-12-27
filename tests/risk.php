<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function risk($v){if (!$v)throw new Exception('risk test at '.debug_backtrace()[0]['line']);}
$home=CloudNAT\home();
$n=json_decode(file_get_contents($home.'/config.json'),true)['nodes'];
$file=$home.'/risk.db';
$p=new CloudNAT\Pool($file,$n);
$p->setGuard('cn01',1,'192.0.2.42',true,1);
$cfg=['enabled'=>true,'domains'=>['pool.example.invalid'=>'11.22.33.0/24'],'protect'=>'11.22.33.3'];
$run=fn($ips)=>$p->refreshRisk('cn01',$cfg,fn()=>array_map(fn($ip)=>['ip'=>$ip,'ttl'=>5],$ips));
$rules=fn()=>$p->snapshot('cn01')['guard']['deny'];
$first=$run(['11.22.33.1','11.22.33.3','11.22.34.1','10.0.0.1']);
risk($first['changed'] && $first['errors'] && $rules()===['11.22.33.1/32','192.0.2.42/32']);
$before=$p->snapshot('cn01');
risk(!$run(['11.22.33.1'])['changed'] && $p->snapshot('cn01')['digest']===$before['digest']);
risk($run(['11.22.33.2'])['addresses']===2);
risk($run([])['addresses']===2);
risk($p->guard('cn01')['deny']===['192.0.2.42/32']);
$db=new PDO('sqlite:'.$file);
$db->exec("UPDATE cn_risk_dns SET checked=0,entries='{\"11.22.33.1\":{\"pool.example.invalid\":1}}'");
$p->inspectHealth();
risk(in_array('risk-refresh',array_column($p->alerts('cn01'),'kind')));
risk($rules()===['192.0.2.42/32']);
$run(['11.22.33.1']);
$p->setGuard('cn01',$p->syncState('cn01')['revision'],'11.22.33.0/24',true,1);
risk($rules()===['11.22.33.0/24']);
$p->refreshRisk('cn01',['enabled'=>false],fn()=>throw new Exception('unexpected DNS request'));
risk(!$p->riskStatus('cn01')['entries'] && $rules()===['11.22.33.0/24']);
echo "PASS · risk endpoint approval, rotation, expiry, static rule preservation and stale alerts\n";
$dual=new CloudNAT\Pool($file,$n,['cn01'=>['routed6'=>'2001:db8:1::/64']]);
$cfg['domains']['pool.example.invalid'].=' 2600:1234:abcd::/64 2600:1234:bbbb::/64';
$cfg['protect'].=' 2600:1234:abcd::80/121';
$resolve=fn($host,$family)=>$family===4?[['ip'=>'11.22.33.1']]:
    [['ipv6'=>'2600:1234:abcd:0::2'],['ipv6'=>'2600:1234:abcd::ff'],['ipv6'=>'::1'],['ipv6'=>'2600:1234:bbbb::2']];
try {$p->refreshRisk('cn01',$cfg,$resolve);throw new Exception('v4 node');}catch(RuntimeException $e){risk(str_contains($e->getMessage(),'routed'));}
$d=['cn01'=>['routed6'=>'2001:db8:1::/64'],'cn02'=>['routed6'=>'2600:1234:bbbb::/64']];
$dual=new CloudNAT\Pool($file,$n,$d);
$result=$dual->refreshRisk('cn01',$cfg,$resolve);
risk($result['addresses']===2 && $result['errors']);
$s=$dual->snapshot('cn01');
risk($s['guard']['deny6']===['2600:1234:abcd::2/128'] && $s['guard']['deny']===['11.22.33.0/24']);
$dual->refreshRisk('cn01',['enabled'=>false],$resolve);
risk(!isset($dual->snapshot('cn01')['guard']['deny6']));
echo "PASS · dual stack DNS, IPv6 prefix protection, normalized host scope and legacy payload\n";
