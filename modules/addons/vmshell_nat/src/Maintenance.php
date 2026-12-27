<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

final class NodePaused extends RuntimeException
{
    public function __construct(public readonly string $node){parent::__construct('Node maintenance');}
}

trait Maintenance
{
    private function maintenanceSchema():void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS cn_maintenance(
            id INTEGER PRIMARY KEY,node TEXT NOT NULL,paused INTEGER NOT NULL,
            reason TEXT NOT NULL,admin INTEGER NOT NULL,at INTEGER NOT NULL);
            CREATE INDEX IF NOT EXISTS cn_maintenance_history ON cn_maintenance(node,id);
            CREATE INDEX IF NOT EXISTS cn_jobs_waiting ON cn_jobs(node,status,id);");
    }

    public function maintenance(string $node):array
    {
        if (!isset($this->nodes[$node])) throw new RuntimeException('未知节点');
        $last=$this->query('SELECT * FROM cn_maintenance WHERE node=? ORDER BY id DESC LIMIT 1',[$node])[0]
            ??['id'=>0,'paused'=>0,'reason'=>'','admin'=>0,'at'=>0];
        $last['waiting']=$this->query("SELECT COUNT(*) AS qty FROM cn_jobs WHERE node=? AND status='held'",[$node])[0]['qty'];
        return $last;
    }

    public function drainChecks(string $node):array
    {
        $m=$this->maintenance($node);
        $n=$this->nodes[$node];
        $s=$this->syncState($node);
        $counts=['active'=>0,'suspended'=>0,'retired'=>0];
        foreach ($this->query('SELECT state,count(*) AS total FROM cn_leases WHERE node=? GROUP BY state',[$node]) as $row)
            $counts[$row['state']]=$row['total'];
        $pending=0;
        foreach ($this->query("SELECT node,server,product FROM cn_jobs WHERE status NOT IN ('applied','superseded')") as $job)
            if ($job['node']===$node || ($job['node']===null && $job['server']===$n['server']
                && in_array($job['product'],$n['products'],true))) $pending++;
        $held=count($this->reservations($node));
        $checks=['开通预留 '.$held=>!$held,'已暂停新分配'=>$m['paused']===1,'活动租约 '.$counts['active']=>!$counts['active'],
            '暂停租约 '.$counts['suspended']=>!$counts['suspended'],'冷却期租约 '.$counts['retired']=>!$counts['retired'],
            '未完成任务 '.$pending=>!$pending,
            '最新规则已确认'=>!$s['error'] && $s['revision']===$s['acknowledged'] &&
                $s['ack_at']>=time()-$this->policy($node)['receiptTTL']];
        $clean=false;
        if ($this->inventoryPath) {
            try {
                $doc=$this->readInventory($this->inventoryPath);
                $clean=($doc['guestCounts'][$node]??null)===0 && empty($doc['issues'])
                    && !in_array($node,array_column($doc['services'],'node'),true)
                    && is_array($doc['unassigned']??null) && $doc['generated']>$m['at'] && $doc['generated']<=time();
                foreach ($n['products'] as $product)
                    if (!empty($doc['unassigned'][$n['server']][$product])) $clean=false;
            } catch (\Throwable $e) { $clean=false; }
        }
        $checks['暂停后已采集且无来宾及未决归属']=$clean;
        return $checks;
    }

    public function setArchived(string $node,int $version,bool $archive,string $reason,int $admin):void
    {
        $reason=trim($reason);
        if ($admin<1 || $reason==='' || strlen($reason)>400 || preg_match('/[[:cntrl:]]/',$reason)
            || !preg_match('//u',$reason)) throw new RuntimeException('请填写操作原因');
        $this->atomic(function() use($node,$version,$archive,$reason,$admin){
            $m=$this->maintenance($node);
            if ($m['id']!==$version || $m['paused']!==($archive?1:2))
                throw new RuntimeException('节点状态已变化，请重新核对');
            if ($archive && in_array(false,$this->drainChecks($node),true))
                throw new RuntimeException('未满足下线条件，请检查租约、任务、清单及回执');
            $this->query('INSERT INTO cn_maintenance(node,paused,reason,admin,at) VALUES(?,?,?,?,?)',
                [$node,$archive?2:1,$reason,$admin,time()]);
            $this->log(['service'=>0,'node'=>$node,'reason'=>$reason],$archive?'archive-node':'restore-node',"admin/$admin");
        });
    }

    public function setMaintenance(string $node,int $version,bool $pause,string $reason,int $admin):void
    {
        $reason=trim($reason);
        if ($admin<1 || $reason==='' || strlen($reason)>400 || preg_match('/[[:cntrl:]]/',$reason) ||
            !preg_match('//u',$reason)) throw new RuntimeException('请填写简短的操作原因');
        $this->atomic(function() use($node,$version,$pause,$reason,$admin){
            $current=$this->maintenance($node);
            if ($current['paused']===2 || $current['id']!==$version || (bool)$current['paused']===$pause)
                throw new RuntimeException('维护状态已变化，请刷新后核对');
            if (!$pause) {
                $this->enforceInventory();
                if ($this->inventoryPath && $this->query('SELECT node FROM cn_registry WHERE node=?',[$node])) {
                    $doc=$this->readInventory($this->inventoryPath,$this->nodes);
                    if (!isset($doc['guestCounts'][$node]) || !empty($doc['issues']))
                        throw new RuntimeException('请先确认新节点已纳入采集且无归属冲突');
                }
                $state=$this->syncState($node);
                if ($state['error'] || $state['revision']!==$state['acknowledged'] ||
                    $state['ack_at']<time()-$this->policy($node)['receiptTTL'])
                    throw new RuntimeException('请先核对节点同步状态，等待最新规则成功回执');
                $this->query('DELETE FROM cn_handoff WHERE node=?',[$node]);
                $jobs=$this->query("SELECT id FROM cn_jobs WHERE node=? AND status='held' ORDER BY id",[$node]);
                foreach ($jobs as $job) $this->jobLog($job['id'],'queued',"maintenance release by admin/$admin");
                $this->query("UPDATE cn_jobs SET status='queued',updated=?,due=?,reason='' WHERE node=? AND status='held'",
                    [time(),time(),$node]);
            }
            $this->query('INSERT INTO cn_maintenance(node,paused,reason,admin,at) VALUES(?,?,?,?,?)',
                [$node,(int)$pause,$reason,$admin,time()]);
            $key=$this->db->lastInsertId();
            $this->query('INSERT INTO cn_events(at,service,action,actor,snapshot) VALUES(?,?,?,?,?)',
                [time(),0,$pause?'pause-sales':'resume-sales',"admin/$admin",json_encode(compact('node','reason'),JSON_THROW_ON_ERROR)]);
            $this->notice("maintenance/$key",$pause?'pause-sales':'resume-sales',
                ['node'=>$node,'reason'=>$reason,'jobs'=>$current['waiting']]);
        });
    }
}
