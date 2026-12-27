<?php
declare(strict_types=1);
namespace CloudNAT;
use PDO;
use RuntimeException;

trait Topups
{
    // Replace only this stream's snapshot inside its successful accounting transaction.
    private function recordAddonReview(string $kind,array $pending):void
    {
        $now=time();
        $previous=array_column($this->query('SELECT instance FROM cn_addon_review WHERE kind=?',[$kind]),'instance');
        foreach ($previous as $id)
            if (!isset($pending[$id]))
                $this->query('DELETE FROM cn_addon_review WHERE kind=? AND instance=?',[$kind,$id]);
        foreach ($pending as $id=>$reason) {
            $this->query('INSERT INTO cn_addon_review VALUES(?,?,?,?,?,1)
                ON CONFLICT(kind,instance) DO UPDATE SET
                first_seen=CASE WHEN reason=excluded.reason THEN first_seen ELSE excluded.first_seen END,
                hits=CASE WHEN reason=excluded.reason THEN hits+1 ELSE 1 END,
                reason=excluded.reason,last_seen=excluded.last_seen',[$kind,$id,$reason,$now,$now]);
        }
    }

    public function addonReview():array
    {
        return $this->query('SELECT * FROM cn_addon_review ORDER BY first_seen,kind,instance');
    }

    public function topupHistory():array
    {
        return $this->query('SELECT t.*, r.instance IS NOT NULL AS retired FROM cn_topups t LEFT JOIN cn_topup_retired r USING(instance) ORDER BY coalesce(revoked,created) DESC,t.instance DESC LIMIT 100');
    }

    public function extraGiB(int $service,int $owner):int
    {
        return (int)$this->query("SELECT sum(t.gib) AS extra FROM cn_topups t
            JOIN cn_leases l USING(service,owner) WHERE service=? AND owner=? AND month=?
            AND revoked IS NULL AND l.state!='retired'",[$service,$owner,gmdate('Y-m')])[0]['extra'];
    }

    // Match one-time addon purchases against the original order, not the invoice description.
    public function reconcileTopups(PDO $db,array $catalog,string $timezone):array
    {
        if (!$catalog || count($catalog)>128) throw new RuntimeException('Invalid traffic catalog');
        foreach ($catalog as $addon=>$gib) {
            if (!is_int($addon) || $addon<1 || !is_int($gib) || $gib<1 || $gib>1000000)
                throw new RuntimeException('Invalid traffic addon or GiB amount');
        }
        $zone=new \DateTimeZone($timezone);
        $now=time();
        $month=gmdate('Y-m',$now);
        $start=new \DateTimeImmutable($month.'-01 00:00:00',new \DateTimeZone('UTC'));
        $local=static fn($dt)=>$dt->setTimezone($zone)->format('Y-m-d H:i:s');
        $ids=array_unique(array_merge(array_keys($catalog),array_column($this->query(
            'SELECT DISTINCT addon FROM cn_topups WHERE month=? AND revoked IS NULL',[$month]),'addon')));
        $in=implode(',',array_fill(0,count($ids),'?'));
        $tracked=array_map('intval',array_column($this->query(
            'SELECT instance FROM cn_topups WHERE month=? AND revoked IS NULL',[$month]),'instance'));
        $known=implode(',',$tracked?:[0]);
        $sql="SELECT a.id AS instance,a.addonid AS addon,a.hostingid AS service,a.billingcycle,h.userid AS owner,
            h.server,h.packageid,h.domainstatus,a.status AS addon_state,o.status AS order_state,
            i.id AS invoice,i.status AS payment,i.total,i.datepaid,t.id AS item,t.amount
            FROM tblhostingaddons a JOIN tblhosting h ON h.id=a.hostingid
            JOIN tblorders o ON o.id=a.orderid AND o.userid=h.userid
            JOIN tblinvoices i ON i.id=o.invoiceid AND i.userid=h.userid
            JOIN tblinvoiceitems t ON t.invoiceid=i.id AND t.userid=h.userid
                AND t.type='Addon' AND t.relid=a.id
            WHERE a.addonid IN ($in) AND ((i.datepaid>=? AND i.datepaid<=?)
                OR a.id IN ($known))
            ORDER BY a.id LIMIT 10001";
        $q=$db->prepare($sql);
        $q->execute([...$ids,$local($start),$local($start->setTimestamp($now))]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>10000) throw new RuntimeException('Traffic reconciliation batch too large');
        $counts=array_count_values(array_column($rows,'instance'));
        return $this->atomic(function()use($rows,$counts,$month,$catalog,$now){
            if ($month!==gmdate('Y-m')) throw new RuntimeException('Retry at month boundary');
            $result=['credited'=>0,'revoked'=>0,'review'=>0];
            $current=[];
            $issues=[];
            foreach ($this->query('SELECT * FROM cn_topups WHERE month=? AND revoked IS NULL',[$month]) as $t)
                $current[$t['instance']]=$t;
            foreach ($rows as $r) {
                $instance=(int)$r['instance'];
                if ($counts[$instance]!==1) continue;
                $addon=(int)$r['addon'];
                $sid=(int)$r['service'];
                $owner=(int)$r['owner'];
                $invoice=(int)$r['invoice'];
                $item=(int)$r['item'];
                if (min($instance,$addon,$sid,$owner,$invoice,$item)<1) continue;
                $old=$current[$instance]??null;
                $lease=$this->get($sid);
                if (!$lease || $lease['owner']!==$owner || $lease['state']==='retired' ||
                    $this->nodes[$lease['node']]['server']!==(int)$r['server']) continue;
                $node=$lease['node'];
                if ($old) {
                    if ($old['addon']!==$addon || $old['service']!==$sid || $old['owner']!==$owner ||
                        $old['invoice']!==$invoice || $old['item']!==$item) continue;
                    if (in_array($r['payment'],['Refunded','Cancelled'],true) ||
                        in_array($r['addon_state'],['Cancelled','Terminated'],true) ||
                        in_array($r['order_state'],['Cancelled','Fraud'],true)) {
                        $this->query('UPDATE cn_topups SET revoked=? WHERE instance=?',[$now,$instance]);
                        $this->topupAudit($old,$node,'topup-revoked');
                        $result['revoked']++;
                    } elseif ($r['payment']!=='Paid' || $r['addon_state']!=='Active' || $r['order_state']!=='Active' ||
                        $r['billingcycle']!=='One Time' || $r['amount']<=0 || $r['total']<=0) continue;
                    unset($current[$instance]);
                    continue;
                }
                if (!isset($catalog[$addon]) || $r['payment']!=='Paid' || $r['addon_state']!=='Active' ||
                    $r['order_state']!=='Active' || $r['domainstatus']!=='Active' ||
                    $r['total']<=0 || $r['amount']<=0 || $lease['state']!=='active') continue;
                if ($r['billingcycle']!=='One Time') {
                    $issues[$instance]='Traffic addon must be one-time';
                    continue;
                }
                $plan=$this->subscription($sid);
                if (!$plan || $plan['product']!==(int)$r['packageid'] || !$plan['trafficGiB']) continue;
                if ($this->query('SELECT 1 FROM cn_topups WHERE instance=? OR item=?',[$instance,$item])) continue;
                if ($this->query('SELECT 1 FROM cn_upgrades WHERE instance=? OR item=?',[$instance,$item])) {
                    $issues[$instance]='Conflicting capacity purchase';
                    continue;
                }
                $gib=$catalog[$addon];
                if ($this->extraGiB($sid,$owner)+$gib>1000000) {
                    $issues[$instance]='Traffic quota limit exceeded';
                    continue;
                }
                $row=compact('instance','addon','invoice','item','owner','month','gib')+['service'=>$sid,'created'=>$now];
                $this->query('INSERT INTO cn_topups(instance,addon,invoice,item,owner,month,gib,service,created) VALUES(?,?,?,?,?,?,?,?,?)',
                    array_values($row));
                $this->topupAudit($row,$node,'topup-paid');
                $result['credited']++;
            }
            $ambiguous=array_filter($counts,fn($count)=>$count>1);
            foreach ($current as $id=>$_) $issues[$id]='Missing or changed payment evidence';
            foreach ($ambiguous as $id=>$_) $issues[$id]='Duplicate invoice evidence';
            $this->recordAddonReview('traffic',$issues);
            $result['review']=count($issues);
            return $result;
        });
    }

    private function endMonthlyTopups(array $lease):void
    {
        $now=time();
        $rows=$this->query('SELECT * FROM cn_topups WHERE service=? AND owner=? AND month=? AND revoked IS NULL',
            [$lease['service'],$lease['owner'],gmdate('Y-m',$now)]);
        foreach ($rows as $row) {
            $this->query('UPDATE cn_topups SET revoked=? WHERE instance=?',[$now,$row['instance']]);
            $this->query('INSERT INTO cn_topup_retired(instance) VALUES(?)',[$row['instance']]);
            $row['revoked']=$now;
            $this->topupAudit($row,$lease['node'],'topup-retired');
        }
    }

    private function topupAudit(array $row,string $node,string $event):void
    {
        $this->query('INSERT INTO cn_events(at,service,action,actor,snapshot) VALUES(?,?,?,?,?)',
            [time(),$row['service'],$event,'whmcs',json_encode($row+['node'=>$node],JSON_THROW_ON_ERROR)]);
    }
}
