<?php
define('WHMCS',true);
require __DIR__.'/../modules/addons/vmshell_nat/vmshell_nat.php';
use function CloudNAT\{home,pool};
function verifyAdmin($ok){if (!$ok)throw new Exception('access assertion at '.debug_backtrace()[0]['line']);}
function submitAdmin($id,$post=[]){
    $_SESSION=['adminid'=>$id,'cn_admin_token'=>'test-token'];
    $_POST=$post;
    ob_start();vmshell_nat_output([]);return ob_get_clean();
}
$file=home().'/access.json';
putenv("CLOUDNAT_ADMIN_ACCESS=$file");
$guard=['cn_admin_token'=>'test-token','cn_policy'=>'cn01','cn_version'=>1,'cn_action'=>'guard','deny'=>'192.0.2.6','smtp'=>'1'];
verifyAdmin(submitAdmin(0,$guard)==='' && !pool()->adminHistory());
verifyAdmin(str_contains(submitAdmin(1,$guard),'无此操作权限'));
copy(__DIR__.'/../examples/admin-access.json',$file);
chmod($file,0600);
foreach (['maintenance','guard','plan','reset-plan','preview','rollback','commit','ipv6','policy','invalid'] as $action)
    verifyAdmin(str_contains(submitAdmin(6,['cn_action'=>$action]+$guard),'无此操作权限'));
verifyAdmin(str_contains(submitAdmin(2,['cn_retry'=>1]+$guard),'无此操作权限'));
verifyAdmin(str_contains(submitAdmin(6,['cn_retry'=>1,'cn_admin_token'=>'test-token']),'无此操作权限'));
verifyAdmin(str_contains(submitAdmin(4,$guard),'无此操作权限'));
verifyAdmin(str_contains(submitAdmin(3,['cn_admin_token'=>'bad']+$guard),'验证失败'));
verifyAdmin(pool()->syncState('cn01')['revision']===1);
verifyAdmin(str_contains(submitAdmin(3,$guard),'安全策略已保存'));
verifyAdmin(pool()->adminHistory()[0]['result']==='accepted');
verifyAdmin(pool()->guard('cn01')['deny']===['192.0.2.6/32']);
verifyAdmin(str_contains(submitAdmin(3,$guard),'刷新后重试') && pool()->adminHistory()[0]['result']==='failed');
verifyAdmin(!str_contains(json_encode(pool()->adminHistory()),'test-token'));
$pause=['cn_action'=>'maintenance','pause'=>'1','reason'=>'Scheduled','maintenance_id'=>'0']+$guard;
verifyAdmin(str_contains(submitAdmin(3,$pause),'无此操作权限'));
verifyAdmin(str_contains(submitAdmin(1,$pause),'维护状态已更新') && pool()->maintenance('cn01')['paused']);
verifyAdmin(str_contains(submitAdmin(1,$pause),'维护状态已变化'));
$reviewDb=new PDO('sqlite:'.home().'/leases.sqlite');
$reviewDb->exec("INSERT INTO cn_addon_review VALUES('traffic',777,'<test-review>',1,2,2)");
verifyAdmin(str_contains(submitAdmin(1),'&lt;test-review&gt;'));
foreach ([2,3,4,5,6] as $id) verifyAdmin(!str_contains(submitAdmin($id),'test-review'));
$reviewDb->exec("DELETE FROM cn_addon_review WHERE instance=777");
echo "PASS · owner-only addon review and HTML escaping\n";
chmod($file,0666);
verifyAdmin(str_contains(submitAdmin(1,$guard),'无此操作权限'));
chmod($file,0600);
file_put_contents($file,'{"1":"badrole"}');
verifyAdmin(str_contains(submitAdmin(1,$guard),'无此操作权限'));
echo "PASS · access roles, fail-closed policy, request audit, forged posts and CSRF\n";
