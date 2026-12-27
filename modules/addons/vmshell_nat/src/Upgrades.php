<?php
declare(strict_types=1);
namespace CloudNAT;
use PDO;
use RuntimeException;

trait Upgrades
{
    public function upgradeHistory():array
    {
        return $this->query('SELECT u.*,(SELECT count(*) FROM cn_upgrade6 g WHERE g.instance=u.instance) AS ipv6 FROM cn_upgrades u ORDER BY coalesce(revoked,created) DESC,instance DESC LIMIT 100');
    }

    private function hasUpgrades(int $sid):bool
    {
        return (bool)$this->query('SELECT 1 FROM cn_upgrades WHERE service=? AND revoked IS NULL',[$sid]);
    }

    // Only one-time add-ons. Historical grants keep their original quantities.
    public function reconcileUpgrades(PDO $db,array $catalog):array
    {
        if (!$catalog || count($catalog)>128) throw new RuntimeException('Invalid capacity catalog');
        foreach ($catalog as $id=>$spec) {
            if (!is_int($id) || $id<1 || !is_array($spec) ||
                array_diff(array_keys($spec),['product','ports','mbps','since','ipv6']) ||
                !is_int($spec['product']??null) || $spec['product']<1 ||
                !is_int($spec['ports']??null) || $spec['ports']<0 || $spec['ports']>65535 ||
                !is_int($spec['mbps']??null) || $spec['mbps']<0 || $spec['mbps']>10000 ||
                (array_key_exists('ipv6',$spec) && (!is_int($spec['ipv6']) || $spec['ipv6']<0 || $spec['ipv6']>16)) ||
                !($spec['ports']+$spec['mbps']+($spec['ipv6']??0)) || !is_int($spec['since']??null) || $spec['since']<1)
                throw new RuntimeException('Invalid capacity addon');
        }
        $live=$this->query('SELECT instance,addon FROM cn_upgrades WHERE revoked IS NULL');
        $ids=array_unique(array_merge(array_keys($catalog),array_column($live,'addon')));
        $in=implode(',',array_map('intval',$ids));
        $q=$db->query("SELECT a.id AS instance,a.addonid AS addon,a.hostingid AS service,a.billingcycle,
            a.status AS addon_state,h.userid AS owner,h.server,h.packageid,h.dedicatedip,h.domainstatus,
            o.id AS order_id,o.status AS order_state,i.id AS invoice,i.status AS payment,i.total,i.datepaid,
            t.id AS item,t.amount FROM tblhostingaddons a
            JOIN tblhosting h ON h.id=a.hostingid
            JOIN tblorders o ON o.id=a.orderid AND o.userid=h.userid
            JOIN tblinvoices i ON i.id=o.invoiceid AND i.userid=h.userid
            JOIN tblinvoiceitems t ON t.invoiceid=i.id AND t.userid=h.userid AND t.type='Addon' AND t.relid=a.id
            WHERE a.addonid IN ($in) ORDER BY a.id LIMIT 10001");
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>10000) throw new RuntimeException('Capacity reconciliation batch too large');
        $counts=array_count_values(array_column($rows,'instance'));
        $items=array_count_values(array_column($rows,'item'));
        return $this->atomic(function()use($rows,$counts,$items,$catalog){
            $result=['credited'=>0,'revoked'=>0,'review'=>[]];
            $pending=array_fill_keys(array_column($this->query('SELECT instance FROM cn_upgrades WHERE revoked IS NULL'),'instance'),'missing invoice evidence');
            foreach ($rows as $r) {
                $id=(int)$r['instance'];
                $spec=$catalog[(int)$r['addon']]??null;
                if (!isset($pending[$id]) && (!$spec || $id<$spec['since'] || $r['payment']!=='Paid')) continue;
                if ($counts[$id]!==1 || $items[$r['item']]!==1) { $pending[$id]='duplicate evidence'; continue; }
                $this->db->exec('SAVEPOINT addon_credit');
                try {
                    $change=$this->applyUpgrade($r,$spec);
                    if ($change) $result[$change]++;
                    unset($pending[$id]);
                } catch (RuntimeException $e) {
                    if (get_class($e)!==RuntimeException::class) throw $e;
                    $this->db->exec('ROLLBACK TO addon_credit');
                    $pending[$id]=$e->getMessage();
                }
                $this->db->exec('RELEASE addon_credit');
            }
            $this->recordAddonReview('capacity',$pending);
            $result['review']=$pending;
            return $result;
        });
    }

    private function applyUpgrade(array $r,?array $spec):?string
    {
        $key=[];
        foreach (['instance','addon','order_id','invoice','item','owner','service'] as $field)
            $key[$field]=(int)$r[$field];
        if (min($key)<1) throw new RuntimeException('Invalid identity');
        $sid=$key['service'];
        $old=$this->query('SELECT * FROM cn_upgrades WHERE instance=? OR item=?',[$key['instance'],$key['item']]);
        if ($old && (count($old)!==1 || array_intersect_key($old[0],$key)!==$key))
            throw new RuntimeException('Changed invoice identity');
        $old=$old[0]??null;
        if ($old && $old['revoked']!==null) return null;
        $lease=$this->get($sid);
        $plan=$this->subscription($sid);
        if (!$lease || !$plan || $lease['owner']!==$key['owner'] || $lease['state']==='retired' ||
            $lease['ip']!==$r['dedicatedip'] || $this->nodes[$lease['node']]['server']!==(int)$r['server'] ||
            $plan['product']!==(int)$r['packageid'] || $plan['product']!==($old['product']??$spec['product']??null))
            throw new RuntimeException('Service identity mismatch');
        $node=$lease['node'];
        $refund=in_array($r['payment'],['Cancelled','Refunded'],true) ||
            in_array($r['order_state'],['Cancelled','Fraud'],true) ||
            in_array($r['addon_state'],['Terminated','Cancelled'],true);
        if (!$refund && ($r['payment']!=='Paid' || $r['order_state']!=='Active' ||
            $r['addon_state']!=='Active' || $r['billingcycle']!=='One Time' ||
            !is_numeric($r['total']) || $r['total']<=0 || !is_numeric($r['amount']) || $r['amount']<=0 ||
            !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',(string)$r['datepaid'])))
            throw new RuntimeException('Payment or addon not confirmed');
        if ($old && !$refund) return null;
        if (!$old && $refund) return null;
        if ($r['domainstatus']!=='Active' || $lease['state']!=='active' || $this->maintenance($node)['paused'] ||
            $this->query('SELECT 1 FROM cn_moves WHERE service=? AND expires>?',[$sid,time()]) ||
            $this->query("SELECT 1 FROM cn_jobs WHERE service=? AND status NOT IN ('applied','superseded')",[$sid]) ||
            $this->query('SELECT 1 FROM cn_topups WHERE instance=? OR item=?',[$key['instance'],$key['item']]))
            throw new RuntimeException('Service busy or conflicting purchase');
        $this->requireBinding($sid);
        $grant=$old??($key+array_intersect_key($spec,array_flip(['product','ports','mbps']))+['created'=>time()]);
        $delta=$refund?-1:1;
        $last=$lease['last']+$delta*$grant['ports'];
        $rate=$plan['mbps']+$delta*$grant['mbps'];
        if ($last>=$lease['first']+$this->nodes[$node]['size'] || $last<$lease['first'] ||
            ($grant['mbps'] && (!$plan['mbps'] || $rate<1 || $rate>10000)))
            throw new RuntimeException('Insufficient port or bandwidth headroom');
        if ($last<$lease['last']) {
            if (!$this->query('SELECT 1 FROM cn_fence WHERE node=?',[$node]))
                throw new RuntimeException('Session fence required');
            foreach (array_keys(json_decode($lease['overrides'],true,32,JSON_THROW_ON_ERROR)) as $map)
                if ((int)explode('/',$map)[1]>$last) throw new RuntimeException('Existing mapping requires review');
        }
        $grant['addresses']=$this->applyAddressUpgrade($lease,$key['instance'],$spec['ipv6']??0,$refund);
        if ($refund) $this->query('UPDATE cn_upgrades SET revoked=? WHERE instance=?',[time(),$key['instance']]);
        else $this->query('INSERT INTO cn_upgrades(instance,addon,order_id,invoice,item,owner,service,product,ports,mbps,created)
            VALUES(?,?,?,?,?,?,?,?,?,?,?)',[...array_values($key),$grant['product'],$grant['ports'],$grant['mbps'],$grant['created']]);
        $this->query('UPDATE cn_leases SET last=? WHERE service=?',[$last,$sid]);
        $this->log($this->get($sid)+['grant'=>$grant,'rate'=>$rate],$refund?'upgrade-refund':'upgrade-paid','whmcs');
        return $refund?'revoked':'credited';
    }
}
