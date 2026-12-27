<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Profiles
{
    private int $generation=-1;
    private array $deployments=[];
    public const NETWORK=[
        'server'=>'WHMCS 服务器 ID','products'=>'产品 ID 列表','ingress'=>'入口 IPv4','egress'=>'出口 IPv4',
        'subnet'=>'客户私网 /24','sshStart'=>'SSH 起始端口','start'=>'业务起始端口','size'=>'每户业务端口数',
        'slots'=>'端口组数量','reserved'=>'保留端口列表'
    ];
    public const DEPLOY=[
        'wan'=>'公网接口','lan'=>'客户网桥','interval'=>'同步间隔（秒）','jitter'=>'随机延迟（秒）',
        'bootDelay'=>'开机延迟（秒）','timeout'=>'请求超时（秒）','maxAge'=>'快照有效期（秒）','clockSkew'=>'时钟容差（秒）'
    ];

    private function atomicRefresh():void {
        $this->db->exec('BEGIN');
        try {
            $this->loadProfiles();
            $this->db->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function generation(): int {
        return (int)$this->query('SELECT coalesce(max(id),0)+(SELECT count(*) FROM cn_registry) AS v FROM cn_profiles')[0]['v'];
    }

    private function loadProfiles(): void {
        foreach ($this->query('SELECT node,after_json FROM cn_profiles WHERE id IN (SELECT MAX(id) FROM cn_profiles GROUP BY node)') as $r) {
            $id=$r['node'];
            $over=json_decode($r['after_json'],true,32,JSON_THROW_ON_ERROR);
            $this->nodes[$id]=array_replace($this->nodes[$id],array_intersect_key($over,self::NETWORK));
            if (isset($this->deployments[$id]))
                $this->deployments[$id]=array_replace($this->deployments[$id],array_intersect_key($over,self::DEPLOY));
        }
        $this->generation=$this->generation();
        $this->uniqueNodes($this->nodes);
    }

    public function outlet(string $node,int $slot): string {
        $n=$this->nodes[$node]??throw new RuntimeException('Unknown node');
        if ($slot<0 || $slot>=$n['slots']) throw new RuntimeException('Invalid slot');
        $primary=$n['slotEgress'][$slot]??$n['egress'];
        if (($n['allowFallback']??false) && in_array($primary,$this->fallbackList($node),true)) return $n['egress'];
        return $primary;
    }

    public function fallbackList(string $node):array {
        return array_column($this->query('SELECT ip FROM cn_fallback WHERE node=? ORDER BY ip',[$node]),'ip');
    }

    public function switchOutlet(string $node,string $ip,bool $fail,int $revision,string $actor="local-cli",string $reason=""):array {
        return $this->atomic(function() use($node,$ip,$fail,$revision,$actor,$reason){
            if ($this->maintenance($node)["paused"]===2) throw new RuntimeException("归档节点禁止切换");
            $n=$this->nodes[$node]??throw new RuntimeException('Unknown node');
            if (empty($n['allowFallback']) || !in_array($ip,$n['slotEgress']??[],true) || $ip===$n['egress'])
                throw new RuntimeException('Unapproved failover source');
            if ($this->syncState($node)['revision']!==$revision) throw new RuntimeException('Stale revision');
            if (!empty($n['echoPeers']) && !$this->query('SELECT 1 FROM cn_echo WHERE node=? AND ip=? AND manual=1',[$node,$ip])) {
                $this->query('INSERT INTO cn_echo VALUES(?,?,0,0,NULL,0,1,0) ON CONFLICT(node,ip) DO UPDATE SET manual=1,streak=0',[$node,$ip]);
                $this->log(['node'=>$node,'service'=>0,'primary'=>$ip,'reason'=>$reason],'egress-manual',$actor);
            }
            if (in_array($ip,$this->fallbackList($node),true)!==$fail) {
                $this->query($fail?'INSERT INTO cn_fallback VALUES(?,?)':'DELETE FROM cn_fallback WHERE node=? AND ip=?',[$node,$ip]);
                $this->log(['node'=>$node,'service'=>0,'primary'=>$ip,'default'=>$n['egress'],'reason'=>$reason],
                    $fail?'egress-failover':'egress-restore',$actor);
            }
            return $this->syncState($node);
        });
    }

    private function uniqueNodes(array $nodes):void {
        $seen=[];
        foreach ($nodes as $id=>$n) {
            self::validate($id,$n);
            foreach ($n['extraIngress']??[] as $ip) {
                if (isset($seen['extra'][$ip])) throw new RuntimeException('Duplicate extra ingress');
                $seen['extra'][$ip]=true;
                foreach ($nodes as $other) {
                    if (in_array($ip,[$other['ingress'],$other['egress']],true) ||
                        in_array($ip,(array)($other['slotEgress']??[]),true) || in_array($ip,(array)($other['echoPeers']??[]),true) ||
                        (ip2long($ip)>>8)===(ip2long(explode('/',$other['subnet'])[0])>>8))
                        throw new RuntimeException('Ingress conflicts with node network');
                }
            }
            if (array_key_exists('dedicatedProducts',$n)) {
                $ids=$n['dedicatedProducts'];
                $pool=$n['slotEgress']??[];
                if (!is_array($ids) || !array_is_list($ids) || !$ids || !is_array($pool) || !$pool ||
                    !empty($n['allowFallback']) || count(array_filter($ids,'is_int'))!==count($ids) ||
                    count(array_unique($ids))!==count($ids) || array_diff($ids,$n['products']))
                    throw new RuntimeException('Invalid dedicated outlet products');
                $unique=[];
                foreach ($pool as $addr) {
                    if ($addr===$n['egress']) continue;
                    if (!is_string($addr) || isset($unique[$addr])) throw new RuntimeException('Dedicated outlet reused');
                    $unique[$addr]=true;
                }
                if (!$unique) throw new RuntimeException('Missing dedicated outlet');
            }
            if (isset($n["slotEgress"]) && !is_array($n["slotEgress"])) throw new RuntimeException("Invalid slotEgress list");
            self::validatePeers($n);
            if (array_key_exists('allowFallback',$n) && (!is_bool($n['allowFallback']) ||
                ($n['allowFallback'] && empty($n['slotEgress'])))) throw new RuntimeException('Invalid allowFallback');
            if (array_key_exists('slotEgress',$n)) {
                $pool=$n['slotEgress'];
                if (!is_array($pool)||!array_is_list($pool)||count($pool)>$n['slots'])
                    throw new RuntimeException('Invalid slotEgress list');
                foreach ($pool as $addr) {
                    if (!is_string($addr) || !filter_var($addr,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
                        in_array($addr,array_column($nodes,'ingress'),true) ||
                        ip2long($addr)<16777216 || ip2long($addr)>=3758096384 || (ip2long($addr)>>24)===127 ||
                        (ip2long($addr)>>16)===0xa9fe)
                        throw new RuntimeException('Invalid slot egress');
                    foreach ($nodes as $other=>$net) {
                        if ((ip2long($addr)>>8)===(ip2long(explode('/',$net['subnet'])[0])>>8) ||
                            ($other!==$id && ($net['egress']===$addr || in_array($addr,(array)($net['slotEgress']??[]),true))))
                            throw new RuntimeException('Conflicting slot egress');
                    }
                }
            }
            foreach (['ingress','subnet'] as $k) {
                if (isset($seen[$k][$n[$k]])) throw new RuntimeException("节点参数重复 $k");
                $seen[$k][$n[$k]]=true;
            }
            foreach ($n['products'] as $product)
                if (!is_int($product)||$product<1) throw new RuntimeException('产品 ID 必须是正整数');
            foreach (['ingress','egress'] as $k) {
                $ip=ip2long($n[$k]);
                if ($ip<16777216 || $ip>=3758096384 || ($ip>>24)===127 ||
                    ($ip>>8)===(ip2long(explode('/',$n['subnet'])[0])>>8)) throw new RuntimeException('入口或出口地址不合法');
            }
        }
    }

    public function deployment(string $id):array { return $this->deployments[$id]??[]; }
    public function profile(string $id):array {
        return array_intersect_key($this->nodes[$id],self::NETWORK)+array_intersect_key($this->deployment($id),self::DEPLOY);
    }
    public function versions(string $id):array {
        return $this->query('SELECT id,at,admin,revision FROM cn_profiles WHERE node=? ORDER BY id DESC LIMIT 12',[$id]);
    }

    public static function validateTiming(array $d,int $ttl):void {
        if (!$d) return;
        foreach (['interval'=>[15,900],'jitter'=>[0,60],'bootDelay'=>[1,300],'timeout'=>[2,60],'maxAge'=>[30,300],'clockSkew'=>[0,30]] as $k=>[$min,$max])
            if (!is_int($d[$k]??null)||$d[$k]<$min||$d[$k]>$max) throw new RuntimeException(self::DEPLOY[$k]." 应在 {$min}–{$max} 之间");
        foreach (['lan','wan'] as $k)
            if (!preg_match('/^[a-zA-Z0-9_.-]{1,15}$/D',$d[$k]??'')) throw new RuntimeException('接口名称无效');
        if ($d['lan']===$d['wan']) throw new RuntimeException('公网接口与内网网桥不能相同');
        if ($d['interval']+$d['jitter']+2*$d['timeout']+20>=$ttl || $d['maxAge']<=$d['timeout'])
            throw new RuntimeException('请延长回执有效期或缩短同步周期，并保证快照有效期大于请求超时');
    }

    private static function parseValue(string $key,$value) {
        if (in_array($key,['reserved','products'],true)) {
            if (is_string($value)) $value=trim($value)===''?[]:preg_split('/[,，\s]+/u',trim($value));
            if (!is_array($value)||count($value)>65535) throw new RuntimeException('请输入逗号分隔的数字列表');
            $list=[];
            foreach ($value as $v) $list[]=self::parseValue('number',$v);
            sort($list,SORT_NUMERIC);
            return array_values(array_unique($list));
        }
        if (!is_string($value)&&!is_int($value)) throw new RuntimeException('参数格式错误');
        $s=trim((string)$value);
        if (in_array($key,['ingress','egress','subnet','wan','lan'],true)) return $s;
        if (!preg_match('/^(0|[1-9][0-9]{0,8})$/D',$s)) throw new RuntimeException("数字格式不正确 $key");
        return (int)$s;
    }

    public function plan(string $id,int $rev,array $data,int $rollback=0):array {
        if ($this->generation!==$this->generation() || $this->syncState($id)['revision']!==$rev)
            throw new RuntimeException('配置已变更，请刷新后再次预览');
        if ($rollback) {
            $row=$this->query('SELECT before_json FROM cn_profiles WHERE node=? AND id=?',[$id,$rollback]);
            if (!$row) throw new RuntimeException('版本不存在');
            $data=json_decode($row[0]['before_json'],true,32,JSON_THROW_ON_ERROR);
        }
        $before=$this->profile($id);
        $after=$before;
        $changes=[];
        foreach ($before as $key=>$v) {
            if (!array_key_exists($key,$data)) throw new RuntimeException("缺少参数 $key");
            $after[$key]=self::parseValue($key,$data[$key]);
            if ($after[$key]!==$v) $changes[$key]=[$v,$after[$key]];
        }
        if (isset($changes['egress']) && $this->fallbackList($id)) throw new RuntimeException('请先恢复已切换的出口');
        if (!$changes) throw new RuntimeException('参数没有变化');
        $nodes=$this->nodes;
        $n=$nodes[$id]=array_replace($nodes[$id],array_intersect_key($after,self::NETWORK));
        $this->uniqueNodes($nodes);
        $policy=$this->policy($id);
        self::validateTiming(array_intersect_key($after,self::DEPLOY),$policy['receiptTTL']);
        $leases=$this->query('SELECT state FROM cn_leases WHERE node=?',[$id]);
        foreach ($this->query('SELECT product,data FROM cn_plans WHERE node=?',[$id]) as $product) {
            $spec=json_decode($product['data'],true,32,JSON_THROW_ON_ERROR);
            if (!in_array($product['product'],$n['products'],true) || $spec['ports']>$n['size'] || $spec['limit']>$n['slots'])
                throw new RuntimeException('节点变更与现有套餐冲突');
        }
        $waiting=$this->query("SELECT 1 FROM cn_jobs WHERE node=? AND status IN ('held','queued','retry') LIMIT 1",[$id]);
        $blocked=($leases || $waiting || $this->reservations($id)) && array_intersect_key($changes,self::NETWORK+['wan'=>1,'lan'=>1]);
        $usable=iterator_count($this->blocks($n));
        if (!$usable) throw new RuntimeException('保留端口覆盖了全部端口组');
        if ($this->query('SELECT node FROM cn_policy WHERE node=?',[$id]) && $policy['salesLimit']>$n['slots'])
            throw new RuntimeException('请先降低销售上限，再缩小端口池');
        return compact('id','rev','before','after','changes','blocked','usable')+['occupied'=>count($leases),'generation'=>$this->generation];
    }

    public function commitProfile(array $plan,int $admin):void {
        $this->atomic(function() use($plan,$admin){
            $id=$plan['id'];
            $v=$this->plan($id,$plan['rev'],$plan['after']);
            if ($admin<=0 || $v!==$plan || $v['blocked']) throw new RuntimeException('变更受到保护，请检查预览或迁移现有租约');
            $this->query('DELETE FROM cn_handoff');
            $this->query('INSERT INTO cn_profiles(node,at,admin,revision,before_json,after_json) VALUES(?,?,?,?,?,?)',
                [$id,time(),$admin,$v['rev']+1,json_encode($v['before']),json_encode($v['after'])]);
            $this->log(['node'=>$id,'service'=>0,'changed'=>array_keys($v['changes'])],'profile',"admin/$admin");
        });
        $this->atomicRefresh();
    }
}
