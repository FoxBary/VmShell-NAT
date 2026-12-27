<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function checkTask($ok){if (!$ok) throw new Exception('job assertion at '.debug_backtrace()[0]['line']);}
$base=CloudNAT\home();
$nodes=json_decode(file_get_contents($base.'/config.json'),true)['nodes'];
$file=$base.'/queue.db';
$p=new CloudNAT\Pool($file,$nodes);
$db=new PDO('sqlite:'.$file);
$s=(object)['id'=>1,'userid'=>2,'server'=>7,'packageid'=>101,'dedicatedip'=>'','domainstatus'=>'Active'];
$job=$p->enqueue(1,'create',$s);
checkTask($job===$p->enqueue(1,'create',$s));
checkTask($p->runJob($job,$s)==='retry' && !$p->get(1) && !$p->dueJobs());
$s->dedicatedip='10.100.1.2';
$p->requeue($job,1);
checkTask($p->runJob($job,$s)==='sync' && count($p->all())===1);
$proof=$p->snapshot('cn01');
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],false);
checkTask($p->jobs()[0]['status']==='sync');
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],true);
checkTask($p->jobs()[0]['status']==='applied');
$a=$p->enqueue(1,'suspended',$s);
$s->domainstatus='Suspended';
checkTask($p->runJob($a,$s)==='sync');
$b=$p->enqueue(1,'active',$s);
checkTask($p->runJob($b,$s)==='review' && $p->get(1)['state']==='suspended');
$p->requeue($b,7);
$c=$p->enqueue(1,'retired',$s);
$s->domainstatus='Terminated';
checkTask($p->runJob($b,$s)==='superseded');
checkTask($p->runJob($c,$s)==='sync' && $p->get(1)['state']==='retired');
try{$p->requeue($b,7);throw new Exception('resurrected');}catch(RuntimeException $e){}
$s->id=2;$s->domainstatus='Active';
$d=$p->enqueue(2,'create',$s);
for ($i=1;$i<=5;$i++){
    $db->exec('UPDATE cn_jobs SET due=1');
    checkTask($p->runJob($d,$s)===($i===5?'review':'retry'));
}
checkTask(!$p->get(2) && !$p->subscription(2) && count($p->jobHistory($d))===6);
$p->requeue($d,3);
$s->userid=5;
checkTask($p->runJob($d,$s)==='review' && !$p->get(2));
echo "PASS · job retry, rollback, supersession, stale identity, receipt, audit\n";
