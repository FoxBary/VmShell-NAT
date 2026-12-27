<?php
defined('WHMCS') or exit;
require_once __DIR__.'/src/bootstrap.php';
use function CloudNAT\{pool,esc};
use WHMCS\Database\Capsule;

// Opt in per WHMCS product. Do not intercept unrelated provisioning modules.
$cnAttempts=[];
add_hook('PreModuleCreate',10,function($vars) use (&$cnAttempts){
    $products=preg_split('/[,\s]+/',trim(getenv('CLOUDNAT_RESERVE_PRODUCTS')?:''),-1,PREG_SPLIT_NO_EMPTY);
    $params=$vars['params']??[];
    $product=(int)($params['pid']??0);
    if (!$product || (!CloudNAT\Billing::required($product) && !in_array((string)$product,$products,true))) return [];
    $id=(int)($params['serviceid']??0);
    try {
        $s=Capsule::table('tblhosting')->where('id',$id)->first();
        if (!$s || (int)$s->packageid!==$product || (int)$s->id!==$id ||
            (isset($params['serverid']) && (int)$params['serverid']!==(int)$s->server))
            throw new RuntimeException('Service assignment mismatch');
        $reservation=pool()->reserveOrder($s,(int)(getenv('CLOUDNAT_RESERVE_TTL')?:900));
        $cnAttempts[$id]=$reservation['attempt'];
        return [];
    } catch (Throwable $e) {
        logActivity("CloudNAT: provisioning blocked for service #$id. Check billing, capacity, placement and reservations.");
        return ['abortcmd'=>true];
    }
});
add_hook('AfterModuleCreateFailed',10,function($vars) use (&$cnAttempts){
    $id=(int)($vars['params']['serviceid']??0);
    if (!$id || !isset($cnAttempts[$id])) return;
    $attempt=$cnAttempts[$id];
    unset($cnAttempts[$id]);
    try {
        $s=Capsule::table('tblhosting')->where('id',$id)->first();
        if ($s) pool()->releaseReservation($id,(int)$s->userid,$attempt);
    } catch (Throwable $e) {logActivity("CloudNAT: check reservation expiry for service #$id");}
});

foreach (['ChangePackage'=>'resize','Create'=>'create','Suspend'=>'suspended','Unsuspend'=>'active','Terminate'=>'retired'] as $event=>$state) {
    add_hook('AfterModule'.$event,10,function($vars) use($state){
        $id=(int)($vars['params']['serviceid']??0);
        try {
            $s=Capsule::table('tblhosting')->where('id',$id)->first();
            if (!$s) throw new RuntimeException('Missing service');
            if ($state==='retired') pool()->releaseReservation($id,(int)$s->userid);
            if ($state==='resize') {
                // WHMCS may persist the target product after the module callback.
                $target=(int)($vars['params']['pid']??$s->packageid);
                if ($target<1) throw new RuntimeException('Missing target product');
                $s->packageid=$target;
                pool()->enqueue($id,$state,$s);
                return;
            }
            $job=pool()->enqueue($id,$state,$s);
            if ($job && in_array(pool()->runJob($job,$s,true),['retry','review'],true))
                logActivity("CloudNAT: inspect job #$job for service #$id");
        } catch(Throwable $e) {
            logActivity("CloudNAT: review $state for service #$id (".get_class($e).")");
        }
    });
}
add_hook('AfterCronJob',10,function(){
    try {
        foreach (pool()->dueJobs() as $job) {
            try {
                $service=Capsule::table('tblhosting')->where('id',$job['service'])->first();
                $status=pool()->runJob($job['id'],$service);
                if ($status==='review') logActivity('CloudNAT: review job #'.$job['id']);
            } catch(Throwable $e) { logActivity('CloudNAT: job worker failed #'.$job['id']); }
        }
        if ($raw=getenv('CLOUDNAT_TRAFFIC_ADDONS')) {
            try {
                $traffic=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
                $capacity=json_decode(getenv('CLOUDNAT_CAPACITY_ADDONS')?:'{}',true,8,JSON_THROW_ON_ERROR);
                if (array_intersect_key($traffic,$capacity)) throw new RuntimeException('Overlapping addon catalog');
                $stats=pool()->reconcileTopups(Capsule::connection()->getPdo(),
                    $traffic,getenv('CLOUDNAT_BILLING_TZ')?:date_default_timezone_get());
                if (array_sum($stats)) logActivity('CloudNAT traffic addons '.json_encode($stats));
            } catch(Throwable $e) {logActivity('CloudNAT: traffic addon reconciliation failed, check catalog and database');}
        }
        if ($raw=getenv('CLOUDNAT_CAPACITY_ADDONS')) {
            try {
                $catalog=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
                $traffic=json_decode(getenv('CLOUDNAT_TRAFFIC_ADDONS')?:'{}',true,8,JSON_THROW_ON_ERROR);
                if (array_intersect_key($catalog,$traffic)) throw new RuntimeException('Overlapping addon catalog');
                $stats=pool()->reconcileUpgrades(Capsule::connection()->getPdo(),$catalog);
                if ($stats['credited'] || $stats['revoked'] || $stats['review'])
                    logActivity('CloudNAT capacity addons '.json_encode($stats,JSON_UNESCAPED_UNICODE));
            } catch(Throwable $e) {logActivity('CloudNAT: capacity addon reconciliation failed, check catalog and database');}
        }
        pool()->reclaim();
        pool()->inspectHealth();
        if (function_exists('localAPI')) {
            pool()->dispatch(function($id){
                return Capsule::table('tblhosting')->join('tblclients','tblclients.id','=','tblhosting.userid')
                    ->where('tblhosting.id',$id)->first(['tblhosting.*','tblclients.language']);
            },'localAPI',getenv('CLOUDNAT_MAIL')?:'off',getenv('CLOUDNAT_LANGUAGE')!=='en');
        }
    } catch(Throwable $e) { logActivity('CloudNAT: queue unavailable'); }
});
add_hook('DailyCronJob',10,function(){
    try { pool()->reports(); pool()->reclaim(); } catch(Throwable $e) { logActivity('CloudNAT: reclaim failed'); }
});
add_hook('ClientAreaProductDetailsOutput',10,function($vars){
    $id=(int)($vars['service']->id??0);
    $client=(int)($_SESSION['uid']??0);
    if (!$client || !$id) return '';
    try {
        $r=pool()->get($id);
        if (!$r || $r['owner']!=$client || $r['state']==='retired' ||
            !Capsule::table('tblhosting')->where('id',$id)->where('userid',$client)->exists()) return '';
        $n=pool()->nodes()[$r['node']];
        $msg='';
        if (empty($_SESSION['cloudnat_nonce'])) $_SESSION['cloudnat_nonce']=bin2hex(random_bytes(32));
        $nonce=$_SESSION['cloudnat_nonce'];
        if (isset($_POST['cn_service']) && (int)$_POST['cn_service']===$id) {
            if (!is_string($_POST['cn_nonce']??null) || !hash_equals($nonce,$_POST['cn_nonce'])) return 'Invalid request';
            $revision=filter_var($_POST['cn_revision']??null,FILTER_VALIDATE_INT);
            if ($revision===false) return 'CloudNAT · Reload the service page';
            if (isset($_POST['cn_batch'])) {
                if ($_POST['cn_batch']==='preview') {
                    $text=$_POST['cn_lines']??'';
                    unset($_SESSION['cn_batch'][$id]);
                    try {
                        $batchPreview=pool()->batchMap($id,$client,$text,$revision);
                    } catch (RuntimeException $e) {
                        $batchPreview=[];
                        $batchError=$e->getMessage()==='Mapping revision changed'?'stale':'invalid';
                    }
                    if ($batchPreview) {
                        $batchTicket=bin2hex(random_bytes(24));
                        $_SESSION['cn_batch'][$id]=[$batchTicket,$client,$text,$revision,time()+300];
                    }
                    $msg=$batchPreview?'Review changes · 尚未保存':'No changes · 没有变化';
                } elseif ($_POST['cn_batch']==='commit') {
                    [$token,$uid,$text,$rev,$expiry]=$_SESSION['cn_batch'][$id]??[null,null,null,null,0];
                    if ($uid!==$client || $rev!==$revision || $expiry<=time() || !is_string($_POST['cn_ticket']??null) ||
                        !hash_equals($token,$_POST['cn_ticket'])) return 'CloudNAT · Preview expired · 请重新预览';
                    unset($_SESSION['cn_batch'][$id]);
                    $r=pool()->batchMap($id,$client,$text,$rev,true);
                    unset($text);
                } else return 'Invalid request';
            } elseif (isset($_POST['cn_sources'])) {
                pool()->setSources($id,$client,(int)($_POST['cn_revision']??0),$_POST['cn_sources']);
            } else {
            $dst=($_POST['cn_dst']??'')==='' ? null : filter_var($_POST['cn_dst'],FILTER_VALIDATE_INT);
            $src=filter_var($_POST['cn_src']??'',FILTER_VALIDATE_INT);
            if (!$src || $dst===false) return 'Invalid port';
            if (($_POST['cn_close']??'')==='1') {
                if (!pool()->agentInfo($r['node'])['close']) return 'CloudNAT · Port closure unavailable · 节点尚未确认支持';
                $proto=$_POST['cn_protocol']??'';
                if (!in_array($proto,['tcp','udp'],true)) return 'Invalid protocol';
                $r=pool()->batchMap($id,$client,"$proto $src off",$revision,true);
            } else $r=pool()->map($id,$client,(string)$_POST['cn_protocol'],$src,$dst,$revision);
            }
            if (!$msg) $msg='Saved · Pending Node Sync';
        }
        ob_start();
        require __DIR__.'/src/client.php';
        return ob_get_clean();
    } catch(Throwable $e) {logActivity("CloudNAT: client operation failed #$id");return 'CloudNAT · Unable to process request';}
});
