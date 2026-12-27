<?php
declare(strict_types=1);
namespace CloudNAT;


trait Metrics
{
    private function recordAgent(string $node,array $payload,bool $ok):void {
        $version=$payload['agent_version']??null;
        if (!is_string($version) || !preg_match('/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$/D',$version)) $version=null;
        $capable=$ok && $version!==null && ($payload['closed_ports']??null)===true;
        $this->query('INSERT OR REPLACE INTO cn_agent VALUES(?,?,?,?)',[$node,$version,(int)$capable,time()]);
        $this->checkCloseSupport($node,$capable);
    }

    public function agentInfo(string $node):array {
        $row=$this->query('SELECT * FROM cn_agent WHERE node=?',[$node])[0]??null;
        $fresh=$row && $row['at']<=time() && $row['at']>=time()-$this->policy($node)['receiptTTL'];
        return ['version'=>$row['version']??null,'at'=>$row['at']??null,
            'fresh'=>$fresh,'close'=>$fresh && $row['closed_ports']===1];
    }

    private function checkCloseSupport(string $node,bool $capable):void {
        $used=(bool)$this->query("SELECT 1 FROM cn_leases WHERE node=? AND state<>'retired' AND overrides LIKE ? LIMIT 1",[$node,'%"off"%']);
        $this->condition($node,'port-support',$used && !$capable,$capable?'supported':($used?'unconfirmed':'unused'));
    }

    private const BRIDGE_STATES=['matched'=>'规则与网卡一致','changed'=>'规则内容变化','missing'=>'无清单',
        'invalid'=>'清单格式或权限异常','stale'=>'清单过期','unverified'=>'未提供原生规则摘要',
        'ports-changed'=>'网卡变化','isolation-lost'=>'端口隔离失效','unreadable'=>'规则表缺失或不可读'];

    public function bridgeHealth(string $node,array $point):string
    {
        $status=$point['bridge_status']??'';
        return self::BRIDGE_STATES[$status]??'无有效采样';
    }

    private function recordMetrics(string $node,array $payload):void
    {
        $at=time();
        $data=[];
        $bridge=$payload['bridge_status']??null;
        if (is_string($bridge) && isset(self::BRIDGE_STATES[$bridge])) $data['bridge_status']=$bridge;
        $tables=$payload['table_status']??null;
        if (in_array($tables,['initial','matched','updated','unreadable-before','changed-before','apply-failed',
            'unreadable-after','mismatch-after','invalid-proof','write-failed'],true)) {
            $data['table_status']=$tables;
        }
        if (in_array($payload['flow_status']??null,['partial','sampled','unavailable'],true))
            $data['flow_status']=$payload['flow_status'];
        foreach (['isolateGateway','gatewayDNS','gatewayNTP','sessionFence'] as $field)
            if (is_bool($payload[$field]??null)) $data[$field]=$payload[$field];
        if (is_int($payload['maxNewTCP']??null) && $payload['maxNewTCP']>=0 && $payload['maxNewTCP']<=10000)
            $data['maxNewTCP']=$payload['maxNewTCP'];
        foreach (['cpu_ticks','idle_ticks','load100','mem_total','mem_available','ct_count','ct_max',
                  'rx_bytes','tx_bytes','rx_dropped','tx_dropped'] as $key) {
            if (isset($payload[$key]) && is_int($payload[$key]) && $payload[$key]>=0) $data[$key]=$payload[$key];
        }
        if (is_string($payload['wan']??null) && preg_match('/^[a-zA-Z0-9_.:-]{1,15}$/D',$payload['wan'])) $data['wan']=$payload['wan'];
        if (is_string($payload['boot']??null) && preg_match('/^[a-f0-9-]{36}$/D',$payload['boot'])) $data['boot']=$payload['boot'];
        if (!$data) return;
        $this->query('INSERT OR REPLACE INTO cn_metrics VALUES(?,?,?)',[$node,$at,json_encode($data,JSON_THROW_ON_ERROR)]);
        $this->query('DELETE FROM cn_metrics WHERE node=? AND at<?',[$node,$at-604800]);
    }

    public static function rates(array $a,array $b,int $gap,int $ttl):array
    {
        if ($gap<1 || $gap>$ttl || !isset($a['boot']) || $a['boot']!==($b['boot']??null)) return [];
        $out=[];
        $delta=static fn($k)=>isset($a[$k],$b[$k]) && $b[$k]>=$a[$k]?$b[$k]-$a[$k]:null;
        $cpu=$delta('cpu_ticks');
        $idle=$delta('idle_ticks');
        if ($cpu>0 && $idle!==null && $idle<=$cpu) $out['cpu']=round(100*(1-$idle/$cpu),1);
        if (isset($a['wan']) && $a['wan']===($b['wan']??null)) {
            foreach (['rx','tx'] as $dir) {
                $bytes=$delta($dir.'_bytes');
                if ($bytes!==null) $out[$dir]=round($bytes*8/$gap/1000000,3);
                $drops=$delta($dir.'_dropped');
                if ($drops!==null) $out[$dir.'_lost']=$drops;
            }
        }
        return $out;
    }

    public function monitor(string $node):array
    {
        $ttl=$this->policy($node)['receiptTTL'];
        $series=[];
        $prior=null;
        foreach (array_reverse($this->query('SELECT at,data FROM cn_metrics WHERE node=? ORDER BY at DESC LIMIT 61',[$node])) as $row) {
            $data=json_decode($row['data'],true,16,JSON_THROW_ON_ERROR);
            $point=['at'=>$row['at']]+$data;
            if ($prior) $point+=self::rates($prior,$point,$point['at']-$prior['at'],$ttl);
            if (($data['mem_total']??0)>0 && isset($data['mem_available']) && $data['mem_available']<=$data['mem_total'])
                $point['ram']=round(100*(1-$data['mem_available']/$data['mem_total']),1);
            if (($data['ct_max']??0)>0 && isset($data['ct_count']))
                $point['ct']=round(100*$data['ct_count']/$data['ct_max'],1);
            $prior=$point;
            $series[]=$point;
        }
        $last=$prior['at']??null;
        $fresh=$last!==null && $last<=time() && $last>=time()-$ttl;
        return ['last'=>$last,'status'=>!$last?'missing':($fresh?'fresh':'stale'),
            'current'=>$fresh?$prior:[],'series'=>$series];
    }
    private function inspectTables(string $node,array $payload,bool $ok):void {
        if (($this->deployments[$node]['monitorNativeBridge']??false)===true) {
            $bridge=$payload['bridge_status']??'';
            $valid=is_string($bridge) && isset(self::BRIDGE_STATES[$bridge]);
            if ($bridge!=='matched' || $ok)
                $this->condition($node,'native-bridge',$bridge!=='matched',$valid?$bridge:'not-reported');
        }
        $status=$payload['table_status']??null;
        if (in_array($status,['unreadable-before','changed-before','apply-failed','unreadable-after','mismatch-after','invalid-proof','write-failed'],true)) {
            $this->condition($node,'tables',true,$status);
        } elseif ($ok && $status==='matched') {
            $this->condition($node,'tables',false,$status);
        }
    }

    public function inspectHealth():void
    {
        $this->atomic(function(){
            $this->checkInventory();
            foreach ($this->nodes as $node=>$cfg) {
                if ($this->maintenance($node)['paused']===2) continue;
                $sync=$this->syncState($node);
                $this->inspectOutlets($node);
                $this->checkCloseSupport($node,$this->agentInfo($node)['close']);
                $risk=$this->riskStatus($node);
                if ($risk) $this->condition($node,'risk-refresh',$risk['enabled'] && $risk['checked']<time()-180,'DNS refresh overdue');
                $metrics=$this->monitor($node);
                $now=$metrics['current'];
                $profile=$this->deployment($node);
                if ($metrics['status']==='fresh' && !$sync['error'] && isset($profile['isolateGateway'])) {
                    $diff=[];
                    foreach (['isolateGateway','gatewayDNS','gatewayNTP','sessionFence','maxNewTCP'] as $field)
                        if (($now[$field]??null)!==($profile[$field]??($field==='maxNewTCP'?0:false))) $diff[]=$field;
                    $this->condition($node,'boundary',(bool)$diff,implode(', ',$diff));
                }
                if (!empty($profile['flowSamples']) && $metrics['status']==='fresh')
                    $this->condition($node,'flow',($now['flow_status']??null)!=='sampled',$now['flow_status']??'missing');
                $this->condition($node,'heartbeat',$metrics['status']!=='fresh',$metrics['status']);
                $this->condition($node,'apply',!empty($sync['error']),$sync['error']??'');
                $this->condition($node,'receipt',!$sync['ack_at'] || $sync['ack_at']<time()-$this->policy($node)['receiptTTL'],
                    'revision '.$sync['acknowledged'].' / '.$sync['revision']);
                foreach (['cpu','ram','ct'] as $k) {
                    if (!isset($now[$k])) continue;
                    if ($now[$k]>=90 || $now[$k]<85) $this->condition($node,$k,$now[$k]>=90,$now[$k].'%');
                }
            }
        });
    }

    private function condition(string $node,string $kind,bool $bad,string $detail):void
    {
        $at=time();
        $row=$this->query('SELECT id FROM cn_alerts WHERE node=? AND kind=? AND closed IS NULL',[$node,$kind]);
        if (!$row && $bad) {
            $this->query('INSERT INTO cn_alerts(node,kind,opened,last_seen,detail) VALUES(?,?,?,?,?)',[$node,$kind,$at,$at,$detail]);
            $this->notice('alert/'.$this->db->lastInsertId(),'alert',['node'=>$node,'metric'=>$kind,'detail'=>$detail]);
        } elseif ($row && $bad)
            $this->query('UPDATE cn_alerts SET last_seen=?,detail=? WHERE id=?',[$at,$detail,$row[0]['id']]);
        elseif ($row) {
            $this->query('UPDATE cn_alerts SET closed=? WHERE id=?',[$at,$row[0]['id']]);
            $this->notice('resolved/'.$row[0]['id'],'resolved',['node'=>$node,'metric'=>$kind,'detail'=>$detail]);
        }
    }

    public function alerts(string $node):array
    {
        return $this->query('SELECT * FROM cn_alerts WHERE node=? AND (closed IS NULL OR id IN (SELECT id FROM cn_alerts WHERE node=? AND closed IS NOT NULL ORDER BY id DESC LIMIT 12)) ORDER BY closed IS NULL DESC,id DESC',[$node,$node]);
    }
}
