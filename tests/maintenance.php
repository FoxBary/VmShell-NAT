<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function checkM($b){if (!$b)throw new Exception('maintenance assertion at '.debug_backtrace()[0]['line']);}
function protectedM($fn){try{$fn();}catch(RuntimeException $e){return;}throw new Exception('unprotected transition');}
$home=CloudNAT\home();
$n=json_decode(file_get_contents($home.'/config.json'),true)['nodes'];
$n['cn02']=array_replace($n['cn01'],['server'=>8,'subnet'=>'10.100.2.0/24','ingress'=>'203.0.113.11','egress'=>'203.0.113.21']);
$p=new CloudNAT\Pool($home.'/maintenance.db',$n);
$p->provision(7,101,1,42,'10.100.1.2');
$s=$p->snapshot('cn01');
$p->setMaintenance('cn01',0,true,'Storage work',1);
checkM($p->snapshot('cn01')['digest']===$s['digest']);
checkM($p->inventory()['cn01']['free']===0 && $p->inventory()['cn02']['free']===50);
checkM($p->inventory()['cn01']['plans'][101]['available']===0);
$p->change(1,42,'suspended');
$p->change(1,42,'active');
$p->setGuard('cn01',$p->syncState('cn01')['revision'],'192.0.2.5',true,1);
$p->provision(8,101,2,42,'10.100.2.2');
$service=fn($id)=>(object)['id'=>$id,'userid'=>43,'packageid'=>101,'dedicatedip'=>"10.100.1.$id",'domainstatus'=>'Active','server'=>7];
foreach ([3,4,5] as $id) {
    $job=$p->enqueue($id,'create',$service($id));
    checkM($p->runJob($job,$service($id))==='held' && !$p->get($id));
    checkM($p->jobs()[0]['attempts']===0 && $p->enqueue($id,'create',$service($id))===$job);
}
checkM(!$p->dueJobs() && $p->maintenance('cn01')['waiting']===3);
checkM($p->enqueue(5,'retired',$service(5))===null);
checkM($p->maintenance('cn01')['waiting']===2);
$version=$p->maintenance('cn01')['id'];
protectedM(fn()=>$p->setMaintenance('cn01',$version,false,'No receipt',1));
$now=$p->snapshot('cn01');
$p->acknowledge('cn01',$now['revision'],$now['digest'],true);
protectedM(fn()=>$p->setMaintenance('cn01',0,false,'Stale form',1));
$p->setMaintenance('cn01',$version,false,'Checked',1);
$due=$p->dueJobs();
checkM(array_column($due,'service')===[3,4]);
checkM($p->runJob($due[0]['id'],$service(3))==='sync');
$other=$service(4);$other->userid=50;
checkM($p->runJob($due[1]['id'],$other)==='review');
checkM($p->get(3)['ssh']===3002 && !$p->get(5) && !$p->get(4));
$offline=new CloudNAT\Pool($home.'/offline.db',$n,[],$home.'/no-inventory.json');
$offline->setMaintenance('cn01',0,true,'Offline',1);
$job=$offline->enqueue(7,'create',$service(7));
checkM($offline->runJob($job,$service(7))==='held' && !$offline->get(7));
$proof=$offline->snapshot('cn01');
$offline->acknowledge('cn01',$proof['revision'],$proof['digest'],true);
$offline->setMaintenance('cn01',1,false,'Release',1);
checkM($offline->runJob($job,$service(7))==='retry' && !$offline->get(7));
echo "PASS · node maintenance, no revision churn, hold, cancellation, resume and owner recheck\n";

$file=$home.'/drain.json';
$p=new CloudNAT\Pool($home.'/drain.db',$n,[],$file);
$p->setMaintenance('cn01',0,true,'draining',1);
$ver=$p->maintenance('cn01')['id'];
$archive=fn()=>$p->setArchived('cn01',$ver,true,'end of service',1);
$ack=function()use($p){
    $s=$p->snapshot('cn01');
    $p->acknowledge('cn01',$s['revision'],$s['digest'],true);
};
$db=new PDO('sqlite:'.$home.'/drain.db');
$db->exec('UPDATE cn_maintenance SET at=at-5');
$feed=function($count,$offset=1,$unassigned=[])use($file,$n,$p){
    file_put_contents($file,json_encode(['placementDigest'=>CloudNAT\PlacementConfig::digest($n),
        'generated'=>$p->maintenance('cn01')['at']+$offset,'unassigned'=>$unassigned,'guestCounts'=>['cn01'=>$count],'services'=>[],'issues'=>[]]));
    chmod($file,0600);
};
protectedM($archive);
$feed(0);
protectedM($archive);
$ack();
$feed(0,-1);
protectedM($archive);
$feed(0,1,[7=>[101=>1]]);
protectedM($archive);
$feed(1);
protectedM($archive);
$feed(0);
$pending=$p->enqueue(11,'create',$service(11));
protectedM($archive);
checkM($p->runJob($pending,$service(11))==='held');
protectedM($archive);
$p->enqueue(11,'retired',$service(11));
$archive();
protectedM($archive);
$archived=$p->maintenance('cn01')['id'];
protectedM(fn()=>$p->setMaintenance('cn01',$archived,false,'bypass',1));
checkM($p->inventory()['cn01']['free']===0 && $p->inventory()['cn02']['free']===50);
$ack();
$p->setArchived('cn01',$archived,false,'return',1);
$rev=$p->maintenance('cn01')['id'];
protectedM(fn()=>$p->setMaintenance('cn01',$rev,false,'old receipt',1));
$ack();
$p->setMaintenance('cn01',$rev,false,'verified',1);
checkM($p->inventory()['cn01']['free']===50);
checkM(!CloudNAT\AdminAccess::allowed('network','archive'));
echo "PASS · drain checks, archived capacity, stale requests, restore and fresh receipt\n";
