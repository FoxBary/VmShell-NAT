<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait IPv6
{
    public function addressPool(string $node):array
    {
        $quota=(int)($this->query('SELECT quota FROM cn_v6_policy WHERE node=?',[$node])[0]['quota']??0);
        $rows=$this->query('SELECT address,service FROM cn_v6 WHERE node=? ORDER BY address',[$node]);
        $free=count(array_filter($rows,fn($r)=>$r['service']===null));
        return compact('quota','rows','free');
    }

    public function addresses(int $service,int $owner):array
    {
        return array_column($this->query("SELECT address FROM cn_v6 JOIN cn_leases USING(service,node)
            WHERE service=? AND owner=? AND state!='retired' ORDER BY address",[$service,$owner]),'address');
    }

    public function configureIPv6(string $node,int $rev,int $quota,string $list,int $admin):void
    {
        if ($quota<0 || $quota>16 || $admin<1 || strlen($list)>190000)
            throw new RuntimeException('IPv6 参数超出范围');
        $new=[];
        foreach (preg_split('/[\s,]+/',trim($list),-1,PREG_SPLIT_NO_EMPTY) as $input) {
            if (!filter_var($input,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6))
                throw new RuntimeException('请填写单个 IPv6 地址，每行一个');
            $raw=inet_pton($input);
            $ip=inet_ntop($raw);
            if ((ord($raw[0])&224)!==32 || isset($new[$ip]) || count($new)>=4096)
                throw new RuntimeException('仅支持 2000::/3 的不重复地址，最多 4096 个');
            $this->checkRoutedAddress($node,$ip);
            $new[$ip]=true;
        }
        if (count($new)<$quota) throw new RuntimeException('地址数量不足一组');
        $this->atomic(function() use($node,$rev,$quota,$new,$admin){
            $this->checkReservations($node);
            if ($rev!==$this->syncState($node)['revision']) throw new RuntimeException('请刷新后重试');
            $old=$this->addressPool($node);
            if ($old['quota']!==$quota && $this->query('SELECT 1 FROM cn_leases WHERE node=? LIMIT 1',[$node]))
                throw new RuntimeException('存在租约，禁止修改每户 IPv6 数量');
            $previous=array_column($old['rows'],'address');
            $added=array_diff(array_keys($new),$previous);
            $removed=array_diff($previous,array_keys($new));
            if (!$added && !$removed && $quota===$old['quota']) return;
            foreach ($old['rows'] as $r) {
                if (isset($new[$r['address']])) continue;
                if ($r['service']!==null) throw new RuntimeException('无法移除已分配或隔离中的地址');
                $this->query('DELETE FROM cn_v6 WHERE address=? AND node=?',[$r['address'],$node]);
            }
            foreach ($added as $ip) {
                if ($this->query('SELECT node FROM cn_v6 WHERE address=?',[$ip]))
                    throw new RuntimeException('地址已属于其他节点');
                $this->query('INSERT INTO cn_v6(address,node) VALUES(?,?)',[$ip,$node]);
            }
            $this->query('INSERT OR REPLACE INTO cn_v6_policy(node,quota) VALUES(?,?)',[$node,$quota]);
            $this->log(['node'=>$node,'service'=>0,'quota'=>$quota,'before'=>$old['quota'],
                'added'=>array_values($added),'removed'=>array_values($removed)],'ipv6-pool',"admin/$admin");
        });
    }

    private function reserveIPv6(string $node,int $service,int $quota):void
    {
        if (!$quota) return;
        $rows=$this->query('SELECT address FROM cn_v6 WHERE node=? AND service IS NULL ORDER BY address LIMIT ?',[$node,$quota]);
        if (count($rows)!==$quota) throw new RuntimeException('IPv6 地址不足，开通已回滚');
        foreach ($rows as $r) $this->checkRoutedAddress($node,$r['address']);
        foreach ($rows as $r)
            $this->query('UPDATE cn_v6 SET service=? WHERE address=?',[$service,$r['address']]);
    }
}
