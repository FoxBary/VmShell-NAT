<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use CloudNAT\Pool;
function mcheck($v){if (!$v) throw new Exception('metrics assertion at '.debug_backtrace()[0]['line']);}
$base=CloudNAT\home();
$file=$base.'/metrics.db';
$p=new Pool($file,json_decode(file_get_contents($base.'/config.json'),true)['nodes']);
$db=new PDO('sqlite:'.$file);
$sample=['wan'=>'eth0','boot'=>str_repeat('a',36),'rx_bytes'=>10,'tx_bytes'=>20,'cpu_ticks'=>500,'idle_ticks'=>100,'mem_total'=>100,'mem_available'=>40,'ct_count'=>95,'ct_max'=>100];
$b=['rx_bytes'=>60000010,'tx_bytes'=>0,'cpu_ticks'=>600,'idle_ticks'=>120]+$sample;
$r=Pool::rates($sample,$b,60,300);
mcheck($r['cpu']==80 && $r['rx']==8 && !isset($r['tx']));
mcheck(!Pool::rates($sample,['boot'=>'new']+$b,60,300));
mcheck(!Pool::rates($sample,$b,301,300));
mcheck(!Pool::rates($sample,$b,0,300));
mcheck(!isset(Pool::rates($sample,['wan'=>'other']+$b,60,300)['rx']));
$s=$p->snapshot('cn01');
$push=fn($m)=>$p->acknowledge('cn01',$s['revision'],$s['digest'],true,$m);
try{$p->acknowledge('cn01',0,$s['digest'],true,$sample);throw new Exception('bad receipt accepted');}catch(RuntimeException $e){}
mcheck($p->monitor('cn01')['status']==='missing');
$push($sample);
$db->exec('UPDATE cn_metrics SET at=at-60');
$push($b);
// Fix the synthetic interval even if the two receipts crossed a second boundary.
$db->exec('UPDATE cn_metrics SET at=(SELECT MAX(at) FROM cn_metrics)-60 WHERE at=(SELECT MIN(at) FROM cn_metrics)');
$p->inspectHealth();$p->inspectHealth();
mcheck(count($p->alerts('cn01'))===1 && $p->alerts('cn01')[0]['kind']==='ct');
$id='cn01';ob_start();require __DIR__.'/../modules/addons/vmshell_nat/src/monitor.php';$html=ob_get_clean();
mcheck(str_contains($html,'<svg') && str_contains($html,'8.000 Mbps') && str_contains($html,'待恢复'));
$fragment=true;
ob_start();
require __DIR__.'/../modules/addons/vmshell_nat/src/summary.php';
require __DIR__.'/../modules/addons/vmshell_nat/src/overview.php';
$overview=ob_get_clean();
mcheck(str_contains($overview,'8.000 / —') && str_contains($overview,'UTC · 80%') && str_contains($overview,'95.0%'));
$push(['ct_count'=>88]+$b);$p->inspectHealth();
mcheck(!$p->alerts('cn01')[0]['closed']);
$push(['ct_count'=>80]+$b);$p->inspectHealth();
mcheck($p->alerts('cn01')[0]['closed']);
$db->exec('UPDATE cn_metrics SET at=at-700000');
mcheck(!$p->monitor('cn01')['current']);
$p->inspectHealth();
mcheck($p->alerts('cn01')[0]['kind']==='heartbeat');
$push($sample);mcheck(count($p->monitor('cn01')['series'])===1);
echo "PASS · metrics deltas, rollover, stale data, chart, alert hysteresis, recovery, retention\n";

$profile=json_decode(file_get_contents(__DIR__.'/../examples/deployment.json'),true);
$watch=new Pool($file,json_decode(file_get_contents($base.'/config.json'),true)['nodes'],$profile);
$watch->inspectHealth();
$boundary=fn()=>array_filter($watch->alerts('cn01'),fn($a)=>$a['kind']==='boundary' && !$a['closed']);
mcheck(count($boundary())===1);
$push(['isolateGateway'=>true,'gatewayDNS'=>true,'gatewayNTP'=>false,'sessionFence'=>false,'maxNewTCP'=>0]+$sample);
$watch->inspectHealth();
mcheck(array_values($boundary())[0]['detail']==='gatewayDNS');
$push(['isolateGateway'=>true,'gatewayDNS'=>false,'gatewayNTP'=>false,'sessionFence'=>false,'maxNewTCP'=>0]+$sample);
$watch->inspectHealth();
mcheck(!$boundary());
echo "PASS · gateway deployment drift, missing telemetry and recovery\n";
$tableOpen=fn()=>array_filter($p->alerts('cn01'),fn($a)=>$a['kind']==='tables' && !$a['closed']);
$push(['table_status'=>'changed-before']+$sample);
mcheck(count($tableOpen())===1);
$count=count($p->notices());
foreach (['unreadable-before','garbage','initial','updated'] as $status) {
    $push(['table_status'=>$status]+$sample);
    mcheck(count($tableOpen())===1 && count($p->notices())===$count);
}
$p->acknowledge('cn01',$s['revision'],$s['digest'],false,['table_status'=>'matched']);
mcheck(count($tableOpen())===1);
$push(['table_status'=>'matched']+$sample);
mcheck(!$tableOpen() && count($p->notices())===$count+1);
echo "PASS · firewall drift alert held until successful matching receipt\n";

$bridgePool=new Pool($base.'/bridge-metrics.db',json_decode(file_get_contents($base.'/config.json'),true)['nodes'],['cn01'=>['monitorNativeBridge'=>true]]);
$snap=$bridgePool->snapshot('cn01');
$report=fn($data)=>$bridgePool->acknowledge('cn01',$snap['revision'],$snap['digest'],true,$data);
$report(['bridge_status'=>'matched']);
mcheck(!$bridgePool->alerts('cn01'));
$report(['bridge_status'=>'changed']);
$report(['bridge_status'=>'unreadable']);
$report([]);
mcheck(count($bridgePool->alerts('cn01'))===1 && !$bridgePool->alerts('cn01')[0]['closed']);
$report(['bridge_status'=>'matched']);
mcheck($bridgePool->alerts('cn01')[0]['closed'] && count($bridgePool->notices())===2);
echo "PASS · bridge proof regression, missing reports, deduplicated incident and recovery\n";
