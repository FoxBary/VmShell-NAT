<?php
declare(strict_types=1);
namespace CloudNAT;

trait Notices
{
    public const TEMPLATES=[
        'pause-sales'=>['⏸️','New Allocations Paused','节点暂停新分配'],
        'resume-sales'=>['▶️','New Allocations Resumed','节点恢复新分配'],
        'limited'=>['🚦','Quota Speed Limit Applied','流量超额限速已生效'],
        'restored-rate'=>['⚡','Plan Speed Restored','套餐带宽已恢复'],
        'traffic'=>['📶','Traffic at 80%','月流量已达 80%'],
        'exhausted'=>['⚠️','Monthly Traffic Limit Reached','月流量额度已用完'],
        'resize'=>['📦','Service Plan Updated','服务套餐已变更'],
        'create'=>['🚀','Service Provisioned','服务开通'],
        'active'=>['✅','Service Restored','服务恢复'],
        'suspended'=>['⏸','Service Suspended','服务暂停'],
        'retired'=>['📦','Service Terminated','服务终止'],
        'map'=>['🔌','Port Mapping Updated','端口映射更新'],
        'ssh-sources'=>['🔐','SSH Access Updated','SSH 来源变更'],
        'review'=>['⚠️','Job Requires Review','任务需要复核'],
        'alert'=>['🔴','Node Alert','节点异常'],
        'resolved'=>['🟢','Node Recovered','节点恢复'],
        'daily'=>['📊','Daily Operations','每日运营报告'],
        'monthly'=>['📈','Monthly Operations','月度运营报告'],
    ];

    private function notice(string $key,string $type,array $details,int $owner=0,int $service=0):void
    {
        $this->query("INSERT OR IGNORE INTO cn_notices(event,kind,owner,service,details,created,due,state)
            VALUES(?,?,?,?,?,?,?,'pending')",[$key,$type,$owner,$service,json_encode($details,JSON_THROW_ON_ERROR),time(),time()]);
    }

    private function jobNotice(int $id,bool $review=false):void
    {
        $job=$this->query('SELECT * FROM cn_jobs WHERE id=?',[$id])[0];
        $sid=$job['service'];
        $info=['job'=>$id,'service'=>$sid];
        if ($review) {
            $this->notice("review/$id",'review',$info+['reason'=>$job['reason']]);
            return;
        }
        $r=$this->get($sid);
        if (!$r || $r['owner']!==$job['owner']) return;
        if (in_array($job['action'],['create','active','resize'],true)) {
            $n=$this->nodes[$r['node']];
            $info+=['product'=>$job['product'],'ingress'=>$this->inlet($r['node'],$r['slot']),'egress'=>$this->outlet($r['node'],$r['slot']),'ssh'=>$r['ssh'],'ports'=>$r['first'].'–'.$r['last']];
        }
        $this->notice("job/$id",$job['action'],$info,$job['owner'],$sid);
    }

    public function reports():void
    {
        $this->atomic(function(){
            $now=time();
            foreach (['daily'=>'Y-m-d','monthly'=>'Y-m'] as $type=>$format) {
                if ($type==='monthly' && gmdate('j',$now)!=='1') continue;
                $end=strtotime(gmdate($type==='daily'?'Y-m-d':'Y-m-01',$now).' 00:00 UTC');
                $start=strtotime($type==='daily'?'-1 day UTC':'-1 month UTC',$end);
                $period=gmdate($format,$start);
                $counts=['period'=>$period,'nodes'=>count($this->nodes)];
                foreach (['cn_alerts'=>'opened','cn_jobs'=>'created','cn_events'=>'at'] as $table=>$col)
                    $counts[substr($table,3)]=$this->query("SELECT count(*) AS total FROM $table WHERE $col>=? AND $col<?",[$start,$end])[0]['total'];
                $this->notice("$type/$period",$type,$counts);
            }
        });
    }

    public function notices():array
    {
        return $this->query('SELECT id,kind,service,state,attempts,created,due FROM cn_notices ORDER BY id DESC LIMIT 40');
    }

    public static function message(array $item,bool $zh):array
    {
        [$icon,$en,$cn]=self::TEMPLATES[$item['kind']];
        $title=$zh?$cn:$en;
        $data=json_decode($item['details'],true,16,JSON_THROW_ON_ERROR);
        if (isset($data['metric']) && is_string($data['metric'])) {
            $kind=explode('/',$data['metric'])[0];
            $names=['native-bridge'=>['Tenant Bridge Integrity','客户网桥完整性'],'ingress'=>['SSH Ingress Check','SSH 公网入口核验'],'port-support'=>['Port Closure Support','业务端口关闭能力'],'tables'=>['Firewall Table Integrity','转发规则一致性'],'echo-default'=>['Default Outlet Reachability','默认出口连通性'],
                'echo-primary'=>['Primary Outlet Reachability','主出口连通性'],
                'echo-stale'=>['Outlet Probe Freshness','出口探测时效'],
                'fallback'=>['Outlet Routing','出口路由']];
            if (isset($names[$kind])) {
                $data['metric']=$names[$kind][(int)$zh];
                $title.=' · '.$data['metric'];
                if ($kind==='fallback') $title=($item['kind']==='alert'
                    ? ['Fallback Applied','节点已切换到备用出口']
                    : ['Primary Restored','节点已恢复主出口'])[(int)$zh];
            }
        }
        $color=in_array($item['kind'],['review','alert'],true)?'#b83845':'#08756e';
        $labels=['product'=>['Product ID','产品编号'],'job'=>['Job','任务'],'service'=>['Service','服务'],'period'=>['Period (UTC)','统计周期 (UTC)'],
            'nodes'=>['Current Nodes','当前节点'],'alerts'=>['New Alerts','新增告警'],'jobs'=>['Jobs','任务数'],
            'events'=>['Operations','操作次数'],'node'=>['Node','节点'],'metric'=>['Check','检查项'],
            'detail'=>['Evidence','检测结果'],'reason'=>['Reason','原因'],'ingress'=>['Public IP','入口地址'],
            'egress'=>['Outbound IP','出口地址'],'ports'=>['Ports','业务端口'],'ssh'=>['SSH Port','SSH 端口'],
            'revision'=>['Revision','版本']];
        $safe=static fn($s)=>strtr(htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),['{'=>'&#123;','}'=>'&#125;']);
        $html='<table role="presentation" width="100%" cellspacing="0" style="font:14px Arial,sans-serif;color:#193249;background:#edf3f9;padding:14px"><tr><td style="border-radius:14px;background:white;padding:18px"><div style="color:#496382;font-size:12px">VMSHELL / CLOUDNAT</div><h2 style="font-size:20px;color:'.$color.'">'.$icon.' '.$title.'</h2><table width="100%" cellspacing="3">';
        foreach ($data as $k=>$value) {
            if (!isset($labels[$k]) || $value==='') continue;
            $html.='<tr><td style="padding:9px;background:#f2f6fb;width:35%">'.$labels[$k][(int)$zh].'</td><td style="padding:9px;background:#f2f6fb;word-break:break-word"><b>'.$safe($value).'</b></td></tr>';
        }
        $html.='</table><p style="color:#526980;font-size:12px">'.gmdate('Y-m-d H:i:s',$item['created']).' UTC · #'.intval($item['id']).'</p></td></tr></table>';
        return ['customsubject'=>'[CloudNAT] '.$title.' #'.intval($item['id']),'custommessage'=>$html];
    }

    public function dispatch(callable $lookup,callable $send,string $mode,bool $zh=true):void
    {
        if (!in_array($mode,['admin','all'],true)) $mode='off';
        if ($mode!=='all') {
            $this->query("UPDATE cn_notices SET state='disabled' WHERE state='pending' AND (owner>0 OR ?='off')",[$mode]);
            if ($mode==='off') return;
        }
        $this->query("UPDATE cn_notices SET state='uncertain' WHERE state='sending' AND due<?",[time()-900]);
        $this->query("UPDATE cn_notices SET state='expired' WHERE state='pending' AND created<?",[time()-86400]);
        for ($i=0;$i<20;$i++) {
            $item=$this->atomic(function() use($mode){
                $r=$this->query("SELECT * FROM cn_notices WHERE state='pending' AND due<=? AND (owner=0 OR ?='all') ORDER BY id LIMIT 1",[time(),$mode])[0]??null;
                if ($r) $this->query("UPDATE cn_notices SET state='sending',due=?,attempts=attempts+1 WHERE id=?",[time(),$r['id']]);
                return $r;
            });
            if (!$item) break;
            $state='uncertain';
            $started=false;
            try {
                $customer=$item['owner']>0;
                $language=$zh;
                $valid=true;
                if ($customer) {
                    $sid=$item['service'];
                    $s=$lookup($sid);
                    $r=$this->get($sid);
                    $expected=['suspended'=>'suspended','retired'=>'retired'][$item['kind']]??'active';
                    $valid=$s && $r && (int)$s->userid===$item['owner'] && $r['owner']===$item['owner'] &&
                        (!in_array($item['kind'],['limited','restored-rate'],true) || $this->currentRateNotice($item)) &&
                        ($item['kind']!=='resize' || ((int)$s->packageid===($this->subscription($sid)['product']??0) &&
                            (int)$s->packageid===(json_decode($item['details'],true)['product']??0))) &&
                        $r['state']===$expected && $s->domainstatus===self::EXPECTED[$expected] &&
                        (int)$s->server===$this->nodes[$r['node']]['server'] &&
                        ($expected==='retired' || trim((string)$s->dedicatedip)===$r['ip']);
                    if ($valid && in_array($item['kind'],['create','active','resize'],true)) {
                        $details=json_decode($item['details'],true,16,JSON_THROW_ON_ERROR);
                        $node=$r['node'];
                        $sync=$this->syncState($node);
                        $valid=(int)$s->packageid===($details['product']??null)
                            && ($this->subscription($sid)['product']??null)===(int)$s->packageid;
                        if ($valid) {
                            $details['egress']=$this->outlet($node,$r['slot']);
                            $details['ingress']=$this->inlet($node,$r['slot']);
                            $details['ssh']=$r['ssh'];
                            $details['ports']=$r['first'].'–'.$r['last'];
                            $details['revision']=$sync['revision'];
                            if ($sync['error'] || $sync['acknowledged']!==$sync['revision'] ||
                                $sync['ack_at']>time() || $sync['ack_at']<time()-$this->policy($node)['receiptTTL'] ||
                                $this->syncState($node)['revision']!==$sync['revision']) {
                                // Waiting for a receipt is not a failed mail delivery.
                                $this->query("UPDATE cn_notices SET state='pending',due=?,attempts=attempts-1 WHERE id=? AND state='sending'",
                                    [time()+60,$item['id']]);
                                continue;
                            }
                            $item['details']=json_encode($details,JSON_THROW_ON_ERROR);
                        }
                    }
                    $language=$s && preg_match('/^(chinese|zh)/i',(string)($s->language??''));
                }
                if (!$valid) $state='superseded';
                else {
                    $args=self::message($item,$language)+($customer?['customtype'=>'product','id'=>$item['service']]:['type'=>'system']);
                    $started=true;
                    $result=$send($customer?'SendEmail':'SendAdminEmail',$args);
                    $state=match($result['result']??null){'success'=>'accepted','error'=>'pending',default=>'uncertain'};
                }
            } catch (\Throwable $e) { $state=$started?'uncertain':'pending'; }
            if ($state==='pending' && $item['attempts']>=4) $state='failed';
            $this->query("UPDATE cn_notices SET details=?,state=?,due=? WHERE id=? AND state='sending'",
                [$item['details'],$state,time()+60*(2**$item['attempts']),$item['id']]);
        }
    }
}
