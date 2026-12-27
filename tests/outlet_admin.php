<?php
define('WHMCS',true);
require __DIR__.'/../modules/addons/vmshell_nat/vmshell_nat.php';
function assertOutlet($ok){if(!$ok)throw new Exception('outlet check failed at '.debug_backtrace()[0]['line']);}
function submitOutlet($post){$_POST=$post;ob_start();vmshell_nat_output([]);return ob_get_clean();}
$home=CloudNAT\home().'/outlet';
mkdir($home,0700);
putenv("CLOUDNAT_HOME=$home");
putenv("CLOUDNAT_ADMIN_ACCESS=$home/access.json");
file_put_contents("$home/access.json",'{"1":"owner","2":"viewer","3":"network"}');
$n=json_decode(file_get_contents(__DIR__.'/../examples/config.json'),true);
$ip='203.0.113.21';
$n['nodes']['cn01']+=['slotEgress'=>[$ip],'allowFallback'=>true,'echoPeers'=>['8.8.8.8','1.1.1.1']];
file_put_contents("$home/config.json",json_encode($n));
$p=CloudNAT\pool();
$p->provision(7,101,11,20,'10.100.1.2');
$_SESSION=['adminid'=>2,'cn_admin_token'=>'test'];
$form=['cn_policy'=>'cn01','cn_admin_token'=>'test','cn_version'=>$p->syncState('cn01')['revision'],'cn_action'=>'outlet-preview','primary'=>$ip,'mode'=>'failover','reason'=>'test <test>'];
assertOutlet(str_contains(submitOutlet($form),'无此操作权限'));
$_SESSION['adminid']=3;
assertOutlet(str_contains(submitOutlet(['cn_admin_token'=>'bad']+$form),'请求验证失败'));
$page=submitOutlet($form);
assertOutlet(str_contains($page,'涉及 1 项在用服务') && str_contains($page,'&lt;test&gt;') && !$p->fallbackList('cn01'));
$commit=['cn_action'=>'outlet-commit','cn_ticket'=>$_SESSION['cn_outlet'][0]]+$form;
$_SESSION['adminid']=1;
assertOutlet(str_contains(submitOutlet($commit),'已失效'));
$_SESSION['adminid']=3;
$p->provision(7,101,12,21,'10.100.1.3');
assertOutlet(str_contains(submitOutlet($commit),'Stale revision') && !$p->fallbackList('cn01'));
foreach (['failover','restore','auto'] as $mode) {
 $form['mode']=$mode;
 $form['cn_version']=$p->syncState('cn01')['revision'];
 assertOutlet(str_contains(submitOutlet($form),'确认提交'));
 $commit=['cn_action'=>'outlet-commit','cn_ticket'=>$_SESSION['cn_outlet'][0],'primary'=>'203.0.113.99']+$form;
 assertOutlet(str_contains(submitOutlet($commit),'出口策略已保存'));
 assertOutlet(str_contains(submitOutlet($commit),'已失效'));
 assertOutlet($p->fallbackList('cn01')===($mode==='failover'?[$ip]:[]));
 assertOutlet($p->history()[0]['actor']==='admin/3');
}
assertOutlet(!$p->outletHealth('cn01'));
echo "PASS · network role, preview, CSRF, stale revision, one-time commit, audit and auto resume\n";
