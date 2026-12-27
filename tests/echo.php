<?php
namespace CloudNAT {function time():int{return $GLOBALS['now'];}}
namespace {
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function ckEcho($ok){if (!$ok) throw new Exception('echo assertion at '.debug_backtrace()[0]['line']);}
$now=time();
$n=json_decode(file_get_contents(CloudNAT\home().'/config.json'),true)['nodes'];
$peers=['8.8.8.8','1.1.1.1'];
$a='203.0.113.21';
$b='203.0.113.20';
$n['cn01']+=['slotEgress'=>[$a],'allowFallback'=>true,'echoPeers'=>$peers];
$p=new CloudNAT\Pool(':memory:',$n);
$sample=function($main,$backup,$seconds=60,$age=0)use($p,$peers,$a,$b,&$now){
    $now+=$seconds;
    $s=$p->snapshot('cn01');
    $p->acknowledge('cn01',$s['revision'],$s['digest'],true,['echo_at'=>$now-$age,'echo'=>[$a=>$main,$b=>$backup],'peers'=>$peers]);
    return $p->outlet('cn01',0);
};
foreach ([0,1,2] as $v) ckEcho($sample(0,$v)===$a);
ckEcho($sample(0,2,0)===$a);
ckEcho($sample(0,2,60,59)===$a);
ckEcho($sample(1,2)===$a);
ckEcho($sample(0,2)===$a && $sample(0,2)===$a && $sample(0,2)===$b);
$r=$p->syncState('cn01');
ckEcho($r['revision']>$r['acknowledged']);
for($i=1;$i<=5;$i++)ckEcho($sample(2,2)===($i<5?$b:$a));
$p->switchOutlet('cn01',$a,true,$p->syncState('cn01')['revision']);
for($i=0;$i<7;$i++)ckEcho($sample(2,2)===$b);
$p->resumeOutlet('cn01',$a,$p->syncState('cn01')['revision']);
for($i=1;$i<=5;$i++)ckEcho($sample(2,2)===($i<5?$b:$a));
echo "PASS · outlet echo quorum, freshness, manual hold, restore and receipt lag\n";

$open=function()use($p){return array_column(array_filter($p->alerts('cn01'),fn($r)=>!$r['closed']),'kind');};
$sample(2,2);
$p->inspectHealth();
ckEcho(!in_array("fallback/$a",$open(),true));
$sample(0,1);
ckEcho(in_array("echo-primary/$a",$open(),true) && in_array("echo-default/$b",$open(),true));
$count=count($p->notices());
$sample(0,1);
ckEcho(count($p->notices())===$count);
$now+=1000;
$p->inspectHealth();
ckEcho(in_array('echo-stale',$open(),true) && in_array("echo-default/$b",$open(),true));
$sample(0,2);$sample(0,2);$sample(0,2);
$p->inspectHealth();
ckEcho(!in_array('echo-stale',$open(),true) && !in_array("echo-default/$b",$open(),true));
ckEcho(!in_array("fallback/$a",$open(),true));
$s=$p->snapshot('cn01');
$p->acknowledge('cn01',$s['revision'],$s['digest'],false);
ckEcho(!in_array("fallback/$a",$open(),true));
$sample(0,2);
ckEcho(in_array("fallback/$a",$open(),true));
for($i=0;$i<5;$i++)$sample(2,2);
ckEcho(in_array("fallback/$a",$open(),true));
$sample(2,2);
ckEcho(!in_array("fallback/$a",$open(),true) && !in_array("echo-primary/$a",$open(),true));
echo "PASS · echo alert dedup, stale evidence, failed apply and confirmed recovery notices\n";

$messages=[];
$send=function($api,$args)use(&$messages){
    $messages[]=[$api,$args['customsubject'],$args['custommessage']];
    return ['result'=>'success'];
};
for($i=0;$i<3;$i++) $p->dispatch(fn()=>null,$send,'admin');
ckEcho(array_unique(array_column($messages,0))===['SendAdminEmail']);
foreach (['节点已切换到备用出口','节点已恢复主出口','默认出口连通性','出口探测时效'] as $label)
    ckEcho(str_contains(implode(' ',array_column($messages,1)),$label));
ckEcho(str_contains(implode(' ',array_column($messages,2)),"$a → $b"));
echo "PASS · admin-only outlet notification delivery via mock transport\n";

$s=$p->snapshot('cn01');
$p->acknowledge('cn01',$s['revision'],$s['digest'],true,['agent_version'=>'0.9.10','closed_ports'=>true]);
ckEcho($p->agentInfo('cn01')['close']);
$now+=$p->policy('cn01')['receiptTTL']+1;
ckEcho(!$p->agentInfo('cn01')['close']);
echo "PASS · agent capabilities expire with receipt TTL\n";
}
