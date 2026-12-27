<?php
defined('WHMCS') or exit;
require_once __DIR__.'/src/bootstrap.php';
use CloudNAT\AdminAccess;
use function CloudNAT\{pool,esc};

function vmshell_nat_config() {
    return ['name'=>'VmShell CloudNAT','description'=>'Dual-IP NAT · Port pools and service lifecycle',
        'version'=>'0.9.36','author'=>'VmShell INC','language'=>'english'];
}
function vmshell_nat_activate() {
    try { pool(); return ['status'=>'success','description'=>'CloudNAT ready']; }
    catch(Throwable $e) {return ['status'=>'error','description'=>'Check CLOUDNAT_HOME, config.json and PDO SQLite permissions'];}
}
function vmshell_nat_deactivate() {
    foreach(pool()->all() as $r) if ($r['state']!=='retired')
        return ['status'=>'error','description'=>'Migrate allocated services before deactivation'];
    return ['status'=>'success','description'=>'Lease history retained'];
}
function vmshell_nat_output($vars) {
    $admin=filter_var($_SESSION['adminid']??null,FILTER_VALIDATE_INT);
    if (!$admin || $admin<1) return;
    $role=AdminAccess::role($admin);
    $p=pool();
    $nonce=$_SESSION['cn_admin_token']??=bin2hex(random_bytes(32));
    if (($_SERVER['REQUEST_METHOD']??'')==='GET' && isset($_SERVER['HTTP_X_CLOUDNAT_OVERVIEW'])) {
        if (!hash_equals($nonce,$_SERVER['HTTP_X_CLOUDNAT_OVERVIEW'])) return;
        if (!headers_sent()) header('Cache-Control: private, no-store');
        $fragment=true;
        require __DIR__.'/src/summary.php';
        require __DIR__.'/src/overview.php';
        return;
    }
    if (isset($_POST['cn_retry']) || isset($_POST['cn_policy'])) {
        $action=AdminAccess::action($_POST);
        $id=$_POST['cn_policy']??null;
        $target=$action==='retry'?'job/'.$_POST['cn_retry']:(is_string($id)&&(in_array($action,['register-preview','register'],true)
            ?in_array($id,$p->pendingNodes(),true):isset($p->nodes()[$id]))?$id:'');
        $valid=is_string($_POST['cn_admin_token']??null) && hash_equals($nonce,$_POST['cn_admin_token']);
        $outcome=!$valid?'csrf':(!$target || !AdminAccess::allowed($role,$action)?'denied':'started');
        $request=$p->beginRequest($admin,$role,$action,$target,$outcome);
        if ($outcome!=='started') {
            echo $valid?'当前角色无此操作权限或目标无效':'请求验证失败，请刷新后重试';
            return;
        }
        $accepted=false;
        try {
            if ($action==='retry') {
                $p->requeue((int)$_POST['cn_retry'],$admin);
                echo '<p class="alert alert-success">已排队，下一次定时任务核对 WHMCS 服务状态。</p>';
            } else {
                $rev=(int)($_POST['cn_version']??0);
                if (str_starts_with($action,'move-')) {
                    $moveResult=true;
                    $movePreview=$p->adminMove($action,$id,$_POST,$admin);
                } elseif ($action==='rebind') {
                    $p->rebindAddress($id,(int)($_POST['job']??0),$rev,$_POST['old_ip']??'',trim($_POST['new_ip']??''),$admin,$_POST['reason']??'');
                    echo '<p class="alert alert-success">私网地址已更新，转发仍隔离。请等待新回执后复核恢复任务。</p>';
                } elseif ($action==='outlet-preview') {
                    $outletReview=$p->outletPreview($id,$_POST['primary']??'',$_POST['mode']??'',
                        filter_var($_POST['cn_version']??null,FILTER_VALIDATE_INT,FILTER_NULL_ON_FAILURE)??-1,$_POST['reason']??'');
                    $outletTicket=bin2hex(random_bytes(24));
                    $_SESSION['cn_outlet']=[$outletTicket,$outletReview,$admin,time()+300];
                } elseif ($action==='outlet-commit') {
                    [$token,$draft,$actor,$expiry]=$_SESSION['cn_outlet']??[null,null,null,0];
                    if ($actor!==$admin || $expiry<=time() || $draft['node']!==$id || !is_string($_POST['cn_ticket']??null)
                        || !hash_equals($token,$_POST['cn_ticket'])) throw new RuntimeException('切换预览已失效');
                    unset($_SESSION['cn_outlet']);
                    $args=[$draft['rev'],"admin/$admin",$draft['reason']];
                    if ($draft['mode']==='auto') $p->resumeOutlet($id,$draft['ip'],...$args);
                    else $p->switchOutlet($id,$draft['ip'],$draft['mode']==='failover',...$args);
                    echo '<p class="alert alert-success">出口策略已保存，请等待节点回执。</p>';
                } elseif ($action==='register-preview') {
                    $registration=$p->registration($id,$_POST['layout']??[]);
                    $registrationToken=bin2hex(random_bytes(24));
                    $_SESSION['cn_registration']=[$registrationToken,$registration,$admin,time()+300];
                } elseif ($action==='register') {
                    [$token,$pending,$actor,$expiry]=$_SESSION['cn_registration']??[null,null,null,0];
                    if ($actor!==$admin || $expiry<=time() || $pending['node']!==$id ||
                        !hash_equals($token,(string)($_POST['cn_ticket']??''))) throw new RuntimeException('登记预览已失效');
                    unset($_SESSION['cn_registration']);
                    $p->registerNode($pending,$admin);
                    echo '<p class="alert alert-success">节点已登记，正在等待部署验收。</p>';
                } elseif (in_array($action,['archive','restore'],true)) {
                    if (($_POST['confirm_node']??null)!==$id) throw new RuntimeException('请输入完整节点名称确认');
                    $p->setArchived($id,(int)($_POST['maintenance_id']??0),$action==='archive',$_POST['reason']??'',$admin);
                    echo $action==='archive'?'节点已归档，历史记录保留。':'节点已恢复至维护状态，请等候新回执后再开放分配。';
                } elseif ($action==='maintenance') {
                    $version=filter_var($_POST['maintenance_id']??null,FILTER_VALIDATE_INT);
                    if ($version===false || !in_array($_POST['pause']??null,['0','1'],true))
                        throw new RuntimeException('无效维护参数');
                    $p->setMaintenance($id,$version,$_POST['pause']==='1',$_POST['reason']??'',$admin);
                    echo '<p class="alert alert-success">维护状态已更新，原有转发不变。</p>';
                } elseif ($action==='guard') {
                    if (!isset($_POST['deny']) || !in_array($_POST['smtp']??null,['0','1'],true)) throw new RuntimeException('策略不完整');
                    $p->setGuard($id,$rev,$_POST['deny'],$_POST['smtp']==='1',$admin);
                    echo '<p class="alert alert-success">安全策略已保存，等待节点确认。</p>';
                } elseif ($action==='plan' || $action==='reset-plan') {
                    $product=filter_var($_POST['product']??null,FILTER_VALIDATE_INT);
                    if (!$product) throw new RuntimeException('产品编号无效');
                    if ($action==='plan') $p->savePlan($id,$product,$rev,$_POST,$admin);
                    else $p->resetPlan($id,$product,$rev,$admin);
                    echo '<p class="alert alert-success">套餐已更新，已有租约未变更。</p>';
                } elseif ($action==='ipv6') {
                    $quota=filter_var($_POST['quota']??null,FILTER_VALIDATE_INT);
                    if ($quota===false || !isset($_POST['addresses'])) throw new RuntimeException('缺少地址清单或配额');
                    $p->configureIPv6($id,$rev,$quota,$_POST['addresses'],$admin);
                    echo '<p class="alert alert-success">IPv6 库存已保存，未更改节点路由。</p>';
                } elseif ($action==='policy') {
                    $p->configure($id,$rev,$_POST,$admin);
                    echo '<p class="alert alert-success">策略已保存，请核对节点回执。</p>';
                } elseif ($action==='preview'||$action==='rollback') {
                    $review=$p->plan($id,$rev,$_POST['config']??[],$action==='rollback'?(int)($_POST['rollback']??0):0);
                    $ticket=bin2hex(random_bytes(24));
                    if (!$review['blocked']) $_SESSION['cn_review']=[$ticket,$review,$admin,time()+300];
                } elseif ($action==='commit') {
                    [$token,$pending,$actor,$expiry]=$_SESSION['cn_review']??[null,null,null,0];
                    if ($actor!==$admin || $expiry<=time() || $pending['id']!==$id || $pending['rev']!==$rev ||
                        !hash_equals($token,(string)($_POST['cn_ticket']??''))) throw new RuntimeException('预览已过期，请重新核对');
                    unset($_SESSION['cn_review']);
                    $p->commitProfile($pending,$admin);
                    echo '<p class="alert alert-success">版本已保存。请重新生成节点配置包并检查部署。</p>';
                } else throw new RuntimeException('未知操作');
            }
            $accepted=true;
        } catch (Throwable $e) {
            echo '<p class="alert alert-danger">'.esc(get_class($e)===RuntimeException::class?$e->getMessage():'保存失败，请核查数据库').'</p>';
        } finally {
            $p->endRequest($request,$accepted);
        }
    }
    $rows=$p->all();
    require __DIR__.'/src/dashboard.php';
}
