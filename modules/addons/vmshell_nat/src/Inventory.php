<?php
declare(strict_types=1);
namespace CloudNAT;
require_once __DIR__.'/PlacementConfig.php';
use RuntimeException;

trait Inventory
{
    public function guestFeed(string $node,string $nonce):array
    {
        if (!isset($this->nodes[$node]) || !$this->inventoryPath || !preg_match('/^[a-f0-9]{64}$/D',$nonce))
            throw new RuntimeException('Missing trusted guest inventory or nonce');
        return $this->atomic(function()use($node,$nonce){
            $doc=$this->readInventory($this->inventoryPath);
            if (isset($doc['_handoff']) || !empty($this->bindingIssues($doc)[$node]))
                throw new RuntimeException('Unverified guest inventory');
            $list=[];
            foreach ($this->query("SELECT l.service,l.ip,l.owner,v.vmid FROM cn_leases l JOIN cn_vm v USING(service)
                WHERE l.node=? AND l.state IN ('active','suspended') ORDER BY l.slot",[$node]) as $row) {
                $list[]=['node'=>$node,'vmid'=>$row['vmid'],'ip'=>$row['ip'],
                    'ipv6'=>$this->addresses($row['service'],$row['owner'])];
            }
            return ['kind'=>'cloudnat-guests-v1','node'=>$node,'nonce'=>$nonce,
                'generated'=>$doc['generated'],'services'=>(object)$list];
        });
    }

    private function enforceInventory():void
    {
        if ($this->inventoryPath===null && $this->query('SELECT 1 FROM cn_inventory_required'))
            throw new RuntimeException('Trusted inventory required: configure CLOUDNAT_INVENTORY');
    }

    // The controller publishes this inventory outside the web root. No client overrides.
    private function placement(int $server,int $product,int $service,int $owner,string $ip): ?array
    {
        $candidates=array_filter($this->nodes,fn($n)=>$n['server']===$server && in_array($product,$n['products'],true));
        if (!$candidates) return null;
        $id=array_key_first($candidates);
        $this->enforceInventory();
        $path=$this->inventoryPath;
        if ($path===null) {
            if (count($candidates)>1) throw new RuntimeException('Trusted inventory required for shared products');
            return [$id,null];
        }
        $doc=$this->readInventory($path);
        $entry=$doc['services'][$service]??null;
        if (!is_array($entry) || isset($doc['issues'][$service])
            || ($entry['server']??null)!==$server || ($entry['owner']??null)!==$owner
            || ($entry['ip']??null)!==$ip || ($entry['product']??null)!==$product
            || (isset($doc['_handoff']) && $doc['_handoff']===($entry['node']??null))
            || !isset($candidates[$entry['node']??'']) || !preg_match('/^kvm[1-9][0-9]{0,15}$/D',$entry['vmid']??''))
            throw new RuntimeException('Stale or inconsistent VM inventory');
        return [$entry['node'],$entry['vmid']];
    }

    private function readInventory(string $path,?array $expected=null): array
    {
        clearstatcache(true,$path);
        if (!is_file($path) || is_link($path) || (fileperms($path)&0022) || filesize($path)>8388608)
            throw new RuntimeException('Inventory unavailable or writable by others');
        $raw=file_get_contents($path);
        $doc=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        $at=$doc['generated']??null;
        if (!is_int($at) || $at>time()+5 || $at<time()-180 || !is_array($doc['services']??null)
            || !is_array($doc['issues']??[])) throw new RuntimeException('Stale or invalid inventory');
        $current=PlacementConfig::digest($expected??$this->nodes);
        unset($doc['_handoff']);
        $doc['_hash']=hash('sha256',$raw);
        if (($doc['placementDigest']??null)!==$current) {
            // Only the exact file present at registration may bridge one topology change.
            $transition=$expected===null && $path===$this->inventoryPath
                ? ($this->query('SELECT node FROM cn_handoff WHERE prior_hash=? AND next_digest=? AND started>=?',
                    [$doc['_hash'],$current,time()-180])[0]??null) : null;
            if (!$transition || $this->maintenance($transition['node'])['paused']!==1)
                throw new RuntimeException('Inventory placement configuration out of sync');
            $prior=$this->nodes;
            unset($prior[$transition['node']]);
            if (($doc['placementDigest']??null)!==PlacementConfig::digest($prior))
                throw new RuntimeException('Inventory placement configuration out of sync');
            $doc['_handoff']=$transition['node'];
        }
        return $doc;
    }

    private function bindingIssues(array $doc, ?int $service=null, array &$conflicts=[]): array
    {
        $sql="SELECT l.service,l.node,l.owner,l.ip,v.vmid,v.server,s.product
              FROM cn_leases l LEFT JOIN cn_vm v USING(service)
              LEFT JOIN cn_subscription s USING(service) WHERE l.state IN ('active','suspended')";
        $rows=$this->query($sql.($service===null?'':' AND l.service=?').' ORDER BY l.service',
            $service===null?[]:[$service]);
        $issues=[];
        foreach ($rows as $lease) {
            $sid=$lease['service'];
            $entry=$doc['services'][$sid]??null;
            $reason=null;
            if (!is_array($entry) || isset($doc['issues'][$sid])) $reason='unverified';
            elseif ($lease['vmid']===null || $lease['product']===null) $reason='unbound';
            else foreach (['node','server','vmid','owner','ip','product'] as $key) {
                if (($entry[$key]??null)!==$lease[$key]) {
                    $reason=$key;
                    break;
                }
            }
            if ($service===null && in_array($reason,['vmid','owner','ip','node','server'],true)
                && is_int($entry['owner']??null) && $entry['owner']>0
                && is_int($entry['server']??null) && $entry['server']>0
                && is_string($entry['vmid']??null) && preg_match('/^kvm[1-9][0-9]{0,15}$/D',$entry['vmid'])
                && is_string($entry['node']??null) && isset($this->nodes[$entry['node']])
                && filter_var($entry['ip']??'',FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))
                $conflicts[$sid]=$reason;
            if ($reason!==null) $issues[$lease['node']][]="#$sid $reason";
        }
        return $issues;
    }

    private function requireBinding(int $service):void
    {
        $this->enforceInventory();
        if ($this->inventoryPath===null) return;
        $doc=$this->readInventory($this->inventoryPath);
        if ($this->bindingIssues($doc,$service)) throw new RuntimeException('VM identity conflict');
    }

    private function checkInventory():void
    {
        if ($this->inventoryPath===null) {
            if ($this->query('SELECT 1 FROM cn_inventory_required'))
                $this->condition(array_key_first($this->nodes),'inventory',true,'Missing CLOUDNAT_INVENTORY');
            return;
        }
        try {
            $doc=$this->readInventory($this->inventoryPath);
            $conflicts=[];
            $issues=$this->bindingIssues($doc,null,$conflicts);
            $detail=count($doc['issues']??[]).' unresolved services';
            $bad=!empty($doc['issues']);
        } catch (\Throwable $e) {
            $detail=$e->getMessage()==='Inventory placement configuration out of sync' ? $e->getMessage() : 'Inventory unavailable, invalid or expired';
            $bad=true;
        }
        if (isset($issues) && !isset($doc['_handoff']))
            $this->query('DELETE FROM cn_handoff WHERE next_digest=?',[$doc['placementDigest']]);
        if (isset($issues)) foreach ($conflicts as $sid=>$reason) {
            $lease=$this->get($sid);
            if (($this->deployment($lease['node'])['isolateIdentityConflict']??false)!==true) continue;
            $this->isolateBinding($lease,$reason);
        }
        // An unreadable feed cannot establish recovery of a previously reported conflict.
        if (isset($issues)) foreach ($this->nodes as $node=>$_) {
            $items=$issues[$node]??[];
            $this->condition($node,'lease_identity',(bool)$items,
                count($items).' mismatches '.implode(', ',array_slice($items,0,10)));
        }
        $this->condition(array_key_first($this->nodes),'inventory',$bad,$detail);
    }

    private function isolateBinding(array $lease,string $reason):void
    {
        $sid=$lease['service'];
        if ($lease['state']!=='active') {
            $this->query('UPDATE cn_identity_hold SET approved_job=NULL WHERE service=?',[$sid]);
            return;
        }
        $node=$lease['node'];
        $this->query('DELETE FROM cn_counters WHERE service=?',[$sid]);
        $this->query("UPDATE cn_leases SET state='suspended' WHERE service=?",[$sid]);
        $this->endIngressCheck($node,$sid,'identity isolation');
        $this->log($this->get($sid),'identity-isolate','inventory/'.$reason);
        $rev=$this->syncState($node)['revision'];
        $this->query('INSERT INTO cn_identity_hold(service,revision,reason) VALUES(?,?,?)',[$sid,$rev,$reason]);
        foreach ($this->query("SELECT id FROM cn_jobs WHERE service=? AND status IN ('queued','retry','sync','held','review')
                AND action IN ('create','active','resize')",[$sid]) as $old) {
            $this->query("UPDATE cn_jobs SET status='superseded',updated=? WHERE id=?",[time(),$old['id']]);
            $this->jobLog($old['id'],'superseded','identity-isolate');
        }
        $last=$this->query('SELECT action FROM cn_jobs WHERE service=? ORDER BY id DESC LIMIT 1',[$sid])[0]??null;
        if (in_array($last['action']??null,['retired','suspended'],true)) return;
        $now=time();
        $this->query("INSERT INTO cn_jobs(service,owner,server,product,ip,action,status,created,updated,due,reason,node,revision)
            VALUES(?,?,?,?,?,'active','review',?,?,?,?,?,?)",[$sid,$lease['owner'],$this->nodes[$node]['server'],
            $this->subscription($sid)['product'],$lease['ip'],$now,$now,$now,'Identity isolation: '.$reason,$node,$rev]);
        $job=(int)$this->db->lastInsertId();
        $this->jobLog($job,'review','identity-isolate/'.$reason);
        $this->jobNotice($job,true);
    }

    public function identityHolds():array
    {
        $rows=$this->query("SELECT h.service,h.reason,h.revision,l.node,s.acknowledged,s.ack_at,s.error
            FROM cn_identity_hold h JOIN cn_leases l USING(service) JOIN cn_sync s USING(node)");
        $out=[];
        foreach ($rows as $row) {
            $row['confirmed']=$row['acknowledged']>=$row['revision'] && !$row['error']
                && $row['ack_at']>=time()-$this->policy($row['node'])['receiptTTL'];
            $out[$row['service']]=$row;
        }
        return $out;
    }

    public function rebindAddress(string $node,int $job,int $revision,string $old,string $ip,int $admin,string $reason):void
    {
        $this->atomic(function()use($node,$job,$revision,$old,$ip,$admin,$reason){
            $n=$this->nodes[$node]??null;
            if (!$n || !$this->inventoryPath || $admin<1 || !preg_match('/^[^[:cntrl:]]{1,120}$/uD',trim($reason)) ||
                $this->maintenance($node)['paused']===2 || empty($this->deployments[$node]['sessionFence']) ||
                !$this->query('SELECT 1 FROM cn_fence WHERE node=?',[$node]))
                throw new RuntimeException('需要有效清单、会话隔离和变更原因');
            $sync=$this->syncState($node);
            if ($sync['revision']!==$revision || $sync['acknowledged']!==$revision || $sync['error'] ||
                $sync['ack_at']>time() || $sync['ack_at']<time()-$this->policy($node)['receiptTTL'])
                throw new RuntimeException('缺少当前版本的有效撤销回执');
            $record=$this->query("SELECT j.service,j.owner,j.server,j.product,v.vmid FROM cn_jobs j
                JOIN cn_leases l USING(service) JOIN cn_vm v USING(service)
                JOIN cn_identity_hold h USING(service) JOIN cn_subscription sub USING(service)
                WHERE j.id=? AND j.status='review' AND j.action='active' AND j.node=? AND l.node=j.node
                AND j.ip=? AND l.ip=j.ip AND l.owner=j.owner AND l.state='suspended' AND h.reason='ip'
                AND h.approved_job IS NULL AND h.revision<=? AND j.server=v.server AND j.product=sub.product
                AND NOT EXISTS (SELECT 1 FROM cn_jobs newer WHERE newer.service=j.service AND newer.id>j.id)",
                [$job,$node,$old,$revision])[0]??null;
            if (!$record || $old===$ip || !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))
                throw new RuntimeException('任务状态或原地址不符');
            $offset=ip2long($ip)-ip2long(explode('/',$n['subnet'])[0]);
            if ($offset<2 || $offset>254 || $this->cooling($node,$ip) || $this->query('SELECT 1 FROM cn_leases WHERE node=? AND ip=?',[$node,$ip]))
                throw new RuntimeException('新地址越界或已占用');
            $sid=$record['service'];
            $doc=$this->readInventory($this->inventoryPath);
            // Repeated heartbeats must not invalidate a post-isolation inventory.
            $firstAck=$this->query('SELECT min(first_seen) AS stamp FROM cn_observed
                WHERE node=? AND revision=?',[$node,$revision])[0]['stamp']??$sync['ack_at'];
            if (isset($doc['_handoff']) || !empty($doc['issues']) || $doc['generated']<$firstAck)
                throw new RuntimeException('请在节点撤销回执后重新采集完整清单');
            foreach ($doc['services'] as $key=>$entry) {
                if (!is_array($entry)) throw new RuntimeException('清单格式错误');
                if ((string)$key===(string)$sid) continue;
                if ((($entry['node']??null)===$node && in_array($entry['ip']??null,[$ip,$old],true)) ||
                    (($entry['server']??null)===$record['server'] && ($entry['vmid']??null)===$record['vmid']))
                    throw new RuntimeException('其他服务占用地址或虚拟机标识');
            }
            $entry=$doc['services'][$sid]??[];
            foreach (['owner','server','product','vmid'] as $field)
                if (($entry[$field]??null)!==$record[$field]) throw new RuntimeException('虚拟机身份不符');
            if (($entry['node']??null)!==$node || ($entry['ip']??null)!==$ip ||
                $n['server']!==$record['server'] || !in_array($record['product'],$n['products'],true))
                throw new RuntimeException('请核对节点和新地址');
            $this->query('UPDATE cn_leases SET ip=? WHERE service=?',[$ip,$sid]);
            $this->query('DELETE FROM cn_counters WHERE service=?',[$sid]);
            $this->log($this->get($sid)+['old_ip'=>$old,'reason'=>trim($reason),'inventory'=>$doc['_hash']],
                'identity-rebind',"admin/$admin");
            $next=$this->syncState($node)['revision'];
            $this->query("UPDATE cn_identity_hold SET revision=?,reason='rebound' WHERE service=?",[$next,$sid]);
            $this->query("UPDATE cn_jobs SET status='superseded',updated=? WHERE id=?",[time(),$job]);
            $this->jobLog($job,'superseded','identity-rebind');
            $now=time();
            $this->query("INSERT INTO cn_jobs(service,owner,server,product,ip,action,status,created,updated,due,reason,node,revision)
                VALUES(?,?,?,?,?,'active','review',?,?,?,?,?,?)",[$sid,$record['owner'],$record['server'],$record['product'],
                $ip,$now,$now,$now,'Identity rebind',$node,$next]);
            $new=(int)$this->db->lastInsertId();
            $this->jobLog($new,'review',"admin/$admin · $old → $ip");
            $this->jobNotice($new,true);
        });
    }

    private function releaseBinding(array $job,object $service):void
    {
        $sid=$job['service'];
        $hold=$this->query('SELECT * FROM cn_identity_hold WHERE service=?',[$sid])[0]??null;
        if (!$hold) return;
        $node=$this->get($sid)['node'];
        $sync=$this->syncState($node);
        if ($hold['approved_job']!==$job['id'] || !$this->inventoryPath ||
            ($service->domainstatus??null)!=='Active' || $sync['acknowledged']<$hold['revision'] ||
            $sync['error'] || $sync['ack_at']<time()-$this->policy($node)['receiptTTL'])
            throw new RuntimeException('Identity isolation requires review');
        $this->requireBinding($sid);
        $this->query('DELETE FROM cn_identity_hold WHERE service=?',[$sid]);
    }

    private function blocks(array $n): iterable
    {
        for ($slot=0;$slot<$n['slots'];$slot++) {
            $offset=$slot%($n['slotsPerIngress']??$n['slots']);
            $ssh=$n['sshStart']+$offset;
            $first=$n['start']+$offset*$n['size'];
            $last=$first+$n['size']-1;
            foreach ($n['reserved'] as $p)
                if ($p===$ssh || ($p>=$first && $p<=$last)) continue 2;
            yield $slot=>[$ssh,$first,$last];
        }
    }

    public function inventory(): array
    {
        return $this->atomic(function(){
            $stats=[];
            foreach ($this->nodes as $id=>$n) {
                $leases=$this->query('SELECT l.*,v.vmid FROM cn_leases l LEFT JOIN cn_vm v USING(service) WHERE node=? ORDER BY slot',[$id]);
                $capacity=[0,0];
                $next=[];
                $busy=array_fill_keys(array_column($leases,'slot'),true);
                $orders=$this->reservations($id);
                foreach ($orders as $held) $busy[$held['slot']]=true;
                $available=0;
                foreach ($this->blocks($n) as $slot=>[$ssh,$first]) {
                    $available++;
                    if (isset($busy[$slot])) continue;
                    $class=(int)(isset($n['dedicatedProducts']) && ($n['slotEgress'][$slot]??$n['egress'])!==$n['egress']);
                    $capacity[$class]++;
                    $next[$class]??=['ingress'=>$this->inlet($id,$slot),'ssh'=>$ssh,'first'=>$first,'egress'=>$this->outlet($id,$slot)];
                }
                $limit=min($available,$this->policy($id)['salesLimit']);
                $v6=$this->addressPool($id);
                $maintenance=$this->maintenance($id);
                $free=$maintenance['paused']?0:max(0,$limit-count($leases)-count($orders));
                $plans=[];
                $total=0;
                $addresses=$v6['free'];
                foreach ($n['products'] as $pid) {
                    $plan=$this->planFor($id,$pid);
                    $class=(int)in_array($pid,$n['dedicatedProducts']??[],true);
                    $room=$this->planHeadroom($id,$pid,$plan,$addresses,$orders);
                    $qty=min($free,$capacity[$class],$room['limit'],$room['ipv6']??$free);
                    $reasons=[];
                    if ($maintenance['paused']) $reasons[]='节点维护';
                    elseif (!$free) $reasons[]='节点配额已满';
                    if (!$capacity[$class]) $reasons[]=$class?'独立出口不足':'端口组不足';
                    if (!$room['limit']) $reasons[]=$plan['limit']?'套餐配额已满':'已停售';
                    if ($room['ipv6']===0) $reasons[]='IPv6 不足';
                    $candidate=$qty?$next[$class]+['last'=>$next[$class]['first']+$plan['ports']-1]:null;
                    $plans[$pid]=$plan+['available'=>$qty,'next'=>$candidate,'constraints'=>$reasons];
                }
                $addresses=max(0,$addresses-array_sum(array_column($orders,'ipv6')));
                $order=$plans;
                uasort($order,fn($a,$b)=>$a['ipv6']<=>$b['ipv6']);
                foreach ($order as $pid=>$plan) {
                    $class=(int)in_array($pid,$n['dedicatedProducts']??[],true);
                    $qty=min($capacity[$class],$free-$total,$plan['available'],$plan['ipv6']?intdiv($addresses,$plan['ipv6']):$free);
                    $addresses-=$qty*$plan['ipv6'];
                    $capacity[$class]-=$qty;
                    $total+=$qty;
                }
                $free=$total;
                $stats[$id]=['orders'=>$orders,'maintenance'=>$maintenance,'plans'=>$plans,'v6'=>$v6,'leases'=>$leases,'usable'=>$available,'reserved'=>$n['slots']-$available,
                    'free'=>$free,'limit'=>$limit,'sync'=>$this->syncState($id)];
            }
            return $stats;
        });
    }
}
