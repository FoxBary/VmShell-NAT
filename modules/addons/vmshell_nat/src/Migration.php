<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Migration
{
    private string $migrationActor='local-cli';

    public function migrationQueue():array
    {
        $queue=[];
        foreach ($this->query("SELECT m.*,s.plan,(SELECT snapshot FROM cn_events e WHERE e.service=m.service AND e.action='migration-hold' ORDER BY e.id DESC LIMIT 1) AS history FROM cn_moves m LEFT JOIN cn_move_stage s USING(service) WHERE m.expires>?",[time()]) as $r) {
            $data=json_decode($r['plan']??$r['history']??'{}',true,32,JSON_THROW_ON_ERROR);
            if (($data['holdId']??null)!==$r['digest'] || $data['dest']!==$r['node'] || $data['service']!==$r['service'])
                throw new RuntimeException('Missing migration history');
            $data['staged']=$r['plan']!==null;
            $data['issues']=[];
            foreach ($data['versions'] as $node=>$rev) {
                try {
                    $this->requireMoveReceipt($node,$data['staged']?$this->syncState($node)['revision']:$rev);
                } catch (RuntimeException $e) { $data['issues'][$node]=$e->getMessage(); }
            }
            $queue[]=$data;
        }
        return $queue;
    }

    public function adminMove(string $action,string $dest,array $input,int $admin):array
    {
        $sid=filter_var($input['service']??null,FILTER_VALIDATE_INT);
        $product=filter_var($input['product']??null,FILTER_VALIDATE_INT);
        if ($sid<1 || $admin<1) throw new RuntimeException('服务编号无效');
        $this->migrationActor='admin:'.$admin;
        try {
            if ($action==='move-preview' || $action==='move-hold') {
                if ($product<1) throw new RuntimeException('产品编号无效');
                return $this->planMigration($sid,$dest,$product,$action==='move-preview'?null:($input['digest']??''));
            }
            $ticket=$input['ticket']??'';
            if (($input['confirm_service']??null)!==(string)$sid ||
                !$this->query('SELECT service FROM cn_moves WHERE service=? AND node=? AND digest=? AND expires>?',[$sid,$dest,$ticket,time()]))
                throw new RuntimeException('请核对服务编号、目标节点与预留有效期');
            switch ($action) {
                case 'move-cancel': $this->cancelMigration($sid,$ticket); return ['message'=>'预留已取消'];
                case 'move-drain': return ['message'=>'已暂停源转发，请等待回执 · 版本 '.$this->drainMigration($sid,$ticket)];
                case 'move-abort': $job=$this->finishMigration($sid,$ticket,null,null); break;
                case 'move-transfer': $job=$this->finishMigration($sid,$ticket,trim($input['vmid']??''),trim($input['ip']??'')); break;
                default: throw new RuntimeException('无效迁移操作');
            }
            return ['message'=>$job?'已提交恢复任务 #'.$job.'，等待 WHMCS 校验和节点回执':'已交回现有计费任务处理'];
        } finally { $this->migrationActor='local-cli'; }
    }

    public function planMigration(int $service,string $dest,int $product,?string $confirm=null):array
    {
        return $this->atomic(function()use($service,$dest,$product,$confirm){
            $l=$this->get($service);
            $old=$this->subscription($service);
            $n=$this->nodes[$dest]??null;
            if (!$l || !$old || !$n || $l['node']===$dest || $l['state']!=='active')
                throw new RuntimeException('需要活动租约和另一目标节点');
            $source=$l['node'];
            $plan=$this->planFor($dest,$product);
            $owner=$l['owner'];
            $policy=$this->policy($dest);
            $from=$this->policy($source);
            $errors=[];
            if ($this->hasUpgrades($service)) $errors[]='需先核对已购端口及带宽';
            $versions=[];
            foreach ([$source,$dest] as $id) {
                $s=$this->syncState($id);
                $versions[$id]=$s['revision'];
                if ($s['revision']!==$s['acknowledged'] || $s['error'] || $s['ack_at']>time() ||
                    $s['ack_at']<time()-$this->policy($id)['receiptTTL']) $errors[]="$id 缺少有效回执";
                if (empty($this->deployments[$id]['sessionFence']) ||
                    !$this->query('SELECT node FROM cn_fence WHERE node=?',[$id])) $errors[]="$id 未开启会话隔离";
            }
            if ($this->maintenance($dest)['paused']) $errors[]='目标节点维护中';
            if (!$this->inventoryPath) $errors[]='缺少可信清单';
            else {
                $doc=$this->readInventory($this->inventoryPath);
                $issues=$this->bindingIssues($doc);
                if (isset($doc['_handoff']) || !empty($doc['issues']) || isset($issues[$source]) || isset($issues[$dest]))
                    $errors[]='虚拟机身份待核对';
            }
            if ($this->query("SELECT id FROM cn_jobs WHERE service=? AND status NOT IN ('applied','superseded')",[$service]))
                $errors[]='存在未完成任务';
            if ($this->query('SELECT service FROM cn_moves WHERE service=? AND expires>?',[$service,time()]))
                $errors[]='已有迁移预留';
            if ($policy['guestSSH']!==$from['guestSSH'] || $policy['protocol']!==$from['protocol'])
                $errors[]='SSH 内部端口或转发协议不同';
            $maps=json_decode($l['overrides'],true,32,JSON_THROW_ON_ERROR);
            if (count($maps)>min($plan['maps'],$policy['custom']?$policy['maxMaps']:0))
                $errors[]='自定义端口配额不足';
            if (in_array('off',$maps,true) && !$this->agentInfo($dest)['close']) $errors[]='目标未确认支持关闭端口';
            $ipv6=$this->addresses($service,$owner);
            if ($plan['ipv6']<count($ipv6)) $errors[]='IPv6 数量减少';
            if ($ipv6 && !empty($this->deployments[$source]['routed6']) && empty($this->deployments[$dest]['routed6']))
                $errors[]='目标未配置 IPv6 路由';
            $taken=array_merge(array_column($this->query('SELECT slot FROM cn_leases WHERE node=?',[$dest]),'slot'),
                array_column($this->reservations($dest),'slot'));
            if (!$this->remaining($dest,$product,$plan,max(0,$policy['salesLimit']-count($taken)),$this->addressPool($dest)['free']))
                $errors[]='目标套餐库存不足';
            $choice=null;
            $rank=PHP_INT_MAX;
            foreach ($this->blocks($n) as $slot=>[$ssh,$first,$last]) {
                if (!self::acceptsSlot($n,$product,$slot) || in_array($slot,$taken,true)) continue;
                $last=$first+$plan['ports']-1;
                $score=(int)($first!==$l['first'])*2+(int)($ssh!==$l['ssh']);
                if ($score>=$rank) continue;
                $rank=$score;
                $choice=compact('slot','ssh','first','last')+['ingress'=>$this->inlet($dest,$slot),'egress'=>$this->outlet($dest,$slot)];
            }
            $remap=[];
            if (!$choice) $errors[]='无可用端口组';
            else foreach ($maps as $key=>$value) {
                [$proto,$port]=explode('/',$key);
                $new=$choice['first']+((int)$port-$l['first']);
                if ($new>$choice['last']) $errors[]="映射 $key 超出新端口段";
                else $remap[$key]=['external'=>$new,'internal'=>$value];
            }
            $usage=$this->usage($service,$owner);
            $data=compact('service','owner','source','dest','product','versions','choice','remap','ipv6','old','plan','errors')+
                ['original'=>['ingress'=>$this->inlet($source,$l['slot']),'egress'=>$this->outlet($source,$l['slot']),
                    'ssh'=>$l['ssh'],'first'=>$l['first'],'last'=>$l['last'],'ip'=>$l['ip']],
                 'sources'=>$this->sources($service,$owner),'targetServer'=>$n['server']];
            $digest=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
            $data+=compact('digest','usage');
            if ($confirm!==null) {
                if ($errors || !hash_equals($digest,$confirm)) throw new RuntimeException('计划已变化或未通过检查，请重新预览');
                $this->query('DELETE FROM cn_moves WHERE expires<=?',[time()]);
                $data['expires']=time()+900;
                $data['holdId']=bin2hex(random_bytes(16));
                $this->query('INSERT INTO cn_moves VALUES(?,?,?,?,?,?,?,?,?)',
                   [$service,$owner,$product,$n['server'],$dest,$choice['slot'],$plan['ipv6'],$data['expires'],$data['holdId']]);
                $this->moveEvent($service,'migration-hold',$data);
            }
            return $data;
        });
    }

    private function moveEvent(int $service,string $action,array $data):void
    {
        $this->query("INSERT INTO cn_events(at,service,action,actor,snapshot) VALUES(?,?,?,?,?)",
            [time(),$service,$action,$this->migrationActor,json_encode($data,JSON_THROW_ON_ERROR)]);
    }

    public function cancelMigration(int $service,string $digest):void
    {
        $this->atomic(function()use($service,$digest){
            $r=$this->query('SELECT * FROM cn_moves WHERE service=? AND digest=?',[$service,$digest])[0]??null;
            if (!$r) throw new RuntimeException('迁移预留不存在或摘要不符');
            if ($this->query('SELECT service FROM cn_move_stage WHERE service=?',[$service]))
                throw new RuntimeException('Use abort for a staged migration');
            $this->query('DELETE FROM cn_moves WHERE service=?',[$service]);
            $this->moveEvent($service,'migration-cancel',$r);
        });
    }

    private function cooling(string $node,string $ip):bool
    {
        return (bool)$this->query('SELECT id FROM cn_move_cooldown WHERE node=? AND ip=?',[$node,$ip]);
    }

    private function expireMoves():void
    {
        foreach ($this->query('SELECT * FROM cn_move_cooldown WHERE expires<=?',[time()]) as $row) {
            $s=$this->syncState($row['node']);
            if ($s['error'] || $s['acknowledged']!==$s['revision'] ||
                $s['ack_at']<time()-$this->policy($row['node'])['receiptTTL']) continue;
            $this->query('UPDATE cn_v6 SET service=NULL WHERE service=?',[-$row['id']]);
            $this->query('DELETE FROM cn_move_cooldown WHERE id=?',[$row['id']]);
            $this->moveEvent(0,'migration-release',$row);
        }
    }

    public function drainMigration(int $sid,string $holdId):int
    {
        return $this->atomic(function()use($sid,$holdId){
            $r=$this->query('SELECT * FROM cn_moves WHERE service=? AND digest=? AND expires>?',[$sid,$holdId,time()])[0]??null;
            if (!$r || $this->query('SELECT service FROM cn_move_stage WHERE service=?',[$sid]))
                throw new RuntimeException('Invalid migration hold');
            $event=$this->query("SELECT snapshot FROM cn_events WHERE service=? AND action='migration-hold' ORDER BY id DESC LIMIT 1",[$sid])[0]??null;
            $p=json_decode($event['snapshot']??'{}',true,32,JSON_THROW_ON_ERROR);
            if (($p['holdId']??null)!==$holdId) throw new RuntimeException('Missing migration history');
            $l=$this->get($sid);
            if (!$l || $l['state']!=='active' || $l['owner']!==$r['owner'] || $l['node']!==$p['source'] ||
                $this->maintenance($r['node'])['paused'] || $this->query("SELECT id FROM cn_jobs WHERE service=? AND status NOT IN ('applied','superseded')",[$sid]))
                throw new RuntimeException('Source changed or busy');
            $this->requireBinding($sid);
            foreach ($p['versions'] as $node=>$rev) $this->requireMoveReceipt($node,$rev);
            $this->query("UPDATE cn_leases SET state='suspended' WHERE service=?",[$sid]);
            $this->query('DELETE FROM cn_counters WHERE service=?',[$sid]);
            $this->endIngressCheck($l['node'],$sid,'migration');
            $this->log($this->get($sid),'migration-drain',$this->migrationActor);
            $p['versions'][$l['node']]=$this->syncState($l['node'])['revision'];
            $p['started']=time();
            $this->query('INSERT INTO cn_move_stage VALUES(?,?)',[$sid,json_encode($p,JSON_THROW_ON_ERROR)]);
            $this->query('UPDATE cn_moves SET expires=253402300799 WHERE service=?',[$sid]);
            return $p['versions'][$l['node']];
        });
    }

    private function requireMoveReceipt(string $node,int $rev):void
    {
        $s=$this->syncState($node);
        if ($s['revision']!==$rev || $s['acknowledged']!==$rev || $s['error'] || $s['ack_at']>time() ||
            $s['ack_at']<time()-$this->policy($node)['receiptTTL'] || empty($this->deployments[$node]['sessionFence']) ||
            !$this->query('SELECT node FROM cn_fence WHERE node=?',[$node]))
            throw new RuntimeException("Pending or changed migration receipt $node");
    }

    public function finishMigration(int $sid,string $holdId,?string $vmid,?string $ip):int
    {
        return $this->atomic(function()use($sid,$holdId,$vmid,$ip){
            $row=$this->query('SELECT plan FROM cn_move_stage JOIN cn_moves USING(service) WHERE service=? AND digest=?',[$sid,$holdId])[0]??null;
            if (!$row || !$this->inventoryPath) throw new RuntimeException('Missing staged migration');
            $p=json_decode($row['plan'],true,32,JSON_THROW_ON_ERROR);
            $src=$p['source']; $dest=$p['dest'];
            $l=$this->get($sid);
            if ($l['state']!=='suspended' || $l['node']!==$src || $l['owner']!==$p['owner'] ||
                $this->query('SELECT service FROM cn_identity_hold WHERE service=?',[$sid]))
                throw new RuntimeException('Lease changed');
            $this->requireMoveReceipt($src,$this->syncState($src)['revision']);
            $doc=$this->readInventory($this->inventoryPath);
            $entry=$doc['services'][$sid]??[];
            $first=$this->query('SELECT min(first_seen) AS stamp FROM cn_observed WHERE node=? AND revision>=?',[$src,$p['versions'][$src]])[0]['stamp']??null;
            if (!$first || $doc['generated']<$first || isset($doc['_handoff']) || !empty($doc['issues']) ||
                ($entry['owner']??null)!==$l['owner']) throw new RuntimeException('Collect fresh inventory after source withdrawal');
            $pending=$this->query("SELECT id FROM cn_jobs WHERE service=? AND status NOT IN ('applied','superseded')",[$sid]);
            if ($vmid!==null) {
                if ($pending) throw new RuntimeException('Review intervening WHMCS jobs before transfer');
                $this->requireMoveReceipt($dest,$this->syncState($dest)['revision']);
                $c=$p['choice'];
                $to=$this->nodes[$dest];
                $policy=$this->policy($dest);
                $from=$this->policy($src);
                if ($this->maintenance($dest)['paused'] || $this->planFor($dest,$p['product'])!==$p['plan'] ||
                    $policy['guestSSH']!==$from['guestSSH'] || $policy['protocol']!==$from['protocol'] ||
                    count($p['remap'])>min($p['plan']['maps'],$policy['custom']?$policy['maxMaps']:0) ||
                    $this->outlet($dest,$c['slot'])!==$c['egress'] || $this->cooling($dest,$ip) ||
                    !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
                    !in_array(ip2long($ip)-ip2long(explode('/',$to['subnet'])[0]),range(2,254),true) ||
                    $this->placement($to['server'],$p['product'],$sid,$l['owner'],$ip)!==[$dest,$vmid])
                    throw new RuntimeException('Destination mismatch');
                $maps=[];
                foreach ($p['remap'] as $key=>$m) {
                    if ($m['internal']==='off' && !$this->agentInfo($dest)['close']) throw new RuntimeException('Missing close capability');
                    $maps[explode('/',$key)[0].'/'.$m['external']]=$m['internal'];
                }
                $this->query('INSERT INTO cn_move_cooldown(node,slot,ip,expires) VALUES(?,?,?,?)',
                    [$src,$l['slot'],$l['ip'],time()+3600*$from['quarantineHours']]);
                $cool=(int)$this->db->lastInsertId();
                $this->query('UPDATE cn_v6 SET service=? WHERE service=?',[-$cool,$sid]);
                $this->reserveIPv6($dest,$sid,$p['plan']['ipv6']);
                $this->query('UPDATE cn_vm SET server=?,vmid=? WHERE service=?',[$to['server'],$vmid,$sid]);
                $this->query('UPDATE cn_subscription SET product=?,data=? WHERE service=?',[$p['product'],json_encode($p['plan'],JSON_THROW_ON_ERROR),$sid]);
                $this->query('UPDATE cn_leases SET node=?,ip=?,slot=?,ssh=?,first=?,last=?,overrides=? WHERE service=?',
                    [$dest,$ip,$c['slot'],$c['ssh'],$c['first'],$c['last'],json_encode($maps,JSON_THROW_ON_ERROR),$sid]);
                $this->query('DELETE FROM cn_applied_cap WHERE service=?',[$sid]);
                $this->log($this->get($sid),'migration-transfer',$this->migrationActor);
            } else {
                $this->requireBinding($sid);
                $this->moveEvent($sid,'migration-abort',$l);
            }
            $this->query('DELETE FROM cn_move_stage WHERE service=?',[$sid]);
            $this->query('DELETE FROM cn_moves WHERE service=?',[$sid]);
            $this->requireBinding($sid);
            // On abort, leave any intervening billing action in control. Never force a resume.
            if ($pending) return 0;
            $now=time();
            $this->query("INSERT INTO cn_jobs(service,owner,server,product,ip,action,status,created,updated,due,node)
                VALUES(?,?,?,?,?,'active','queued',?,?,?,?)",[$sid,$l['owner'],$entry['server'],$entry['product'],$entry['ip'],$now,$now,$now,$entry['node']]);
            $job=(int)$this->db->lastInsertId();
            $this->jobLog($job,'queued','migration');
            return $job;
        });
    }
}
