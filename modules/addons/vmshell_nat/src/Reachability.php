<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Reachability
{
    private function endIngressCheck(string $node,int $service,string $why):void
    {
        $this->query('DELETE FROM cn_ingress_check WHERE service=?',[$service]);
        $this->query('DELETE FROM cn_ingress_due WHERE service=?',[$service]);
        $open=$this->query('SELECT id FROM cn_alerts WHERE node=? AND kind=? AND closed IS NULL',
            [$node,'ingress/'.$service]);
        foreach ($open as $row) {
            $this->query("UPDATE cn_alerts SET closed=?,detail=detail || ? WHERE id=?",
                [time(),' / monitoring stopped: '.$why,$row['id']]);
            $this->query("UPDATE cn_notices SET state='superseded' WHERE event=? AND state='pending'",
                ['alert/'.$row['id']]);
        }
    }

    // Only products explicitly selected by the operator; no user-supplied targets.
    public function inspectIngress(string $node,string $ingress,string $source,array $products,int $limit,callable $check):array
    {
        $n=$this->nodes[$node]??null;
        if (!$n || $n['ingress']!==$ingress || !filter_var($source,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
            || !$products || !array_is_list($products) || $limit<1 || $limit>50)
            throw new RuntimeException('Invalid ingress schedule');
        foreach ($products as $id)
            if (!is_int($id) || !in_array($id,$n['products'],true)) throw new RuntimeException('Unapproved product');
        $result=[];
        $start=hrtime(true);
        for ($i=0;$i<$limit && hrtime(true)-$start<45000000000;$i++) {
            $row=$this->atomic(function()use($node,$products){
                $rows=$this->query("SELECT l.service,l.owner,l.slot,s.product FROM cn_leases l
                    JOIN cn_subscription s USING(service) LEFT JOIN cn_ingress_due d USING(service)
                    WHERE l.node=? AND l.state='active' AND (d.attempt IS NULL OR d.attempt<=?)
                    ORDER BY coalesce(d.attempt,0),l.service",[$node,time()-300]);
                foreach ($rows as $r) {
                    if (!in_array($r['product'],$products,true)) continue;
                    $this->query("INSERT OR REPLACE INTO cn_ingress_due VALUES(?,?,'checking')",[$r['service'],time()]);
                    return $r;
                }
                return null;
            });
            if (!$row) break;
            $sid=$row['service'];
            try {
                $status=$this->checkIngress($sid,$row['owner'],$node,$this->inlet($node,$row['slot']),$source,$check,$row['product'])['status'];
            } catch (RuntimeException $e) {
                $status='error';
            }
            $this->atomic(function()use($sid,$status,$node){
                if ($status==='restricted' && $this->query("SELECT 1 FROM cn_ingress_due WHERE service=? AND status='checking'",[$sid])) {
                    $this->endIngressCheck($node,$sid,'source restricted');
                    $this->query("INSERT OR IGNORE INTO cn_ingress_due VALUES(?,?,'restricted')",[$sid,time()]);
                }
                $this->query("UPDATE cn_ingress_due SET status=? WHERE service=? AND status='checking'",[$status,$sid]);
            });
            $result[$sid]=$status;
        }
        return $result;
    }

    private function probeTarget(int $service,int $owner,string $node,string $ingress,string $source):array
    {
        $lease=$this->get($service);
        if (!$lease || $lease['owner']!==$owner || $lease['node']!==$node ||
            $this->inlet($node,$lease['slot'])!==$ingress ||
            !filter_var($source,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))
            throw new RuntimeException('Probe identity mismatch');
        if ($lease['state']!=='active') return ['status'=>'inactive'];
        $sync=$this->syncState($node);
        if ($sync['error'] || $sync['revision']!==$sync['acknowledged'] ||
            $sync['ack_at']>time() || $sync['ack_at']<time()-$this->policy($node)['receiptTTL'])
            return ['status'=>'pending'];
        $acl=$this->sources($service,$owner);
        $deny=self::combinedRules($this->guard($node)['deny'],$this->riskStatus($node)['entries']??[]);
        if (($acl && !self::containsAddress($acl,$source)) || self::containsAddress($deny,$source))
            return ['status'=>'restricted'];
        return ['status'=>'ready','revision'=>$sync['revision'],'port'=>$lease['ssh'],'guest'=>$lease['ip']];
    }

    public function checkIngress(int $service,int $owner,string $node,string $ingress,string $source,callable $check,?int $product=null):array
    {
        $read=fn()=>$product!==null && ($this->subscription($service)['product']??null)!==$product
            ? ['status'=>'stale'] : $this->probeTarget($service,$owner,$node,$ingress,$source);
        $target=$this->atomic($read);
        if ($target['status']!=='ready') return $target;
        $start=hrtime(true);
        $ok=$check($ingress,$target['port'])===true;
        $ms=(int)((hrtime(true)-$start)/1000000);
        return $this->atomic(function()use($read,$target,$service,$owner,$node,$source,$ok,$ms){
            if ($read()!==$target) return ['status'=>'stale'];
            $prev=$this->query('SELECT * FROM cn_ingress_check WHERE service=?',[$service])[0]??null;
            $fresh=$prev && $prev['owner']===$owner && $prev['source']===$source &&
                $prev['node']===$node && $prev['port']===$target['port'] &&
                $prev['guest']===$target['guest'] && $prev['checked']>=time()-900;
            $count=$ok?0:($fresh?$prev['failures']+1:1);
            $this->query('INSERT OR REPLACE INTO cn_ingress_check VALUES(?,?,?,?,?,?,?,?,?,?)',
                [$service,$owner,$node,$source,$target['port'],$target['guest'],$target['revision'],time(),$ms,$count]);
            if ($ok || $count>=2) $this->condition($node,'ingress/'.$service,!$ok,
                "#$service TCP ".$target['port'].($ok?' SSH banner OK':' SSH banner unavailable'));
            return ['status'=>$ok?'banner-ok':'unavailable','ms'=>$ms,'failures'=>$count];
        });
    }

    public function ingressChecks(string $node):array
    {
        return $this->query("SELECT c.* FROM cn_ingress_check c JOIN cn_leases l USING(service,owner,node)
            WHERE c.node=? AND l.state='active' AND c.port=l.ssh AND c.guest=l.ip ORDER BY checked DESC",[$node]);
    }
}
