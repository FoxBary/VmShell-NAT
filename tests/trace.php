<?php
namespace CloudNAT {
    function time():int{return $GLOBALS['clock'];}
}
namespace {
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
function traced($ok){if (!$ok)throw new Exception('trace failure at '.debug_backtrace()[0]['line']);}
$base=CloudNAT\home();
$n=json_decode(file_get_contents($base.'/config.json'),true)['nodes'];
$n['cn01']['quarantineHours']=1;
$p=new CloudNAT\Pool($base.'/trace.db',$n);
$clock=time()-86400;
$start=$clock;
$trace=fn($at,$port=3001,$proto='tcp')=>$p->traceInbound('203.0.113.10',$port,$proto,$at);
$ack=function($ok=true)use($p){
    $s=$p->snapshot('cn01');
    $p->acknowledge('cn01',$s['revision'],$s['digest'],$ok);
};
$p->provision(7,101,1,41,'10.100.1.2');
$p->map(1,41,'tcp',10080,80);
$ack(false);
traced(!$trace($clock)['observations']);
$ack();
$clock+=20;
$ack();
traced($trace($start)['observations']===1 && $trace($start)['matches'][0]['last_seen']===$clock);
traced($trace($clock)['matches'][0]['destination']===22);
traced(!$trace($clock,3001,'udp')['matches']);
traced($trace($clock,10080)['matches'][0]['destination']===80);
traced($trace($clock,10080,'udp')['matches'][0]['destination']===10080);
$clock+=20;
$p->map(1,41,'tcp',10080,8080);
$ack();
traced(array_column($trace($clock,10080)['matches'],'destination')===[8080,80]);
$clock+=2;
traced($trace($clock,10080)['matches'][0]['destination']===8080);
$clock+=400;
traced(!$trace($clock)['observations']);
$ack();
traced(!$trace($clock-1)['observations']);
$p->change(1,41,'suspended');
$ack();
$clock++;
traced($trace($clock)['observations']===1 && !$trace($clock)['matches']);
$p->change(1,41,'retired');
$ack();
$clock+=3601;
$ack();
traced($p->reclaim()===1);
$p->provision(7,101,2,42,'10.100.1.3');
$ack();
$clock++;
traced($trace($clock)['matches'][0]['owner']===42 && $trace($start)['matches'][0]['owner']===41);
traced($trace($clock,10080)['matches'][0]['destination']===10080);
traced(!$p->traceInbound('203.0.113.20',3001,'tcp',$clock)['matches']);
$admin=5;$role='viewer';$nonce='test';
$_POST=['trace_ip'=>'203.0.113.10','trace_port'=>'10080','trace_proto'=>'tcp','trace_at'=>gmdate('Y-m-d H:i:s',$start),'cn_trace'=>'1','cn_admin_token'=>'test'];
ob_start(); require __DIR__.'/../modules/addons/vmshell_nat/src/trace-form.php';$html=ob_get_clean();
traced(str_contains($html,'客户 #41') && str_contains($html,'10.100.1.2:80'));
traced($p->adminHistory()[0]['action']==='trace' && $p->adminHistory()[0]['result']==='accepted');
$_POST['cn_admin_token']='wrong';
ob_start(); require __DIR__.'/../modules/addons/vmshell_nat/src/trace-form.php';$html=ob_get_clean();
traced(!str_contains($html,'客户 #41') && $p->adminHistory()[0]['result']==='csrf');
echo "PASS · receipt trace, protocol overrides, ambiguous seconds, expiry, quarantine, reused port and UI\n";
}
