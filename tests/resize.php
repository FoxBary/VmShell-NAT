<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function valid($ok){if (!$ok) throw new Exception('resize assertion line '.debug_backtrace()[0]['line']);}
$home=CloudNAT\home();
$n=json_decode(file_get_contents("$home/config.json"),true)['nodes'];
$n['cn01']['products']=[101,102,103,104,105];
$p=new CloudNAT\Pool("$home/resize.db",$n);
$p->configureIPv6('cn01',1,0,'2001:db8::1 2001:db8::2',1);
foreach ([101=>[100,1],102=>[1000,2],103=>[20,2],104=>[500,1],105=>[1000,3]] as $pid=>[$ports,$ipv6])
    $p->savePlan('cn01',$pid,$p->syncState('cn01')['revision'],['name'=>"Plan $pid",'maps'=>4,'limit'=>10,'ports'=>$ports,'ipv6'=>$ipv6,'mbps'=>$pid,'trafficGiB'=>25],1);
$s=(object)['id'=>22,'userid'=>1,'server'=>7,'packageid'=>101,'dedicatedip'=>'10.100.1.22','domainstatus'=>'Active'];
$p->provision(7,101,22,1,$s->dedicatedip);
$p->map(22,1,'tcp',10080,80);
$p->setSources(22,1,$p->syncState('cn01')['revision'],'192.0.2.7');
$before=$p->get(22);
$run=function($pid)use($p,$s){
    $s->packageid=$pid;
    return $p->runJob($p->enqueue(22,'resize',$s),$s);
};
valid($run(105)==='retry' && $p->get(22)===$before && $p->addressPool('cn01')['free']===1);
valid($run(102)==='sync');
$after=$p->get(22);
valid($after['last']===10999 && array_diff_assoc($before,$after)===['last'=>10099]);
valid($p->addresses(22,1)===['2001:db8::1','2001:db8::2'] && $p->sources(22,1)===['192.0.2.7/32']);
$snap=$p->snapshot('cn01');
valid($snap['guard']['rates'][$s->dedicatedip]===102 && $run(102)==='sync' && $p->snapshot('cn01')['digest']===$snap['digest']);
$p->acknowledge('cn01',$snap['revision'],$snap['digest'],true);
valid($p->notices()[0]['kind']==='resize');
foreach ([103,104] as $pid) valid($run($pid)==='review' && $p->get(22)===$after && $p->subscription(22)['product']===102);
$s->domainstatus='Suspended';
valid($p->runJob($p->enqueue(22,'suspended',$s),$s)==='sync');
valid($p->enqueue(22,'resize',$s)===null && $p->get(22)['state']==='suspended');
echo "PASS · same-node plan upgrade, retained SSH/IP/ACL, capacity rollback, downgrade conflict and suspension\n";
