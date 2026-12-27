<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait OutletHealth
{
    private static function validatePeers(array $n):void {
        if (!array_key_exists('echoPeers',$n)) return;
        $peers=$n['echoPeers'];
        $sources=array_unique(array_merge([$n['egress']],$n['slotEgress']??[]));
        if (empty($n['allowFallback']) || !is_array($peers) || !array_is_list($peers) ||
            count($peers)!==2 || $peers[0]===$peers[1] || count($sources)<2 || count($sources)>9)
            throw new RuntimeException('Expected two independent echo peers and 2–9 outlets');
        foreach ($peers as $peer)
            if (!is_string($peer) || !filter_var($peer,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)
                || ip2long($peer)>=3758096384 || $peer===$n['ingress'] || in_array($peer,$sources,true))
                throw new RuntimeException('Invalid echo peer');
    }

    public function outletHealth(string $node):array {
        return $this->query('SELECT * FROM cn_echo WHERE node=? ORDER BY ip',[$node]);
    }

    public function outletPreview(string $node,string $ip,string $mode,int $rev,string $reason):array {
        $n=$this->nodes[$node]??throw new RuntimeException('节点无效');
        if (empty($n['allowFallback']) || $ip===$n['egress'] || !in_array($ip,$n['slotEgress'],true) ||
            !in_array($mode,['failover','restore','auto'],true) || $this->maintenance($node)['paused']===2)
            throw new RuntimeException('出口或操作无效');
        if ($this->syncState($node)['revision']!==$rev) throw new RuntimeException('版本已变化，请刷新后重新预览');
        $reason=trim($reason);
        if (!preg_match('/^[^[:cntrl:]]{1,120}$/uD',$reason)) throw new RuntimeException('请输入 1–120 字操作原因');
        $manual=(bool)$this->query('SELECT 1 FROM cn_echo WHERE node=? AND ip=? AND manual=1',[$node,$ip]);
        if ($mode==='auto' && !$manual) throw new RuntimeException('当前无人工锁定');
        $current=$this->outlet($node,array_search($ip,$n['slotEgress'],true));
        $target=match($mode){'failover'=>$n['egress'],'restore'=>$ip,'auto'=>$current};
        if ($target===$current && $mode!=='auto' && ($manual || empty($n['echoPeers'])))
            throw new RuntimeException('出口状态未变化');
        $services=[];
        foreach ($this->query("SELECT service,slot FROM cn_leases WHERE node=? AND state='active' ORDER BY slot",[$node]) as $lease)
            if (($n['slotEgress'][$lease['slot']]??null)===$ip) $services[]=$lease['service'];
        return compact('node','ip','mode','rev','reason','current','target','services');
    }

    public function resumeOutlet(string $node,string $ip,int $rev,string $actor="local-cli",string $reason=""):void {
        $this->atomic(function()use($node,$ip,$rev,$actor,$reason){
            if ($this->maintenance($node)["paused"]===2) throw new RuntimeException("归档节点禁止切换");
            if ($this->syncState($node)['revision']!==$rev) throw new RuntimeException('Stale revision');
            if (!$this->query('SELECT 1 FROM cn_echo WHERE node=? AND ip=? AND manual=1',[$node,$ip]))
                throw new RuntimeException('No manual hold');
            $this->query('DELETE FROM cn_echo WHERE node=? AND ip=?',[$node,$ip]);
            $this->log(['node'=>$node,'service'=>0,'primary'=>$ip,'reason'=>$reason],'egress-auto',$actor);
        });
    }

    // Called only for an accepted application receipt, before evaluating a new switch.
    private function confirmOutlets(string $node,int $revision):void {
        $n=$this->nodes[$node];
        if (empty($n['allowFallback'])) return;
        $failed=$this->fallbackList($node);
        foreach (array_unique($n['slotEgress']) as $ip) {
            if ($ip===$n['egress']) continue;
            $active=in_array($ip,$failed,true);
            $this->condition($node,'fallback/'.$ip,$active,
                $ip.' → '.($active?$n['egress']:$ip).' · revision '.$revision);
        }
    }

    private function inspectOutlets(string $node):void {
        $n=$this->nodes[$node];
        if (empty($n['echoPeers'])) return;
        $rows=array_column($this->outletHealth($node),null,'ip');
        $cutoff=time()-$this->policy($node)['receiptTTL'];
        $missing=[];
        foreach (array_unique(array_merge([$n['egress']],$n['slotEgress'])) as $ip) {
            $row=$rows[$ip]??null;
            if (!$row || !$row['at'] || $row['at']<$cutoff || $row['at']>time()) {
                $missing[]=$ip;
                continue; // Stale data cannot clear a known reachability problem.
            }
            $this->checkEchoScore($node,$ip,$row['score']);
        }
        $this->condition($node,'echo-stale',(bool)$missing,implode(', ',$missing));
    }

    private function checkEchoScore(string $node,string $ip,int $score):void {
        $role=$this->nodes[$node]['egress']===$ip?'default':'primary';
        $this->condition($node,'echo-'.$role.'/'.$ip,$score!==2,$ip.' · HTTPS '.$score.'/2');
    }

    private function observeEcho(string $node,array $m):void {
        $n=$this->nodes[$node];
        if (empty($n['echoPeers'])) return;
        $now=time();
        $ts=$m['echo_at']??null;
        $scores=$m['echo']??null;
        if (!is_int($ts) || abs($now-$ts)>30 || !is_array($scores) || ($m['peers']??null)!==$n['echoPeers']) return;
        $ips=array_unique(array_merge([$n['egress']],$n['slotEgress']));
        if (count($ips)!==count($scores)) return;
        foreach ($ips as $ip) if (!in_array($scores[$ip]??null,[0,1,2],true)) return;
        $interval=$this->deployment($node)['interval']??60;
        $gap=max(10,(int)($interval*0.75));
        $failed=$this->fallbackList($node);
        foreach ($ips as $ip) {
            $row=$this->query('SELECT * FROM cn_echo WHERE node=? AND ip=?',[$node,$ip])[0]??null;
            if ($row && ($ts<=$row['sample'] || $now-$row['at']<$gap)) continue;
            $this->checkEchoScore($node,$ip,$scores[$ip]);
            $prev=$row && $now-$row['at']<=2*$interval+60 ? $row['streak'] : 0;
            $streak=match($scores[$ip]){
                2=>min(5,max(0,$prev)+1),
                0=>$scores[$n['egress']]===2 ? max(-3,min(0,$prev)-1):0,
                default=>0
            };
            $manual=$row['manual']??0;
            $changed=$row['changed']??0;
            $isDown=in_array($ip,$failed,true);
            if (!$manual && $ip!==$n['egress'] && $now-$changed>=300 &&
                ((!$isDown && $streak===-3) || ($isDown && $streak===5))) {
                $this->query($isDown?'DELETE FROM cn_fallback WHERE node=? AND ip=?':'INSERT INTO cn_fallback VALUES(?,?)',[$node,$ip]);
                $this->log(['node'=>$node,'service'=>0,'primary'=>$ip,'default'=>$n['egress'],'scores'=>$scores],
                    $isDown?'egress-restore':'egress-failover','echo-monitor');
                $changed=$now;
                $streak=0;
            }
            $this->query('INSERT OR REPLACE INTO cn_echo VALUES(?,?,?,?,?,?,?,?)',[$node,$ip,$now,$ts,$scores[$ip],$streak,$manual,$changed]);
        }
    }
}
