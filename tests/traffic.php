<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function trafficCheck($ok){if (!$ok) throw new Exception('usage assertion at '.debug_backtrace()[0]['line']);}
$base=CloudNAT\home();
$file=$base.'/usage.db';
$inventory=$base.'/usage.json';
file_put_contents($inventory,json_encode(['placementDigest'=>CloudNAT\PlacementConfig::digest(json_decode(file_get_contents($base.'/config.json'),true)['nodes']),'generated'=>time(),'services'=>[1=>['vmid'=>'kvm81','server'=>7,'product'=>101,'owner'=>42,'ip'=>'10.100.1.2','node'=>'cn01']]]));
chmod($inventory,0600);
$p=new CloudNAT\Pool($file,json_decode(file_get_contents($base.'/config.json'),true)['nodes'],[],$inventory);
$p->savePlan('cn01',101,1,['name'=>'Basic','trafficGiB'=>1,'limit'=>10,'ports'=>500,'maps'=>8,'ipv6'=>0],1);
$p->provision(7,101,1,42,'10.100.1.2');
$s=$p->snapshot('cn01');
$ms=time()*1000;
$push=function($sec,$up,$down,$idx=11,$vm='kvm81')use($p,$s,$ms){
    $p->acknowledge('cn01',$s['revision'],$s['digest'],true,['sample_ms'=>$ms+$sec*1000,'boot'=>str_repeat('a',36),
        'guests'=>[['vmid'=>$vm,'ip'=>'10.100.1.2','index'=>$idx,'up'=>$up,'down'=>$down]]]);
};
$push(0,1000,2000,11,'kvm88');
trafficCheck(!$p->usage(1,42));
$push(0,1000,2000);
$push(2,900001000,2000);
$push(2,999999999,2000);
trafficCheck($p->usage(1,42)['up']===900000000 && !$p->usage(1,41));
trafficCheck($p->notices()[0]['kind']==='traffic');
$push(4,900001000,200002000);
$push(5,900001000,200002000);
trafficCheck($p->usage(1,42)['down']===200000000 && count($p->notices())===2 && $p->notices()[0]['kind']==='exhausted');
$push(6,1,2);
$push(7,900000,900000,12);
trafficCheck($p->usage(1,42)['gaps']===2 && $p->usage(1,42)['up']===900000000);
$p->change(1,42,'suspended');
trafficCheck($p->usage(1,42)['at']===null);
echo "PASS · VMID binding, guest traffic, deduplication, quota alerts, tap reuse and reset\n";
