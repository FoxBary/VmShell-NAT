<?php
declare(strict_types=1);
namespace CloudNAT;

trait Traffic
{
    private function trafficSchema():void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS cn_addon_review(kind TEXT,instance INTEGER,reason TEXT,first_seen INTEGER,last_seen INTEGER,hits INTEGER,PRIMARY KEY(kind,instance));
            CREATE TABLE IF NOT EXISTS cn_upgrade6(instance INTEGER,node TEXT,address TEXT,
            expires INTEGER,revision INTEGER,released INTEGER,PRIMARY KEY(instance,address));
            CREATE TABLE IF NOT EXISTS cn_upgrades(
            instance INTEGER PRIMARY KEY,addon INTEGER,order_id INTEGER,invoice INTEGER,item INTEGER UNIQUE,
            owner INTEGER,service INTEGER,product INTEGER,ports INTEGER,mbps INTEGER,created INTEGER,revoked INTEGER);
            CREATE INDEX IF NOT EXISTS cn_upgrades_service ON cn_upgrades(service,revoked);
            CREATE TABLE IF NOT EXISTS cn_topups(instance INTEGER PRIMARY KEY,addon INTEGER,invoice INTEGER,
            item INTEGER UNIQUE,owner INTEGER,month TEXT,gib INTEGER,service INTEGER,created INTEGER,revoked INTEGER);
            CREATE TABLE IF NOT EXISTS cn_topup_retired(instance INTEGER PRIMARY KEY);
            CREATE INDEX IF NOT EXISTS cn_topup_usage ON cn_topups(month,service,owner,revoked);
            CREATE TABLE IF NOT EXISTS cn_counters(service INTEGER PRIMARY KEY,
            boot TEXT,idx INTEGER,at INTEGER,up INTEGER,down INTEGER);
            CREATE TABLE IF NOT EXISTS cn_usage(service INTEGER,owner INTEGER,month TEXT,
            up INTEGER DEFAULT 0,down INTEGER DEFAULT 0,gaps INTEGER DEFAULT 0,
            PRIMARY KEY(service,owner,month));
            CREATE TABLE IF NOT EXISTS cn_applied_cap(service INTEGER PRIMARY KEY,owner INTEGER,mbps INTEGER);
            CREATE TABLE IF NOT EXISTS cn_throttle(service INTEGER PRIMARY KEY,owner INTEGER,month TEXT,mbps INTEGER);");
    }

    // Called under the controller write lock. Changes and the revision are committed together.
    private function reconcileRates(string $node):void
    {
        $month=gmdate('Y-m');
        $rows=$this->query("SELECT l.service,l.owner,l.node,s.data,u.up,u.down,t.mbps,t.month
            FROM cn_leases l JOIN cn_subscription s USING(service)
            LEFT JOIN cn_usage u ON u.service=l.service AND u.owner=l.owner AND u.month=?
            LEFT JOIN cn_throttle t ON t.service=l.service AND t.owner=l.owner
            WHERE l.node=? AND l.state='active' ORDER BY l.service",[$month,$node]);
        foreach ($rows as $row) {
            $plan=json_decode($row['data'],true,32,JSON_THROW_ON_ERROR);
            $quota=empty($plan['trafficGiB'])?0:($plan['trafficGiB']+$this->extraGiB($row['service'],$row['owner']))*1073741824;
            $cap=($quota && $row['up']+$row['down']>=$quota)?($plan['overageMbps']??0):0;
            $previous=(int)$row['mbps'];
            if ($cap===$previous && (!$cap || $row['month']===$month)) continue;
            $sid=$row['service'];
            if ($cap) $this->query('INSERT OR REPLACE INTO cn_throttle VALUES(?,?,?,?)',[$sid,$row['owner'],$month,$cap]);
            else $this->query('DELETE FROM cn_throttle WHERE service=?',[$sid]);
            $this->log(['service'=>$sid,'owner'=>$row['owner'],'node'=>$node,'month'=>$month,
                'before'=>$previous,'after'=>$cap],$cap?'traffic-limit':'traffic-restore','meter');
        }
    }

    private function confirmRates(string $node,int $rev):void
    {
        $rows=$this->query("SELECT l.service,l.owner,t.mbps AS target,a.mbps AS applied
            FROM cn_leases l LEFT JOIN cn_throttle t USING(service,owner)
            LEFT JOIN cn_applied_cap a USING(service,owner)
            WHERE l.node=? AND l.state='active' AND COALESCE(t.mbps,0)<>COALESCE(a.mbps,0)",[$node]);
        foreach ($rows as $r) {
            $sid=$r['service'];
            $owner=$r['owner'];
            $cap=(int)$r['target'];
            if ($cap) $this->query('INSERT OR REPLACE INTO cn_applied_cap VALUES(?,?,?)',[$sid,$owner,$cap]);
            else $this->query('DELETE FROM cn_applied_cap WHERE service=?',[$sid]);
            $this->notice("rate/$node/$sid/$rev",$cap?'limited':'restored-rate',
                ['service'=>$sid,'revision'=>$rev,'cap'=>$cap,'detail'=>$cap?$cap.' Mbps':'Plan'],
                $owner,$sid);
        }
    }

    private function currentRateNotice(array $item):bool
    {
        $target=$this->overageRate($item['service'],$item['owner']);
        $applied=$this->query('SELECT mbps FROM cn_applied_cap WHERE service=? AND owner=?',
            [$item['service'],$item['owner']])[0]['mbps']??0;
        return $target===$applied && $target===(json_decode($item['details'],true)['cap']??null);
    }

    public function overageRate(int $service,int $owner):int
    {
        return (int)($this->query('SELECT mbps FROM cn_throttle WHERE service=? AND owner=?',[$service,$owner])[0]['mbps']??0);
    }

    private function recordTraffic(string $node,array $metrics):void
    {
        $at=$metrics['sample_ms']??null;
        $boot=$metrics['boot']??null;
        $rows=$metrics['guests']??null;
        if (!is_int($at) || abs(time()*1000-$at)>60000 || !is_string($boot) ||
            !preg_match('/^[a-f0-9-]{36}$/D',$boot) || !is_array($rows) || !array_is_list($rows) || count($rows)>253) return;
        $seen=[];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['vmid']??null) || !is_string($row['ip']??null)) return;
            foreach (['index','up','down'] as $k) if (!is_int($row[$k]??null) || $row[$k]<0) return;
            if (!$row['index'] || isset($seen[$row['index']]) || isset($seen[$row['vmid']])) return;
            $seen[$row['index']]=$seen[$row['vmid']]=true;
        }
        $month=gmdate('Y-m',intdiv($at,1000));
        $ttl=$this->policy($node)['receiptTTL']*1000;
        foreach ($rows as $row) {
            $lease=$this->query("SELECT l.service,l.owner FROM cn_leases l JOIN cn_vm v USING(service)
                WHERE l.node=? AND l.ip=? AND l.state='active' AND v.vmid=? AND v.server=?",
                [$node,$row['ip'],$row['vmid'],$this->nodes[$node]['server']])[0]??null;
            if (!$lease) continue;
            $id=$lease['service'];
            $owner=$lease['owner'];
            $prev=$this->query('SELECT * FROM cn_counters WHERE service=?',[$id])[0]??null;
            if ($prev && $prev['at']>=$at) continue;
            $this->query('INSERT OR REPLACE INTO cn_counters VALUES(?,?,?,?,?,?)',
                [$id,$boot,$row['index'],$at,$row['up'],$row['down']]);
            $this->query('INSERT OR IGNORE INTO cn_usage(service,owner,month) VALUES(?,?,?)',[$id,$owner,$month]);
            if (!$prev) continue;
            $up=$row['up']-$prev['up'];
            $down=$row['down']-$prev['down'];
            if ($prev['boot']!==$boot || $prev['idx']!==$row['index'] || $at-$prev['at']>$ttl ||
                gmdate('Y-m',intdiv($prev['at'],1000))!==$month || $up<0 || $down<0 ||
                max($up,$down)>1000000000*($at-$prev['at'])) {
                $this->query('UPDATE cn_usage SET gaps=gaps+1 WHERE service=? AND owner=? AND month=?',[$id,$owner,$month]);
                continue;
            }
            $this->query('UPDATE cn_usage SET up=up+?, down=down+? WHERE service=? AND owner=? AND month=?',
                [$up,$down,$id,$owner,$month]);
            $usage=$this->usage($id,$owner);
            if (!$usage || !$usage['limit']) continue;
            foreach ([100,80] as $threshold) {
                if (($usage['up']+$usage['down'])/$usage['limit']*100<$threshold) continue;
                $this->notice("usage/$month/$id/$owner/$threshold",$threshold===100?'exhausted':'traffic',
                    ['service'=>$id,'period'=>$month,'detail'=>$threshold.'%'],$owner,$id);
                break;
            }
        }
    }

    public function usage(int $service,int $owner):?array
    {
        $month=gmdate('Y-m');
        $row=$this->query("SELECT u.*,c.at FROM cn_usage u JOIN cn_leases l USING(service,owner)
            LEFT JOIN cn_counters c USING(service) WHERE u.service=? AND u.owner=? AND u.month=? AND l.state!='retired'",
            [$service,$owner,$month])[0]??null;
        if (!$row) return null;
        $base=$this->subscription($service)['trafficGiB']??0;
        $row['extraGiB']=$this->extraGiB($service,$owner);
        $row['limit']=$base?($base+$row['extraGiB'])*1073741824:0;
        return $row;
    }
}
