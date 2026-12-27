<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Security
{
    private static function networks(string $text,int $max):array
    {
        if (strlen($text)>$max*32) throw new RuntimeException('地址清单太长');
        $nets=[];
        foreach (preg_split('/[\s,]+/',trim($text),-1,PREG_SPLIT_NO_EMPTY) as $net) {
            [$ip,$bits]=array_pad(explode('/',$net,2),2,'32');
            if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
                !preg_match('/^([1-9]|[12][0-9]|3[0-2])$/D',$bits) ||
                (ip2long($ip) & ((1 << (32-(int)$bits))-1))!==0)
                throw new RuntimeException('请输入 IPv4 或规范网络地址，禁止 /0');
            $nets["$ip/$bits"]=true;
        }
        if (count($nets)>$max) throw new RuntimeException('地址条目过多');
        ksort($nets);
        return array_keys($nets);
    }

    public function guard(string $node):array
    {
        $r=$this->query('SELECT * FROM cn_guard WHERE node=?',[$node])[0]??null;
        return $r?['deny'=>json_decode($r['deny'],true,32,JSON_THROW_ON_ERROR),'smtp'=>(bool)$r['smtp']]:['deny'=>[],'smtp'=>true];
    }

    public function setGuard(string $node,int $revision,string $deny,bool $smtp,int $admin):void
    {
        $after=['deny'=>self::networks($deny,512),'smtp'=>$smtp];
        $this->atomic(function() use($node,$revision,$after,$admin){
            if ($admin<1 || $revision!==$this->syncState($node)['revision']) throw new RuntimeException('请刷新后重试');
            self::combinedRules($after['deny'],$this->riskStatus($node)['entries']??[]);
            $before=$this->guard($node);
            if ($before===$after) return;
            $this->query('INSERT OR REPLACE INTO cn_guard VALUES(?,?,?)',[$node,json_encode($after['deny']),(int)$after['smtp']]);
            $this->log(compact('node','before','after')+['service'=>0],'guard',"admin/$admin");
        });
    }

    public function sources(int $service,int $owner):array
    {
        $r=$this->query("SELECT nets FROM cn_sources JOIN cn_leases USING(service)
            WHERE service=? AND owner=? AND state!='retired'",[$service,$owner])[0]??null;
        return $r?json_decode($r['nets'],true,32,JSON_THROW_ON_ERROR):[];
    }

    public function setSources(int $service,int $owner,int $revision,string $text):void
    {
        $after=self::networks($text,16);
        $this->atomic(function() use($service,$owner,$revision,$after){
            $r=$this->get($service);
            if (!$r || $r['owner']!==$owner || $r['state']!=='active' ||
                $revision!==$this->syncState($r['node'])['revision']) throw new RuntimeException('Invalid service or revision');
            $before=$this->sources($service,$owner);
            if ($before===$after) return;
            $this->query('INSERT OR REPLACE INTO cn_sources VALUES(?,?)',[$service,json_encode($after)]);
            $this->endIngressCheck($r['node'],$service,'source policy changed');
            $this->log($r+compact('before','after'),'ssh-sources',"client/$owner");
        });
    }
}
