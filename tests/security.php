<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function guardOk($value){if(!$value)throw new Exception('guard assertion');}
function denies($fn){try{$fn();}catch(RuntimeException $e){return;}throw new Exception('unexpected guard change');}
$base=CloudNAT\home();
$p=new CloudNAT\Pool($base.'/guard.db',json_decode(file_get_contents($base.'/config.json'),true)['nodes']);
$p->provision(7,101,1,42,'10.100.1.2');
$rev=$p->syncState('cn01')['revision'];
foreach(['0.0.0.0/0','10.1.0.1/24','2001:db8::1','1.2.3.4/33','1.2.3.4;'] as $bad)
    denies(fn()=>$p->setGuard('cn01',$rev,$bad,true,1));
denies(fn()=>$p->setSources(1,11,$rev,'198.51.100.2'));
$p->setSources(1,42,$rev,"198.51.100.2\n198.51.100.2/32");
guardOk(!$p->sources(1,11) && $p->sources(1,42)===['198.51.100.2/32']);
denies(fn()=>$p->setSources(1,42,$rev,''));
$p->setGuard('cn01',$rev+1,'203.0.113.0/24',true,1);
$s=$p->snapshot('cn01');
guardOk($s['leases'][0]['sources']===['198.51.100.2/32'] && $s['guard']['smtp'] && $s['guard']['deny']===['203.0.113.0/24']);
$p->change(1,42,'suspended');
denies(fn()=>$p->setSources(1,42,$rev+3,''));
echo "PASS · source ownership, network validation, stale guard, suspension\n";
