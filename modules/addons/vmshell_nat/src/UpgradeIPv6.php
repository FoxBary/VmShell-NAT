<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait UpgradeIPv6
{
    private function checkRoutedAddress(string $node,string $ip):void
    {
        $route=$this->deployments[$node]['routed6']??'';
        if (!$route) return;
        $ranges=self::riskRanges($route,1);
        if ($ranges!==[$route] || !str_contains($route,':') || (int)explode('/',$route)[1]<32 ||
            explode('/',$route)[0]===$ip || !self::containsAddress($ranges,$ip))
            throw new RuntimeException('IPv6 地址不属于节点路由前缀或为网络地址');
    }

    private function applyAddressUpgrade(array $lease,int $instance,int $count,bool $refund):array
    {
        $sid=$lease['service'];
        $node=$lease['node'];
        $granted=array_column($this->query('SELECT address FROM cn_upgrade6 WHERE instance=? ORDER BY address',[$instance]),'address');
        if (($refund || !$count) && !$granted) return [];
        if (empty($this->deployments[$node]['routed6']) || empty($this->deployments[$node]['sessionFence']) ||
            !$this->query('SELECT 1 FROM cn_fence WHERE node=?',[$node]))
            throw new RuntimeException('IPv6 add-ons require routed6 and session fence');
        $current=$this->addresses($sid,$lease['owner']);
        if ($refund) {
            if (array_diff($granted,$current)) throw new RuntimeException('IPv6 ownership mismatch');
            $rev=$this->syncState($node)['revision']+1;
            $expires=time()+3600*$this->policy($node)['quarantineHours'];
            foreach ($granted as $ip) {
                $this->query('UPDATE cn_v6 SET service=0 WHERE service=? AND node=? AND address=?',[$sid,$node,$ip]);
                $this->query('UPDATE cn_upgrade6 SET expires=?,revision=? WHERE instance=? AND address=?',[$expires,$rev,$instance,$ip]);
            }
            return $granted;
        }
        $reserved=array_sum(array_column($this->reservations($node),'ipv6'));
        if (count($current)+$count>16 || $this->addressPool($node)['free']-$reserved<$count)
            throw new RuntimeException('Insufficient unreserved IPv6 addresses');
        $this->reserveIPv6($node,$sid,$count);
        $added=array_values(array_diff($this->addresses($sid,$lease['owner']),$current));
        if (count($added)!==$count) throw new RuntimeException('IPv6 allocation mismatch');
        foreach ($added as $ip)
            $this->query('INSERT INTO cn_upgrade6(instance,node,address) VALUES(?,?,?)',[$instance,$node,$ip]);
        return $added;
    }

    public function quarantinedUpgrades():array
    {
        return $this->query('SELECT u.service,g.instance,g.node,g.address,g.expires,g.revision
            FROM cn_upgrade6 g JOIN cn_upgrades u USING(instance)
            WHERE g.expires IS NOT NULL AND g.released IS NULL ORDER BY g.expires,g.address');
    }

    public function releaseUpgradeAddress(int $instance,string $node,string $ip,int $revision,string $evidence):void
    {
        $this->atomic(function()use($instance,$node,$ip,$revision,$evidence){
            $row=$this->query('SELECT u.service,g.expires FROM cn_upgrade6 g JOIN cn_upgrades u USING(instance)
                JOIN cn_v6 v USING(node,address) WHERE g.instance=? AND g.node=? AND g.address=? AND g.revision=?
                AND g.released IS NULL AND u.revoked IS NOT NULL AND v.service=0',[$instance,$node,$ip,$revision])[0]??null;
            if (!$row || $row['expires']>time() || $revision<1 || !preg_match('/^[a-zA-Z0-9_.-]{4,80}$/D',$evidence))
                throw new RuntimeException('Verify IPv6 quarantine and cleanup ticket');
            $s=$this->syncState($node);
            if ($s['revision']<$revision || $s['acknowledged']!==$s['revision'] || $s['error'] ||
                $s['ack_at']>time() || $s['ack_at']<time()-$this->policy($node)['receiptTTL'] ||
                empty($this->deployments[$node]['routed6']) || empty($this->deployments[$node]['sessionFence']) ||
                !$this->query('SELECT 1 FROM cn_fence WHERE node=?',[$node]))
                throw new RuntimeException('Fresh withdrawal receipt required');
            $this->query('UPDATE cn_v6 SET service=NULL WHERE address=? AND node=? AND service=0',[$ip,$node]);
            $this->query('UPDATE cn_upgrade6 SET released=? WHERE instance=? AND address=?',[time(),$instance,$ip]);
            $this->query("INSERT INTO cn_events(at,service,action,actor,snapshot) VALUES(?,?,'upgrade6-release','local-cli',?)",
                [time(),$row['service'],json_encode(compact('node','instance','ip','revision','evidence'),JSON_THROW_ON_ERROR)]);
        });
    }
}
