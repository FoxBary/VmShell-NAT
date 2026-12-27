<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use CloudNAT\Pool;
function inletCheck($ok){if(!$ok)throw new Exception('inlet assertion '.debug_backtrace()[0]['line']);}
$home=CloudNAT\home();
$n=json_decode(file_get_contents($home.'/config.json'),true)['nodes']['cn01'];
$n['slots']=101;
$n['slotsPerIngress']=50;
$n['extraIngress']=['203.0.113.11','203.0.113.12'];
foreach (['203.0.113.10','203.0.113.20','203.0.113.11','10.100.1.5','invalid'] as $bad) {
    try {new Pool($home.'/bad-inlet.db',['cn01'=>['extraIngress'=>['203.0.113.11',$bad]]+$n]);}
    catch(RuntimeException $e){continue;}
    throw new Exception('accepted invalid inlet');
}
$p=new Pool($home.'/inlets.db',['cn01'=>$n]);
for($i=1;$i<=101;$i++){
    $r=$p->provision(7,101,$i,1,'10.100.1.'.($i+1));
    inletCheck($r['ssh']===3001+($i-1)%50 && $r['first']===10000+(($i-1)%50)*1000 && $r['last']===$r['first']+999);
}
$p->map(51,1,'tcp',10080,443);
$s=$p->snapshot('cn01');
inletCheck($s['guard']['extraIngress']===$n['extraIngress'] && $s['guard']['slotsPerIngress']===50);
$p->acknowledge('cn01',$s['revision'],$s['digest'],true);
foreach ([10=>1,11=>51,12=>101] as $octet=>$service) {
    foreach ([3001,10080] as $port) {
        $trace=$p->traceInbound('203.0.113.'.$octet,$port,'tcp',time());
        inletCheck(count($trace['matches'])===1 && $trace['matches'][0]['service']===$service);
        if ($port===10080) inletCheck($trace['matches'][0]['destination']===($service===51?443:10080));
    }
}
inletCheck(!$p->traceInbound('203.0.113.12',3002,'tcp',time())['matches']);
inletCheck($p->inventory()['cn01']['free']===0);
echo "PASS · three ingress banks, 101 distinct leases, signed layout, mapping and historical attribution\n";
