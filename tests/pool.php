<?php
use CloudNAT\Pool;
require __DIR__.'/../modules/addons/vmshell_nat/src/Pool.php';
function check($ok,$msg){if(!$ok) throw new Exception($msg);}
function rejects($f){try{$f();}catch(RuntimeException $e){return;} throw new Exception('Expected rejection');}
$nodes=json_decode(file_get_contents(__DIR__.'/../examples/config.json'),true)['nodes'];
$file=getenv('CLOUDNAT_HOME').'/test.sqlite';
$p=new Pool($file,$nodes);
check($p->provision(9,101,1,1,'10.100.1.2')===null,'unmanaged');
rejects(fn()=>$p->provision(7,101,1,1,'10.100.1.1'));
$a=$p->provision(7,101,1,1,'10.100.1.2');
check($a['ssh']==3001&&$a['first']==10000&&$a['last']==10999,'limits');
check($p->provision(7,101,1,1,'10.100.1.2')===$a,'retry');
rejects(fn()=>$p->provision(7,101,2,2,'10.100.1.2'));
rejects(fn()=>$p->map(1,2,'tcp',10080,80));
rejects(fn()=>$p->map(1,1,'tcp',11000,80));
rejects(fn()=>$p->map(1,1,'tcp',3001,80));
$p->map(1,1,'tcp',10080,80);
$p->change(1,1,'suspended');
check(!$p->snapshot('cn01')['leases'],'suspend');
$p->change(1,1,'active');
check($p->snapshot('cn01')['leases'][0]['maps']->{'tcp/10080'}===80,'restore');
$p->map(1,1,'tcp',10080,null);
check(!(array)$p->snapshot('cn01')['leases'][0]['maps'],'remove');
$r=$p->change(1,1,'retired');
check($r['release_at']>=time()+259199&&$p->reclaim()===0,'quarantine');
rejects(fn()=>$p->change(1,1,'active'));
(new PDO('sqlite:'.$file))->exec('UPDATE cn_leases SET release_at=1');
check($p->reclaim()===0,'missing receipt');
$proof=$p->snapshot('cn01');
rejects(fn()=>$p->acknowledge('cn01',$proof['revision']-1,$proof['digest'],true));
rejects(fn()=>$p->acknowledge('cn01',$proof['revision'],'bad',true));
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],false);
check($p->reclaim()===0,'failed apply');
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],true);
check($p->reclaim()===1,'reclaim');
$bad=$nodes;$bad['cn01']['start']=9000;
rejects(fn()=>new Pool($file,$bad));
$bad['cn01']['reserved']=[3001,10001];
$q=new Pool(':memory:',$bad);
check($q->provision(7,101,1,1,'10.100.1.2')['slot']==2,'reservations');
unset($p,$q);
$children=[];
for($i=0;$i<10;$i++){
    $pid=pcntl_fork();
    if($pid===-1) throw new Exception('fork');
    if($pid===0){
        $p=new Pool($file,$nodes);
        for($j=1;$j<=5;$j++){
            $id=$i*5+$j;
            $p->provision(7,101,$id,$id,'10.100.1.'.($id+1));
        }
        exit(0);
    }
    $children[]=$pid;
}
foreach($children as $pid){
    pcntl_waitpid($pid,$status);
    check(pcntl_wifexited($status)&&pcntl_wexitstatus($status)===0,'worker');
}
$p=new Pool($file,$nodes);
check(array_column($p->all(),'slot')===range(0,49),'50 unique slots');
rejects(fn()=>$p->provision(7,101,51,51,'10.100.1.52'));
echo "PASS · pool, policy, lifecycle, 10 workers / 50 guests, capacity\n";
$settings=new Pool(':memory:',$nodes);
$opts=['guestSSH'=>2222,'protocol'=>'tcp','maxMaps'=>1,'custom'=>'1','quarantineHours'=>48,'salesLimit'=>1,'receiptTTL'=>240];
$settings->configure('cn01',1,$opts,1);
check($settings->syncState('cn01')['revision']===2,'version');
rejects(fn()=>$settings->configure('cn01',1,$opts,1));
rejects(fn()=>$settings->configure('cn01',2,array_replace($opts,['guestSSH'=>0]),1));
$settings->provision(7,101,1,1,'10.100.1.2');
rejects(fn()=>$settings->provision(7,101,2,2,'10.100.1.3'));
rejects(fn()=>$settings->configure('cn01',3,array_replace($opts,['protocol'=>'udp']),1));
rejects(fn()=>$settings->map(1,1,'udp',10002,3000));
$settings->map(1,1,'tcp',10002,3000);
rejects(fn()=>$settings->map(1,1,'tcp',10003,3000));
check(count($settings->policyChanges('cn01'))===1,'history');
check($settings->snapshot('cn01')['guestSSH']===2222,'guest port');
echo "PASS · parameter bounds, version, live lease lock, protocol, sales cap, audit\n";
$batch=new Pool(':memory:',$nodes);
$batch->provision(7,101,71,41,'10.100.1.2');
$revision=$batch->syncState('cn01')['revision'];
foreach (["tcp 10000 80\ntcp 10000 81","udp 10000 65536","tcp 3001 22","tcp 10000 99\nudp 11000 100","udp 10000 1;","icmp 10000 1"] as $text)
    rejects(fn()=>$batch->batchMap(71,41,$text,$revision,true));
rejects(fn()=>$batch->batchMap(71,42,"tcp 10000 80",$revision,true));
check($batch->syncState('cn01')['revision']===$revision,'invalid batch mutated');
$text="TCP 10000 80\r\nudp 10000 53";
check(count($batch->batchMap(71,41,$text,$revision))===2,'bad preview');
$batch->batchMap(71,41,$text,$revision,true);
rejects(fn()=>$batch->batchMap(71,41,"tcp 10000 -",$revision,true));
$batch->batchMap(71,41,"tcp 10000 -\nTCP 10001 22",$revision+1,true);
check(json_decode($batch->get(71)['overrides'],true)===['tcp/10001'=>22,'udp/10000'=>53],'reset failed');
echo "PASS · batch port ownership, preview, stale update, atomic rejection and reset\n";
$support=['agent_version'=>'0.9.10','closed_ports'=>true];
$proof=$batch->snapshot('cn01');
$confirm=fn($ok,$metrics)=>$batch->acknowledge('cn01',$proof['revision'],$proof['digest'],$ok,$metrics);
foreach ([[true,[]],[true,['agent_version'=>'bogus','closed_ports'=>true]],[false,$support],[true,['agent_version'=>'0.9.10','closed_ports'=>'true']]] as [$ok,$metrics]) {
    $confirm($ok,$metrics);
    check(!$batch->agentInfo('cn01')['close'],'unconfirmed support');
    rejects(fn()=>$batch->batchMap(71,41,'tcp 10000 off',$revision+2,true));
}
$confirm(true,$support);
$batch->batchMap(71,41,"tcp 10000 OFF\nudp 10999 off",$revision+2,true);
$snap=$batch->snapshot('cn01');
$maps=(array)$snap['leases'][0]['maps'];
check($maps['tcp/10000']===-1 && $maps['udp/10000']===53,'protocol closure');
$batch->acknowledge('cn01',$snap['revision'],$snap['digest'],true);
check(!$batch->agentInfo('cn01')['close'],'old agent downgraded');
check(in_array('port-support',array_column($batch->alerts('cn01'),'kind'),true),'downgrade alert');
rejects(fn()=>$batch->batchMap(71,41,'tcp 10002 off',$revision+3,true));
$hits=fn($proto,$port)=>array_values(array_filter($batch->traceInbound('203.0.113.10',$port,$proto,time())['matches'],fn($row)=>$row['revision']===$snap['revision']));
check(!$hits('tcp',10000) && $hits('udp',10000)[0]['destination']===53 && $hits('tcp',3001)[0]['destination']===22,'closed port trace');
$batch->batchMap(71,41,"tcp 10000 -",$revision+3,true);
check(!isset(((array)$batch->snapshot('cn01')['leases'][0]['maps'])['tcp/10000']),'reopen');
echo "PASS · per-protocol close, attribution and reopen\n";
