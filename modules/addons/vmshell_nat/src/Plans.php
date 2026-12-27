<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Plans
{
    public function planFor(string $node,int $product):array
    {
        $n=$this->nodes[$node]??null;
        if (!$n || !in_array($product,$n['products'],true)) throw new RuntimeException('产品未关联节点');
        $stored=$this->query('SELECT data FROM cn_plans WHERE node=? AND product=?',[$node,$product]);
        if ($stored) {
            $plan=json_decode($stored[0]['data'],true,32,JSON_THROW_ON_ERROR);
            if ($plan['ports']>$n['size']) throw new RuntimeException('套餐超过节点端口组大小');
            return $plan+['overageMbps'=>0,'mbps'=>0,'trafficGiB'=>0];
        }
        return ['overageMbps'=>0,'mbps'=>0,'trafficGiB'=>0,'name'=>"WHMCS #$product",'ports'=>$n['size'],'maps'=>$this->policy($node)['maxMaps'],
            'ipv6'=>$this->addressPool($node)['quota'],'limit'=>$n['slots']];
    }

    public function savePlan(string $node,int $product,int $rev,array $input,int $admin):void
    {
        $this->atomic(function() use($node,$product,$rev,$input,$admin){
            $this->checkReservations($node);
            if ($admin<1 || $this->syncState($node)['revision']!==$rev) throw new RuntimeException('请刷新后重试');
            $before=$this->planFor($node,$product);
            $name=trim($input['name']??'');
            if ($name==='' || strlen($name)>100 || preg_match('/[\x00-\x1f]/',$name)) throw new RuntimeException('套餐名称无效');
            $after=['name'=>$name];
            $input['overageMbps']??=$before['overageMbps'];
            $input['mbps']??=$before['mbps'];
            $input['trafficGiB']??=$before['trafficGiB'];
            $n=$this->nodes[$node];
            foreach (['overageMbps'=>10000,'mbps'=>10000,'trafficGiB'=>1000000,'ports'=>$n['size'],'maps'=>$this->policy($node)['maxMaps'],'ipv6'=>16,'limit'=>$n['slots']] as $key=>$max) {
                $value=filter_var($input[$key]??null,FILTER_VALIDATE_INT);
                if ($value===false || $value<($key==='ports'?1:0) || $value>$max) throw new RuntimeException("套餐参数越界 $key");
                $after[$key]=$value;
            }
            if ($after['overageMbps'] && (!$after['trafficGiB'] ||
                ($after['mbps'] && $after['overageMbps']>=$after['mbps'])))
                throw new RuntimeException('超额限速须配置月流量，且低于原套餐带宽');
            $this->query('INSERT OR REPLACE INTO cn_plans VALUES(?,?,?)',[$node,$product,json_encode($after,JSON_THROW_ON_ERROR)]);
            $this->log(compact('node','product','before','after')+['service'=>0],'plan',"admin/$admin");
        });
    }

    public function resetPlan(string $node,int $product,int $rev,int $admin):void
    {
        $this->atomic(function() use($node,$product,$rev,$admin){
            $this->checkReservations($node);
            if ($admin<1 || $this->syncState($node)['revision']!==$rev) throw new RuntimeException('请刷新后重试');
            $before=$this->planFor($node,$product);
            $this->query('DELETE FROM cn_plans WHERE node=? AND product=?',[$node,$product]);
            $after=$this->planFor($node,$product);
            $this->log(compact('node','product','before','after')+['service'=>0],'plan-reset',"admin/$admin");
        });
    }

    public function subscription(int $service):?array
    {
        $row=$this->query('SELECT product,data FROM cn_subscription WHERE service=?',[$service])[0]??null;
        if (!$row) return null;
        $plan=['product'=>$row['product']]+json_decode($row['data'],true,32,JSON_THROW_ON_ERROR);
        $extra=$this->query('SELECT sum(ports) AS ports,sum(mbps) AS mbps,
            coalesce(sum((SELECT count(*) FROM cn_upgrade6 g WHERE g.instance=cn_upgrades.instance)),0) AS ipv6 FROM cn_upgrades WHERE service=? AND revoked IS NULL',[$service])[0];
        if ($extra['ports'] || $extra['mbps'] || $extra['ipv6']) {
            $plan['ipv6']+=$extra['ipv6'];
            $plan['ports']+=$extra['ports'];
            $plan['mbps']=($plan['mbps']??0)+$extra['mbps'];
            $plan['upgrades']=$extra;
        }
        return $plan;
    }

    public function allowance(int $service,string $node):int
    {
        $policy=$this->policy($node);
        return $policy['custom']?min($policy['maxMaps'],$this->subscription($service)['maps']??64):0;
    }

    private static function acceptsSlot(array $n,int $product,int $slot):bool
    {
        if (!isset($n['dedicatedProducts'])) return true;
        $dedicated=($n['slotEgress'][$slot]??$n['egress'])!==$n['egress'];
        return $dedicated===in_array($product,$n['dedicatedProducts'],true);
    }

    private function remaining(string $node,int $product,array $plan,int $groups,int $addresses):int
    {
        $headroom=$this->planHeadroom($node,$product,$plan,$addresses,$this->reservations($node));
        return max(0,min($groups,$headroom['limit'],$headroom['ipv6']??$groups));
    }

    private function planHeadroom(string $node,int $product,array $plan,int $addresses,array $orders):array
    {
        $used=$this->query('SELECT count(*) AS qty FROM cn_leases l LEFT JOIN cn_subscription s USING(service)
            WHERE l.node=? AND (s.product=? OR s.product IS NULL)',[$node,$product])[0]['qty'];
        foreach ($orders as $held) {
            if ($held['product']===$product) $used++;
            $addresses-=$held['ipv6'];
        }
        return ['limit'=>max(0,$plan['limit']-$used),'ipv6'=>$plan['ipv6']?intdiv(max(0,$addresses),$plan['ipv6']):null];
    }

    // Called within the job savepoint only. Never move a service between nodes here.
    private function resizeLease(array $j, string $ip): array
    {
        $sid=$j['service'];
        $lease=$this->get($sid);
        $old=$this->subscription($sid);
        $target=$j['product'];
        if ($this->hasUpgrades($sid)) throw new RuntimeException('Review paid upgrades before resize');
        if (!$lease || !$old || $lease['state']!=='active' || $lease['ip']!==$ip)
            throw new RuntimeException('Lease identity changed');
        $node=$lease['node'];
        if (!self::acceptsSlot($this->nodes[$node],$target,$lease['slot']))
            throw new RuntimeException('Changing outlet class requires migration');
        $placement=$this->placement($j['server'],$target,$sid,$j['owner'],$ip);
        if (!$placement || $placement[0]!==$node) throw new RuntimeException('Product requires node migration');
        $bound=$this->query('SELECT server,vmid FROM cn_vm WHERE service=?',[$sid])[0]??null;
        if (($bound['vmid']??null)!==$placement[1] || ($bound && $bound['server']!==$j['server']))
            throw new RuntimeException('VM identity conflict');
        if ($old['product']===$target) return $lease;
        $plan=$this->planFor($node,$target);
        $last=$lease['first']+$plan['ports']-1;
        $maps=json_decode($lease['overrides'],true,32,JSON_THROW_ON_ERROR);
        if (count($maps)>$plan['maps']) throw new RuntimeException('Existing mappings exceed target quota');
        foreach (array_keys($maps) as $key) {
            if ((int)explode('/',$key)[1]>$last) throw new RuntimeException('Existing mapping outside target block');
        }
        if ($last<$lease['last'] && !$this->query('SELECT 1 FROM cn_fence WHERE node=?',[$node]))
            throw new RuntimeException('Port reduction requires session fence');
        $extra=$plan['ipv6']-count($this->addresses($sid,$j['owner']));
        if ($extra<0) throw new RuntimeException('IPv6 release requires review');
        if (!$this->remaining($node,$target,['ipv6'=>$extra]+$plan,1,$this->addressPool($node)['free']))
            throw new RuntimeException('Target plan capacity exhausted');
        $this->reserveIPv6($node,$sid,$extra);
        if ($old['product']!==$target) $this->endIngressCheck($node,$sid,'product changed');
        $this->query('UPDATE cn_subscription SET product=?,data=? WHERE service=?',
            [$target,json_encode($plan,JSON_THROW_ON_ERROR),$sid]);
        $this->query('UPDATE cn_leases SET last=? WHERE service=?',[$last,$sid]);
        return $this->log($this->get($sid)+['before'=>$old,'after'=>['product'=>$target]+$plan],'resize','whmcs');
    }
}
