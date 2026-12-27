<?php
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use CloudNAT\Pool;
function mailCheck($ok){if (!$ok) throw new Exception('mail assertion at '.debug_backtrace()[0]['line']);}
$base=CloudNAT\home();
$file=$base.'/mail.db';
$p=new Pool($file,json_decode(file_get_contents($base.'/config.json'),true)['nodes']);
$db=new PDO('sqlite:'.$file);
$s=(object)['id'=>1,'userid'=>2,'server'=>7,'packageid'=>101,'dedicatedip'=>'10.100.1.2','domainstatus'=>'Active','language'=>'chinese'];
$job=$p->enqueue(1,'create',$s);
$p->runJob($job,$s);
mailCheck(!$p->notices());
$proof=$p->snapshot('cn01');
for($i=0;$i<2;$i++) $p->acknowledge('cn01',$proof['revision'],$proof['digest'],true,['wan'=>'eth0','ct_count'=>95,'ct_max'=>100]);
$p->inspectHealth();$p->inspectHealth();
mailCheck(count($p->notices())===2);
$lookup=fn($id)=>$s;
$letters=[];
$send=function($api,$args)use(&$letters){
    $letters[]=[$api,$args];return ['result'=>'success'];
};
$p->dispatch($lookup,fn($api)=>['result'=>'error'],'all');
mailCheck($p->notices()[0]['state']==='pending' && $p->notices()[0]['attempts']===1);
$db->exec('UPDATE cn_notices SET due=0');

$p->dispatch($lookup,$send,'all');
$p->dispatch($lookup,$send,'all');
mailCheck(count($letters)===2 && $letters[1][0]==='SendAdminEmail' && $letters[0][0]==='SendEmail' && $letters[0][1]['id']===1 && str_contains($letters[0][1]['custommessage'],'服务开通'));
$p->map(1,2,'tcp',10000,443);
$s->userid=88;
$p->dispatch($lookup,$send,'all');
mailCheck(count($letters)===2 && $p->notices()[0]['state']==='superseded');
$proof=$p->snapshot('cn01');
$p->acknowledge('cn01',$proof['revision'],$proof['digest'],true,['ct_count'=>2,'ct_max'=>100]);
$p->inspectHealth();
$p->dispatch($lookup,function(){throw new Exception('network timeout');},'all');
mailCheck($p->notices()[0]['state']==='uncertain');
$p->reports();$count=count($p->notices());$p->reports();
mailCheck(count($p->notices())===$count);
$p->dispatch($lookup,$send,'off');
mailCheck($p->notices()[0]['state']==='disabled' && count($letters)===2);
foreach(Pool::TEMPLATES as $kind=>$titles) {
    $item=['kind'=>$kind,'id'=>1,'created'=>time(),'details'=>'{"detail":"<script>{php}"}'];
    foreach ([true,false] as $zh) {
        $m=Pool::message($item,$zh);
        mailCheck(str_contains($m['custommessage'],$titles[$zh?2:1]) && !str_contains($m['custommessage'],'<script>') && !str_contains($m['custommessage'],'{php}'));
    }
}
echo "PASS · 36 localized templates, receipt gating, customer binding, mail capture, retries and duplicate prevention\n";

$n=json_decode(file_get_contents($base.'/config.json'),true)['nodes'];
$n['cn01']+=['slotEgress'=>['203.0.113.21'],'allowFallback'=>true];
$p=new Pool($base.'/delayed-mail.db',$n);
$s->userid=2;
$s->domainstatus='Active';
$job=$p->enqueue(1,'create',$s);
$p->runJob($job,$s);
$ack=function()use($p){
    $snap=$p->snapshot('cn01');
    $p->acknowledge('cn01',$snap['revision'],$snap['digest'],true);
};
$ack();
$p->switchOutlet('cn01','203.0.113.21',true,$p->syncState('cn01')['revision']);
$letters=[];
$p->dispatch(fn()=>$s,$send,'all');
mailCheck(!$letters && $p->notices()[0]['attempts']===0 && $p->notices()[0]['state']==='pending');
$ack();
(new PDO('sqlite:'.$base.'/delayed-mail.db'))->exec('UPDATE cn_notices SET due=0');
$p->dispatch(fn()=>$s,$send,'all');
$letters=array_values(array_filter($letters,fn($row)=>$row[0]==="SendEmail"));
mailCheck(count($letters)===1 && str_contains($letters[0][1]['custommessage'],'203.0.113.20') &&
    !str_contains($letters[0][1]['custommessage'],'203.0.113.21'));
echo "PASS · delayed provisioning mail waits for confirmed outlet and refreshes address\n";
