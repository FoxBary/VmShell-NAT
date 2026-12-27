<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function quota($ok){if (!$ok) throw new Exception('quota assertion at '.debug_backtrace()[0]['line']);}
$home=CloudNAT\home();
$file=$home.'/quota.db';
$inventory=$home.'/quota.json';
$n=json_decode(file_get_contents($home.'/config.json'),true)['nodes'];
$services=[];
foreach ([2,3] as $id) $services[$id]=['vmid'=>"kvm$id",'ip'=>"10.100.1.$id",'owner'=>42,'product'=>101,'node'=>'cn01','server'=>7];
file_put_contents($inventory,json_encode(['placementDigest'=>CloudNAT\PlacementConfig::digest($n),'generated'=>time(),'services'=>$services]));
chmod($inventory,0600);
$p=new CloudNAT\Pool($file,$n,[],$inventory);
$plan=['name'=>'Test','trafficGiB'=>1,'mbps'=>50,'overageMbps'=>3,'ports'=>500,'maps'=>4,'ipv6'=>0,'limit'=>5];
foreach ([['trafficGiB'=>0],['overageMbps'=>50],['overageMbps'=>-1]] as $bad) {
    try {$p->savePlan('cn01',101,1,$bad+$plan,1);throw new Exception('invalid limit accepted');}
    catch(RuntimeException $e){}
}
$p->savePlan('cn01',101,1,$plan,1);
foreach ($services as $id=>$s) $p->provision(7,101,$id,42,$s['ip']);
$snap=$p->snapshot('cn01');
$at=time()*1000;
$send=function($delta,$bytes,$ifindex=11)use($p,$snap,$at){
    $p->acknowledge('cn01',$snap['revision'],$snap['digest'],true,['sample_ms'=>$at+$delta,'boot'=>str_repeat('a',36),
        'guests'=>[['vmid'=>'kvm2','ip'=>'10.100.1.2','index'=>$ifindex,'up'=>$bytes,'down'=>0]]]);
};
$send(0,0);
$send(2000,2000000000,12);
quota($p->snapshot('cn01')['digest']===$snap['digest'] && $p->usage(2,42)['gaps']===1);
$send(4000,3073741824,12);
$send(4000,3073741824,12);
$cap=$p->snapshot('cn01');
quota($cap['revision']===$snap['revision']+1 && $cap['guard']['rates']===['10.100.1.2'=>3,'10.100.1.3'=>50]);
quota($p->snapshot('cn01')['digest']===$cap['digest'] && !$p->overageRate(2,43));
quota($p->syncState('cn01')['acknowledged']===$snap['revision']);
$p->acknowledge('cn01',$cap['revision'],$cap['digest'],true);
quota($p->notices()[0]['kind']==='limited');
$p->acknowledge('cn01',$cap['revision'],$cap['digest'],true);
quota(count($p->notices())===2);
$db=new PDO('sqlite:'.$file);
$db->exec("UPDATE cn_usage SET month='2000-01';UPDATE cn_throttle SET month='2000-01'");
$restored=$p->snapshot('cn01');
quota($restored['revision']===$cap['revision']+1 && $restored['guard']['rates']===$snap['guard']['rates']);
quota($p->history()[0]['action']==='traffic-restore' && !$p->overageRate(2,42));
$p->acknowledge('cn01',$restored['revision'],$restored['digest'],false);
quota(count($p->notices())===2);
$p->acknowledge('cn01',$restored['revision'],$restored['digest'],true);
quota($p->notices()[0]['kind']==='restored-rate');
$sent=[];
$p->dispatch(fn($sid)=>(object)['userid'=>42,'server'=>7,'domainstatus'=>'Active','dedicatedip'=>'10.100.1.2','language'=>'en'],
    function($api,$args)use(&$sent){$sent[]=$args['customsubject'];return ['result'=>'success'];},'all');
quota($p->notices()[1]['state']==='superseded' && str_contains(end($sent),'Plan Speed Restored'));
echo "PASS · quota limits, counter gap, duplicate receipt, per-tenant isolation, UTC rollover and audit\n";
