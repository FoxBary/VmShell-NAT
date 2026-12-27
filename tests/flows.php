<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function flowCheck($ok){if(!$ok) throw new Exception('flow assertion at '.debug_backtrace()[0]['line']);}
$base=CloudNAT\home();
$n=json_decode(file_get_contents($base.'/config.json'),true)['nodes'];
$d=json_decode(file_get_contents(__DIR__.'/../examples/deployment.json'),true);
$d['cn01']['sessionFence']=$d['cn01']['flowSamples']=true;
$p=new CloudNAT\Pool($base.'/flows.db',$n,$d);
$p->applySessionFence('cn01');
foreach ([2,3] as $i) $p->provision(7,101,$i,$i+10,"10.100.1.$i");
$s=$p->snapshot('cn01');
$at=time();
$rows=[];
foreach ($s['guard']['epochs'] as $ip=>$mark) $rows[]=['tcp',$ip,$mark,'198.51.100.'.substr($ip,-1),1234,443,9000];
$send=function($s,$rows)use($p,$at){
    $p->acknowledge('cn01',$s['revision'],$s['digest'],true,['flow_at'=>$at,'flow_status'=>'sampled','flows'=>$rows]);
};
$get=fn()=>$p->traceOutbound('203.0.113.20',9000,'tcp',$at);
$send($s,$rows);$send($s,$rows);
flowCheck(array_column($get(),'owner')===[12,13]);
flowCheck(!$p->traceOutbound('203.0.113.20',9000,'udp',$at));
$p->change(2,12,'suspended');$p->change(2,12,'active');
$s=$p->snapshot('cn01');
$rows[0][3]='198.51.100.99';
$send($s,$rows);
flowCheck(count($get())===2);
$admin=5;$role='viewer';$nonce='token';
$_POST=['cn_trace'=>'1','cn_admin_token'=>'token','trace_direction'=>'out','trace_ip'=>'203.0.113.20','trace_port'=>'9000','trace_at'=>gmdate('Y-m-d H:i:s',$at)];
ob_start();require __DIR__.'/../modules/addons/vmshell_nat/src/trace-form.php';$html=ob_get_clean();
flowCheck(!str_contains($html,'198.51.100.') && $p->adminHistory()[0]['result']==='denied');
$role='security';
ob_start();require __DIR__.'/../modules/addons/vmshell_nat/src/trace-form.php';$html=ob_get_clean();
flowCheck(str_contains($html,'198.51.100.3:443'));
$db=new PDO('sqlite:'.$base.'/flows.db');
$db->exec('UPDATE cn_outbound SET at=1');
$send($s,[]);
flowCheck(!$db->query('SELECT count(*) FROM cn_outbound')->fetchColumn());
echo "PASS · egress collision, stale mark, role filtering, duplicate receipt and expiry\n";

$n['cn01']['slotEgress']=['203.0.113.21'];
$p=new CloudNAT\Pool($base.'/split.db',$n,$d);
$p->applySessionFence('cn01');
foreach ([2,3] as $i) $p->provision(7,101,$i,$i+10,"10.100.1.$i");
$s=$p->snapshot('cn01');
flowCheck($s['guard']['slotEgress']===['203.0.113.21']);
$at=time();
$rows=[];
foreach ($s['guard']['epochs'] as $ip=>$mark) $rows[]=['tcp',$ip,$mark,'198.51.100.1',1234,443,9000];
$p->acknowledge('cn01',$s['revision'],$s['digest'],true,['flow_at'=>$at,'flow_status'=>'sampled','flows'=>$rows]);
foreach (['203.0.113.21'=>12,'203.0.113.20'=>13] as $ip=>$owner)
    flowCheck(array_column($p->traceOutbound($ip,9000,'tcp',$at),'owner')===[$owner]);
foreach (['203.0.113.10','10.100.1.23','127.0.0.1','169.254.1.1','224.1.1.1','::1'] as $bad) {
    $n['cn01']['slotEgress']=[$bad];
    try {new CloudNAT\Pool(':memory:',$n);flowCheck(false);} catch(RuntimeException $e){flowCheck(str_contains($e->getMessage(),'slot egress'));}
}
unset($n['cn01']['slotEgress']);
try {new CloudNAT\Pool($base.'/split.db',$n,$d);flowCheck(false);} catch(RuntimeException $e){flowCheck(str_contains($e->getMessage(),'layout changed'));}
echo "PASS · pinned per-slot egress, attribution and layout drift\n";
$n['cn01']['slotEgress']=['203.0.113.21','203.0.113.22'];
$n['cn01']['allowFallback']=true;
$p=new CloudNAT\Pool($base.'/fail.db',$n,$d);
$p->applySessionFence('cn01');
foreach ([2,3] as $i) $p->provision(7,101,$i,$i+10,"10.100.1.$i");
$old=$p->snapshot('cn01');
$rev=$old['revision'];
$switch=fn($ip,$fail,$v)=>$p->switchOutlet('cn01',$ip,$fail,$v);
foreach (['203.0.113.20','203.0.113.10','203.0.113.77'] as $ip) {
    try {$switch($ip,true,$rev);flowCheck(false);} catch (RuntimeException $e){flowCheck(str_contains($e->getMessage(),'Unapproved'));}
}
flowCheck($switch('203.0.113.21',true,$rev)['revision']===$rev+1);
flowCheck($switch('203.0.113.21',true,$rev+1)['revision']===$rev+1);
try {$switch('203.0.113.21',false,$rev);flowCheck(false);} catch(RuntimeException $e){flowCheck(str_contains($e->getMessage(),'Stale'));}
$p=new CloudNAT\Pool($base.'/fail.db',$n,$d);
$s=$p->snapshot('cn01');
flowCheck($s['guard']['fallback']===['203.0.113.21'] && json_encode($s['leases'])===json_encode($old['leases']));
flowCheck($p->outlet('cn01',0)==='203.0.113.20' && $p->outlet('cn01',1)==='203.0.113.22');
$at=time();
$rows=[];
foreach ([20,21,22] as $suffix) $rows[]=['tcp','10.100.1.2',$s['guard']['epochs']['10.100.1.2'],'198.51.100.1',1234,443,9000+$suffix,'203.0.113.'.$suffix];
$p->acknowledge('cn01',$s['revision'],$s['digest'],true,['flow_at'=>$at,'flow_status'=>'sampled','flows'=>$rows]);
foreach ([20,21,22] as $suffix)
    flowCheck(count($p->traceOutbound('203.0.113.'.$suffix,9000+$suffix,'tcp',$at))===($suffix===22?0:1));
$p->switchOutlet('cn01','203.0.113.21',false,$s['revision']);
flowCheck(!isset($p->snapshot('cn01')['guard']['fallback']) && $p->outlet('cn01',0)==='203.0.113.21');
echo "PASS · failover, revision fence, replay, restore and pre-switch connections\n";
