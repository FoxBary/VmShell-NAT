<?php
require __DIR__.'/../bin/check-ingress.php';
function checkResult($v){if(!$v) throw new Exception('failed line '.debug_backtrace()[0]['line']);}
$base=CloudNAT\home();
$n=json_decode(file_get_contents("$base/config.json"),true)['nodes'];
$p=new CloudNAT\Pool("$base/ingress.db",$n);
$p->provision(7,101,1,2,'10.100.1.2');
$probe=fn($test)=>$p->checkIngress(1,2,'cn01','203.0.113.10','192.0.2.5',$test)['status'];
$never=fn()=>throw new Exception('must not connect');
$ack=function()use($p){
 $snap=$p->snapshot('cn01');
 $p->acknowledge('cn01',$snap['revision'],$snap['digest'],true);
};
checkResult($probe($never)==='pending');
$ack();
$fail=fn()=>false;
checkResult($probe($fail)==='unavailable' && !$p->alerts('cn01'));
$probe($fail);$probe($fail);
checkResult(count($p->alerts('cn01'))===1 && count($p->notices())===1);
checkResult($probe(fn($ip,$port)=>$ip==='203.0.113.10' && $port===3001)==='banner-ok');
checkResult($p->alerts('cn01')[0]['closed'] && count($p->notices())===2);
checkResult($probe(function()use($p){
 $p->setSources(1,2,$p->syncState('cn01')['revision'],'192.0.2.6');
 return false;
})==='stale');
$ack();
checkResult($probe($never)==='restricted' && !$p->ingressChecks('cn01'));
foreach (["Hello\r\nSSH-2.0-Example\r\n"=>true,"HTTP/1.1 200 OK\r\n"=>false,"SSH-1.0-no\n"=>false] as $line=>$ok) {
 $listener=stream_socket_server('tcp://127.0.0.1:0');
 $port=(int)explode(':',stream_socket_get_name($listener,false))[1];
 $pid=pcntl_fork();
 if ($pid===0) {
    $peer=stream_socket_accept($listener,3);
    fwrite($peer,$line);fclose($peer);exit;
 }
 checkResult($pid>0 && sshGreeting('127.0.0.1',$port)===$ok);
 pcntl_waitpid($pid,$status);fclose($listener);
}
echo "PASS · bounded SSH greeting, lease and ACL gates, concurrent change, incident and recovery\n";
$p->provision(7,101,2,2,'10.100.1.3');
$ack();
$batch=fn($cb)=>$p->inspectIngress('cn01','203.0.113.10','192.0.2.5',[101],1,$cb);
checkResult($batch($never)===[1=>'restricted']);
checkResult($batch($fail)===[2=>'unavailable']);
checkResult($batch($never)===[]);
$p->checkIngress(2,2,'cn01','203.0.113.10','192.0.2.5',$fail);
checkResult(!$p->alerts('cn01')[0]['closed']);
$p->change(2,2,'suspended');
checkResult(!$p->ingressChecks('cn01') && $p->notices()[0]['state']==='superseded');
foreach ($p->alerts('cn01') as $alert) checkResult($alert['closed']);
$p->change(2,2,'active');
$ack();
checkResult($batch(fn()=>true)===[2=>'banner-ok']);
echo "PASS · opt-in product scheduler, fair batches, pause, stale notice cancellation and resume\n";
