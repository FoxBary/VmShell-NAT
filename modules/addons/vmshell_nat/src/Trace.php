<?php
declare(strict_types=1);
namespace CloudNAT;

trait Trace
{
    private function traceSchema():void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS cn_outbound(
            node TEXT,at INTEGER,revision INTEGER,service INTEGER,owner INTEGER,ip TEXT,epoch INTEGER,
            egress TEXT,port INTEGER,proto TEXT,peer TEXT,dest INTEGER,source INTEGER,
            PRIMARY KEY(node,at,epoch,proto,port,peer,dest,source));
            CREATE INDEX IF NOT EXISTS cn_flow_search ON cn_outbound(egress,port,proto,at);
            CREATE INDEX IF NOT EXISTS cn_flow_expiry ON cn_outbound(at);
            CREATE TABLE IF NOT EXISTS cn_observed(
            id INTEGER PRIMARY KEY,node TEXT NOT NULL,revision INTEGER NOT NULL,digest TEXT NOT NULL,
            ingress TEXT NOT NULL,first_seen INTEGER NOT NULL,last_seen INTEGER NOT NULL,
            valid_until INTEGER NOT NULL,protocol TEXT NOT NULL,guest_ssh INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS cn_observed_node ON cn_observed(node,id);
            CREATE INDEX IF NOT EXISTS cn_observed_time ON cn_observed(ingress,valid_until,first_seen);
            CREATE TABLE IF NOT EXISTS cn_observed_inlets(
            observation INTEGER NOT NULL,ingress TEXT NOT NULL,PRIMARY KEY(observation,ingress));
            CREATE INDEX IF NOT EXISTS cn_inlet_lookup ON cn_observed_inlets(ingress,observation);
            CREATE TABLE IF NOT EXISTS cn_observed_secondary(
            observation INTEGER NOT NULL,service INTEGER NOT NULL,ingress TEXT NOT NULL,PRIMARY KEY(observation,service));
            CREATE TABLE IF NOT EXISTS cn_observed_ports(
            observation INTEGER NOT NULL,service INTEGER NOT NULL,owner INTEGER NOT NULL,vmid TEXT,
            ip TEXT NOT NULL,ssh INTEGER NOT NULL,first INTEGER NOT NULL,last INTEGER NOT NULL,
            overrides TEXT NOT NULL,PRIMARY KEY(observation,service));");
    }

    // Receipt time is the controller's observation, never evidence of a connection.
    private function observePorts(string $node,int $rev,string $digest):void
    {
        $at=time();
        $policy=$this->policy($node);
        $until=$at+$policy['receiptTTL'];
        $prev=$this->query('SELECT * FROM cn_observed WHERE node=? ORDER BY id DESC LIMIT 1',[$node])[0]??null;
        if ($prev && $prev['valid_until']>=$at && $prev['last_seen']<=$at) {
            if ($prev['revision']===$rev && $prev['digest']===$digest) {
                $this->query('UPDATE cn_observed SET last_seen=?,valid_until=? WHERE id=?',[$at,$until,$prev['id']]);
                return;
            }
            // Keep both candidates at the boundary, since the clock has second resolution.
            $this->query('UPDATE cn_observed SET valid_until=? WHERE id=?',[$at,$prev['id']]);
        }
        $this->query('INSERT INTO cn_observed(node,revision,digest,ingress,first_seen,last_seen,valid_until,protocol,guest_ssh)
            VALUES(?,?,?,?,?,?,?,?,?)',[$node,$rev,$digest,$this->nodes[$node]['ingress'],$at,$at,$until,$policy['protocol'],$policy['guestSSH']]);
        $observation=(int)$this->db->lastInsertId();
        $n=$this->nodes[$node];
        foreach ($n['extraIngress']??[] as $index=>$addr) {
            $start=($index+1)*$n['slotsPerIngress'];
            $this->query('INSERT INTO cn_observed_inlets VALUES(?,?)',[$observation,$addr]);
            $this->query("INSERT INTO cn_observed_secondary SELECT ?,service,? FROM cn_leases
                WHERE node=? AND state='active' AND slot>=? AND slot<?",[$observation,$addr,$node,$start,$start+$n['slotsPerIngress']]);
        }
        $this->query("INSERT INTO cn_observed_ports(observation,service,owner,vmid,ip,ssh,first,last,overrides)
            SELECT ?,l.service,l.owner,v.vmid,l.ip,l.ssh,l.first,l.last,l.overrides
            FROM cn_leases l LEFT JOIN cn_vm v USING(service) WHERE l.node=? AND l.state='active'",
            [$observation,$node]);
    }

    public function traceInbound(string $ip,int $port,string $protocol,int $at):array
    {
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) || !in_array($protocol,['tcp','udp'],true)
            || $port<1 || $port>65535 || $at<1 || $at>time()) throw new \RuntimeException('请核对入口 IPv4、端口、协议和 UTC 时间');
        $rows=$this->query('SELECT o.id,o.node,o.revision,o.first_seen,o.last_seen,o.guest_ssh,o.protocol,
            p.service,p.owner,p.vmid,p.ip,p.ssh,p.first,p.last,p.overrides
            FROM cn_observed o LEFT JOIN cn_observed_ports p ON p.observation=o.id AND (p.ssh=? OR p.first<=? AND p.last>=?)
            AND coalesce((SELECT ingress FROM cn_observed_secondary WHERE observation=o.id AND service=p.service),o.ingress)=?
            WHERE (o.ingress=? OR o.id IN (SELECT observation FROM cn_observed_inlets WHERE ingress=?)) AND o.first_seen<=? AND o.valid_until>=? ORDER BY o.id DESC',
            [$port,$port,$port,$ip,$ip,$ip,$at,$at]);
        $hits=[];
        foreach ($rows as $r) {
            if (!$r['service']) continue;
            if ($r['ssh']===$port) {
                if ($protocol!=='tcp') continue;
                $r['destination']=$r['guest_ssh'];
            } else {
                if ($r['protocol']!=='both' && $r['protocol']!==$protocol) continue;
                $r['destination']=json_decode($r['overrides'],true,32,JSON_THROW_ON_ERROR)["$protocol/$port"]??$port;
            }
            if ($r['destination']==='off') continue;
            unset($r['overrides']);
            $hits[]=$r;
        }
        return ['observations'=>count($rows),'matches'=>$hits];
    }

    private function activationEpoch(int $service):int
    {
        return (int)$this->query("SELECT MAX(id) AS epoch FROM cn_events WHERE service=? AND action IN ('allocate','active','fence-reset','resize','upgrade-refund')",[$service])[0]['epoch'];
    }

    private function observeFlows(string $node,int $revision,array $m):void
    {
        $this->query('DELETE FROM cn_outbound WHERE at<?',[time()-604800]);
        $profile=$this->deployment($node);
        $rows=$m['flows']??null;
        if (($profile['flowSamples']??false)!==true || ($profile['sessionFence']??false)!==true ||
            !in_array($m['flow_status']??null,['sampled','partial'],true) ||
            !is_int($m['flow_at']??null) || abs($m['flow_at']-time())>60 ||
            !is_array($rows) || !array_is_list($rows) || count($rows)>96) return;
        $leases=[];
        foreach ($rows as $r) {
            if (!is_array($r) || !array_is_list($r) || count($r)!==(!empty($this->nodes[$node]['allowFallback'])?8:7)) continue;
            [$proto,$ip,$epoch,$peer,$source,$dest,$port]=$r;
            if (!in_array($proto,['tcp','udp'],true) || !is_string($ip) || !is_string($peer) ||
                !filter_var($peer,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) || !is_int($epoch) || $epoch<=0) continue;
            foreach ([$source,$dest,$port] as $v) if (!is_int($v) || $v<1 || $v>65535) continue 2;
            if (!isset($leases[$ip])) {
                $lease=$this->query("SELECT service,owner,slot FROM cn_leases WHERE node=? AND ip=? AND state='active'",[$node,$ip])[0]??null;
                if (!$lease) continue;
                $leases[$ip]=$lease+['epoch'=>$this->activationEpoch($lease['service'])];
            }
            $lease=$leases[$ip];
            if ($epoch!==$lease['epoch']) continue;
            $n=$this->nodes[$node];
            $primary=$n['slotEgress'][$lease['slot']]??$n['egress'];
            $actual=$primary;
            if (!empty($n['allowFallback'])) {
                $actual=$r[7];
                if ($actual!==$primary && $actual!==$n['egress']) continue;
            }
            $this->query('INSERT OR IGNORE INTO cn_outbound VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$node,$m['flow_at'],$revision,$lease['service'],$lease['owner'],$ip,$epoch,
                $actual,$port,$proto,$peer,$dest,$source]);
        }
    }

    public function traceOutbound(string $ip,int $port,string $protocol,int $at):array
    {
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) || !in_array($protocol,['tcp','udp'],true)
            || $port<1 || $port>65535 || $at<1 || $at>time()) throw new \RuntimeException('请核对出口 IPv4、端口、协议和 UTC 时间');
        return $this->query('SELECT * FROM cn_outbound WHERE egress=? AND port=? AND proto=? AND at BETWEEN ? AND ?
            ORDER BY at DESC,node,service,peer,dest LIMIT 101',[$ip,$port,$protocol,max(time()-604800,$at-300),$at+300]);
    }
}
