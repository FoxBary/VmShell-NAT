<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function ensure($ok){if (!$ok) throw new Exception('fence assertion');}
$home=CloudNAT\home();
$n=json_decode(file_get_contents($home.'/config.json'),true)['nodes'];
$open=fn($mode)=>new CloudNAT\Pool($home.'/epoch.db',$n,['cn01'=>['sessionFence'=>$mode]]);
$p=$open(true);
$p->provision(7,101,8,42,'10.100.1.8');
$p->provision(7,101,9,43,'10.100.1.9');
try {$p->snapshot('cn01');throw new Exception('unconfirmed activation');} catch(RuntimeException $e){ensure(str_contains($e->getMessage(),'session fence'));}
$p->applySessionFence('cn01');
$first=$p->snapshot('cn01');
$p->applySessionFence('cn01');
ensure($first['digest']===$p->snapshot('cn01')['digest']);
$a=$first['guard']['epochs'];
$p->change(8,42,'suspended');
ensure(!isset($p->snapshot('cn01')['guard']['epochs']['10.100.1.8']));
$p->change(8,42,'active');
$b=$p->snapshot('cn01')['guard']['epochs'];
ensure($a['10.100.1.8']!==$b['10.100.1.8'] && $a['10.100.1.9']===$b['10.100.1.9']);
$open(false)->applySessionFence('cn01');
$p->applySessionFence('cn01');
ensure(!array_intersect($b,$p->snapshot('cn01')['guard']['epochs']));
echo "PASS · session epoch rotation, idempotency, tenant continuity and reactivation\n";
