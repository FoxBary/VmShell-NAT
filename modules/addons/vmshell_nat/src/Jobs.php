<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;
use Throwable;

trait Jobs
{
    private bool $inJob=false;
    private const EXPECTED=['resize'=>'Active','create'=>'Active','active'=>'Active','suspended'=>'Suspended','retired'=>'Terminated'];

    private function jobSchema():void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS cn_jobs(
            id INTEGER PRIMARY KEY, service INTEGER NOT NULL, owner INTEGER NOT NULL,
            server INTEGER NOT NULL, product INTEGER NOT NULL, ip TEXT NOT NULL,
            action TEXT NOT NULL, status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL, updated INTEGER NOT NULL, due INTEGER NOT NULL,
            reason TEXT, node TEXT, revision INTEGER);
            CREATE INDEX IF NOT EXISTS cn_jobs_due ON cn_jobs(status,due);
            CREATE INDEX IF NOT EXISTS cn_jobs_service ON cn_jobs(service,id);
            CREATE TABLE IF NOT EXISTS cn_job_log(id INTEGER PRIMARY KEY,job INTEGER,at INTEGER,status TEXT,detail TEXT);");
    }

    private function jobLog(int $id,string $state,string $detail=''):void
    {
        $this->query('INSERT INTO cn_job_log(job,at,status,detail) VALUES(?,?,?,?)',[$id,time(),$state,$detail]);
    }

    public function enqueue(int $id,string $action,object $s):?int
    {
        if ($id<1 || (int)$s->id!==$id || (int)$s->userid<1 || !isset(self::EXPECTED[$action]))
            throw new RuntimeException('Invalid service event');
        return $this->atomic(function() use($id,$action,$s){
            $server=(int)$s->server;
            $product=(int)$s->packageid;
            $owner=(int)$s->userid;
            $ip=trim((string)$s->dedicatedip);
            $last=$this->query('SELECT * FROM cn_jobs WHERE service=? ORDER BY id DESC LIMIT 1',[$id])[0]??null;
            $lease=$this->get($id);
            if ($action==='resize' && (!$lease || $lease['state']!=='active' ||
                ($last && in_array($last['action'],['suspended','retired'],true)))) return null;
            if (!$lease && !$last && !array_filter($this->nodes,fn($n)=>$n['server']===$server && in_array($product,$n['products'],true))) return null;
            if ($last && $last['action']===$action && $last['owner']===$owner && $last['server']===$server &&
                $last['product']===$product && $last['ip']===$ip && $last['status']!=='superseded') return $last['id'];
            if ($last && in_array($last['status'],['queued','retry','sync','review','held'],true)) {
                $this->query("UPDATE cn_jobs SET status='superseded',updated=? WHERE id=?",[time(),$last['id']]);
                $this->jobLog($last['id'],'superseded',$action);
            }
            if (!$lease && $last && in_array($last['status'],['held','superseded'],true) && in_array($action,['retired','suspended'],true)) {
                $this->jobLog($last['id'],'superseded','No allocation to remove');
                return null;
            }
            $now=time();
            $this->query("INSERT INTO cn_jobs(service,owner,server,product,ip,action,status,created,updated,due)
                VALUES(?,?,?,?,?,?,'queued',?,?,?)",[$id,$owner,$server,$product,$ip,$action,$now,$now,$now]);
            $job=(int)$this->db->lastInsertId();
            $this->jobLog($job,'queued');
            return $job;
        });
    }

    public function dueJobs():array
    {
        return $this->query("SELECT id,service FROM cn_jobs WHERE status IN ('queued','retry') AND due<=? ORDER BY due,id LIMIT 50",[time()]);
    }

    public function runJob(int $id,?object $s,bool $fromHook=false):string
    {
        return $this->atomic(function() use($id,$s,$fromHook){
            $j=$this->query('SELECT * FROM cn_jobs WHERE id=?',[$id])[0]??throw new RuntimeException('Unknown task');
            if (!in_array($j['status'],['queued','retry'],true) || $j['due']>time()) return $j['status'];
            $sid=$j['service'];
            $action=$j['action'];
            $attempt=$j['attempts']+1;
            $reason='';
            $lease=null;
            $state='review';
            $this->db->exec('SAVEPOINT apply_job');
            $this->inJob=true;
            try {
                if (!$s) throw new RuntimeException('Service lookup failed');
                $ip=trim((string)$s->dedicatedip);
                if ((int)$s->id!==$sid || (int)$s->userid!==$j['owner'] || (int)$s->server!==$j['server'] ||
                    (int)$s->packageid!==$j['product'] || ($j['ip']!=='' && $ip!==$j['ip']))
                    throw new RuntimeException('Service identity changed');
                if ($fromHook && $attempt===1 && in_array($action,['active','create'],true) &&
                    ($s->domainstatus??null)!=='Active')
                    throw new RuntimeException('Waiting for WHMCS activation');
                if ((!$fromHook || $attempt>1 || $j['node']!==null) && ($s->domainstatus??null)!==self::EXPECTED[$action])
                    throw new RuntimeException('WHMCS state mismatch');
                $existing=$this->get($sid);
                if ($existing && ($existing['owner']!==$j['owner'] ||
                    (!in_array($action,['resize','suspended','retired'],true) && ($this->subscription($sid)['product']??$j['product'])!==$j['product']) ||
                    ($existing['ip']!==$ip && $ip!=='') ||
                    $this->nodes[$existing['node']]['server']!==$j['server']))
                    throw new RuntimeException('Lease identity changed');
                if ($action==='resize') {
                    if ($s->domainstatus!=='Active') throw new RuntimeException('WHMCS state mismatch');
                    $lease=$this->resizeLease($j,$ip);
                } elseif ($action==='create' || $action==='active') {
                    // A single known destination may wait even when inventory is offline.
                    // Never grant a lease from this hint. Provisioning still checks placement.
                    if (!$existing) {
                        $possible=array_filter($this->nodes,fn($n)=>$n['server']===$j['server'] && in_array($j['product'],$n['products'],true));
                        if (count($possible)===1 && $this->maintenance(array_key_first($possible))['paused'])
                            throw new NodePaused(array_key_first($possible));
                    }
                    $lease=$this->provision($j['server'],$j['product'],$sid,$j['owner'],$ip);
                    if (!$lease) throw new RuntimeException('Product not mapped');
                    if ($action==='active') $this->releaseBinding($j,$s);
                    if ($action==='active') $lease=$this->change($sid,$j['owner'],'active');
                    if ($lease['state']!=='active') throw new RuntimeException('Existing lease suspended');
                } else {
                    $lease=$this->change($sid,$j['owner'],$action);
                    if (!$lease) throw new RuntimeException('Missing lease');
                }
                $sync=$this->syncState($lease['node']);
                $state=!$sync['error'] && $sync['ack_at']<=time() && $sync['acknowledged']===$sync['revision'] && $sync['ack_at']>=time()-$this->policy($lease['node'])['receiptTTL']?'applied':'sync';
            } catch(NodePaused $e) {
                $this->db->exec('ROLLBACK TO apply_job');
                $state='held';
                $attempt--;
                $reason='节点维护，等待恢复开通';
                $heldNode=$e->node;
            } catch(Throwable $e) {
                $this->db->exec('ROLLBACK TO apply_job');
                $lease=null;
                $reason=get_class($e)===RuntimeException::class?$e->getMessage():'Internal processing error';
                $guard=in_array($reason,['Initial paid invoice not verified','Initial invoice identity changed','Identity isolation requires review','Port reduction requires session fence','Product requires node migration','Changing outlet class requires migration','Existing mappings exceed target quota','Existing mapping outside target block','IPv6 release requires review','Service identity changed','WHMCS state mismatch','Lease identity changed','Service identity conflict','VM identity conflict','Retired lease','Existing lease suspended'],true);
                $state=$guard || $attempt>=5?'review':'retry';
            } finally {
                $this->inJob=false;
                $this->db->exec('RELEASE apply_job');
            }
            $due=time()+60*(2**min(4,$attempt-1));
            $this->query('UPDATE cn_jobs SET attempts=?,status=?,updated=?,due=?,reason=?,node=?,revision=? WHERE id=?',
                [$attempt,$state,time(),$due,$reason,$heldNode??$lease['node']??null,$lease?$sync['revision']:null,$id]);
            $this->jobLog($id,$state,$reason);
            if ($state==='review' || $state==='applied') $this->jobNotice($id,$state==='review');
            return $state;
        });
    }

    public function requeue(int $job,int $admin):void
    {
        $this->atomic(function() use($job,$admin){
            if ($admin<1 || !$this->query("SELECT id FROM cn_jobs WHERE id=? AND status IN ('retry','review')
                AND NOT EXISTS(SELECT 1 FROM cn_jobs newer WHERE newer.service=cn_jobs.service AND newer.id>cn_jobs.id)",[$job]))
                throw new RuntimeException('任务已变更或不可重试');
            $target=$this->query('SELECT service,action FROM cn_jobs WHERE id=?',[$job])[0];
            if ($target['action']==='active' && ($hold=$this->identityHolds()[$target['service']]??null)) {
                if (!$hold['confirmed'] || !$this->inventoryPath) throw new RuntimeException('缺少有效撤销回执或可信清单');
                $this->requireBinding($target['service']);
            }
            $this->query("UPDATE cn_jobs SET status='queued',updated=?,due=?,attempts=0,reason='' WHERE id=?",[time(),time(),$job]);
            $this->query("UPDATE cn_identity_hold SET approved_job=? WHERE service IN
                (SELECT service FROM cn_jobs WHERE id=? AND action='active')",[$job,$job]);
            $this->jobLog($job,'queued',"admin/$admin");
        });
    }

    private function confirmJobs(string $node,int $rev):void
    {
        foreach ($this->query("SELECT id FROM cn_jobs WHERE node=? AND status='sync' AND revision<=?",[$node,$rev]) as $row) {
            $this->jobNotice($row['id']);
            $this->jobLog($row['id'],'applied',"revision/$rev");
        }
        $this->query("UPDATE cn_jobs SET status='applied',updated=? WHERE node=? AND status='sync' AND revision<=?",[time(),$node,$rev]);
    }

    public function jobs():array
    {
        return $this->query("SELECT * FROM cn_jobs ORDER BY status IN ('queued','retry','review','sync','held') DESC,id DESC LIMIT 100");
    }

    public function jobHistory(int $job):array
    {
        return $this->query('SELECT * FROM cn_job_log WHERE job=? ORDER BY id DESC LIMIT 20',[$job]);
    }
}
