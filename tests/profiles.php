<?php
declare(strict_types=1);
define('WHMCS',true);
require __DIR__.'/../modules/addons/vmshell_nat/vmshell_nat.php';
use function CloudNAT\{pool,home};
function verifyProfile($ok,$msg){if(!$ok)throw new Exception($msg);}
function refused(callable $fn){
    try{$fn();}catch(RuntimeException $e){return;}
    throw new Exception('Expected change to be refused');
}
function requestForm($values){
    $_POST=$values;
    ob_start();
    vmshell_nat_output([]);
    return ob_get_clean();
}
$acl=home().'/access.json';
putenv("CLOUDNAT_ADMIN_ACCESS=$acl");
file_put_contents($acl,'{"42":"network","99":"network"}');
$_SESSION=['adminid'=>42];
$p=pool();
$profile=$p->profile('cn01');
verifyProfile($profile['interval']===60,'deployment missing');
requestForm([]);
$form=['cn_policy'=>'cn01','cn_version'=>'1','cn_admin_token'=>$_SESSION['cn_admin_token']];
$values=array_replace($profile,['subnet'=>'10.101.1.0/24','start'=>'11000','reserved'=>'11001, 12001','interval'=>'75']);
$review=requestForm($form+['cn_action'=>'preview','config'=>$values]);
verifyProfile(str_contains($review,'48 组') && $p->versions('cn01')===[],'preview capacity');
$ticket=$_SESSION['cn_review'][0];
$commit=$form+['cn_action'=>'commit','cn_ticket'=>$ticket];
file_put_contents($acl,'{"42":"viewer"}');
verifyProfile(str_contains(requestForm($commit),'无此操作权限'),'revoked role');
file_put_contents($acl,'{"42":"network","99":"network"}');
$_SESSION['adminid']=99;
verifyProfile(str_contains(requestForm($commit),'预览已过期'),'cross-admin');
$_SESSION['adminid']=42;
$stale=new CloudNAT\Pool(home().'/leases.sqlite',json_decode(file_get_contents(home().'/config.json'),true)['nodes']);
verifyProfile(str_contains(requestForm($commit),'版本已保存'),'save');
verifyProfile(str_contains(requestForm($commit),'预览已过期'),'replay');
refused(fn()=>$stale->provision(7,101,1,1,'10.100.1.2'));
$dir=home().'/placement';
mkdir($dir,0750);
$cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../bin/export-placement.php').' ';
exec($cmd.escapeshellarg($dir.'/config.json'),$out,$rc);
verifyProfile($rc===0,'export failed');
$projected=json_decode(file_get_contents($dir.'/config.json'),true,32,JSON_THROW_ON_ERROR);
verifyProfile($projected===['nodes'=>['cn01'=>['server'=>7,'products'=>[101],'subnet'=>'10.101.1.0/24']]],'incorrect projection');
exec($cmd.escapeshellarg(home().'/config.json').' 2>/dev/null',$out,$rc);
verifyProfile($rc!==0,'overwriting controller config');
$depl=json_decode(file_get_contents(home().'/deployment.json'),true);
$q=new CloudNAT\Pool(home().'/leases.sqlite',json_decode(file_get_contents(home().'/config.json'),true)['nodes'],$depl);
verifyProfile($q->profile('cn01')['interval']===75 && $q->nodes()['cn01']['start']===11000,'restart');
refused(fn()=>$p->plan('cn01',2,array_replace($values,['wan'=>'vmbr1'])));
refused(fn()=>$p->plan('cn01',2,array_replace($values,['interval'=>800])));
refused(fn()=>$p->plan('cn01',2,array_replace($values,['size'=>50000])));
$rollback=$p->plan('cn01',2,[],1);
$p->commitProfile($rollback,42);
verifyProfile($p->profile('cn01')==$profile,'rollback');
$old=$p->plan('cn01',3,$values);
$p->provision(7,101,100,40,'10.100.1.2');
refused(fn()=>$p->commitProfile($old,42));
foreach(['active','suspended','retired'] as $state){
    $p->change(100,40,$state);
    $plan=$p->plan('cn01',$p->syncState('cn01')['revision'],$values);
    verifyProfile($plan['blocked'],'unprotected lease');
    refused(fn()=>$p->commitProfile($plan,42));
}
$plan=$p->plan('cn01',$p->syncState('cn01')['revision'],array_replace($profile,['interval'=>80]));
$p->commitProfile($plan,42);
echo "PASS · preview, admin binding, replay, rollback, race, all lease locks, timing\n";
