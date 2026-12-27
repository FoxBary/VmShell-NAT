<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use CloudNAT\Pool;
function verifyOrder($ok){if(!$ok)throw new Exception('reservation assertion at '.debug_backtrace()[0]['line']);}
function noOrder($f){try{$f();}catch(RuntimeException $e){return;}throw new Exception('reservation accepted');}
$home=CloudNAT\home();
$n=json_decode(file_get_contents($home.'/config.json'),true)['nodes'];
$n['cn01']['slots']=2;
$path=$home.'/reserve.db';
$p=new Pool($path,$n);
$order=fn($id)=>(object)['id'=>$id,'userid'=>42,'packageid'=>101,'server'=>7,'domainstatus'=>'Pending'];
$a=$p->reserveOrder($order(1));
verifyOrder($a['slot']===0 && $p->inventory()['cn01']['free']===1);
verifyOrder($p->snapshot('cn01')['leases']===[]);
noOrder(fn()=>$p->reserveOrder($order(1)));
noOrder(fn()=>$p->provision(7,101,1,43,'10.100.1.2'));
noOrder(fn()=>$p->resetPlan('cn01',1,1,1));
verifyOrder($p->provision(7,101,2,42,'10.100.1.3')['ssh']===3002);
noOrder(fn()=>$p->reserveOrder($order(3)));
noOrder(fn()=>$p->provision(7,101,1,42,'10.100.1.3'));
verifyOrder(count($p->inventory()['cn01']['orders'])===1);
verifyOrder($p->provision(7,101,1,42,'10.100.1.2')['ssh']===3001);
verifyOrder(!$p->inventory()['cn01']['orders']);
$path=$home.'/reserve6.db';
$p=new Pool($path,$n);
$p->configureIPv6('cn01',1,1,'2001:db8::1',1);
$p->reserveOrder($order(1));
verifyOrder($p->inventory()['cn01']['free']===0);
noOrder(fn()=>$p->provision(7,101,2,42,'10.100.1.3'));
$p->releaseReservation(1,41);
noOrder(fn()=>$p->reserveOrder($order(2)));
$db=new PDO('sqlite:'.$path);
$db->exec('UPDATE cn_reservations SET expires=0');
$p->reclaim();
verifyOrder($p->inventory()['cn01']['free']===1);
$p->reserveOrder($order(2));
$p->releaseReservation(2,42);
verifyOrder($p->inventory()['cn01']['free']===1);
echo "PASS · pre-create holds, slot ownership, rollback, IPv6 capacity, expiry and cancellation\n";
unset($p,$db);
$n['cn01']['slots']=1;
$path=$home.'/race.db';
new Pool($path,$n);
$kids=[];
for ($i=1;$i<=8;$i++) {
    $pid=pcntl_fork();
    if ($pid===-1) throw new Exception('fork failed');
    if (!$pid) {
        $child=new Pool($path,$n);
        try {$child->reserveOrder($order($i));exit(0);}
        catch(RuntimeException $e){exit($e->getMessage()==='Reservation capacity exhausted'?2:3);}
    }
    $kids[]=$pid;
}
$codes=[];
foreach ($kids as $pid) {
    pcntl_waitpid($pid,$status);
    verifyOrder(pcntl_wifexited($status));
    $codes[]=pcntl_wexitstatus($status);
}
sort($codes);
verifyOrder($codes===[0,2,2,2,2,2,2,2]);
verifyOrder(count((new Pool($path,$n))->inventory()['cn01']['orders'])===1);
echo "PASS · eight workers, one slot, one reservation\n";

$dedicated=['cn01'=>['products'=>[101,102,103],'slots'=>3,'slotEgress'=>['203.0.113.21'],
    'dedicatedProducts'=>[102,103]]+json_decode(file_get_contents($home.'/config.json'),true)['nodes']['cn01']];
foreach ([['allowFallback'=>true],['slotEgress'=>['203.0.113.21','203.0.113.21']],['dedicatedProducts'=>[104]]] as $invalid)
    noOrder(fn()=>new Pool($home.'/invalid-outlet.db',['cn01'=>$invalid+$dedicated['cn01']]));
$p=new Pool($home.'/dedicated.db',$dedicated);
$stock=$p->inventory()['cn01'];
verifyOrder($stock['plans'][102]['next']['egress']==='203.0.113.21');
verifyOrder($stock['plans'][101]['next']['ssh']===3002 && $stock['plans'][101]['next']['last']===11999);
verifyOrder($stock['free']===3 && $stock['plans'][102]['available']===1 && $stock['plans'][101]['available']===2);
verifyOrder($p->provision(7,101,71,42,'10.100.1.71')['slot']===1);
$private=(object)['id'=>72,'userid'=>42,'packageid'=>102,'server'=>7,'domainstatus'=>'Pending'];
verifyOrder($p->reserveOrder($private)['slot']===0);
$blocked=$p->inventory()['cn01']['plans'][103];
verifyOrder($blocked['available']===0 && $blocked['next']===null && in_array('独立出口不足',$blocked['constraints'],true));
noOrder(fn()=>$p->provision(7,103,73,42,'10.100.1.73'));
verifyOrder($p->provision(7,102,72,42,'10.100.1.72')['slot']===0);
verifyOrder($p->provision(7,101,74,42,'10.100.1.74')['slot']===2);
verifyOrder($p->inventory()['cn01']['free']===0);
echo "PASS · dedicated outlet inventory, shared capacity and reservation isolation\n";
$before=$p->get(72);
$private->domainstatus='Active';
$private->dedicatedip='10.100.1.72';
$private->packageid=101;
verifyOrder($p->runJob($p->enqueue(72,'resize',$private),$private)==='review');
verifyOrder($p->get(72)===$before && $p->outlet('cn01',0)==='203.0.113.21');
echo "PASS · cross-class resize requires migration and preserves active lease\n";
