<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait RiskDNS
{
    public function riskStatus(string $node):array
    {
        $row=$this->query('SELECT * FROM cn_risk_dns WHERE node=?',[$node])[0]??null;
        if (!$row) return [];
        $row['entries']=json_decode($row['entries'],true,16,JSON_THROW_ON_ERROR);
        return $row;
    }

    private static function riskRanges(string $text,int $limit,bool $approved=false):array
    {
        if (strlen($text)>$limit*64) throw new RuntimeException('Risk list too long');
        $ranges=[];
        foreach (preg_split('/[\s,]+/',trim($text),-1,PREG_SPLIT_NO_EMPTY) as $item) {
            if (!str_contains($item,':')) {
                [$range]=self::networks($item,1);
                if ($approved && (int)explode('/',$range)[1]<24)
                    throw new RuntimeException('IPv4 approval must be /24 or narrower');
            } else {
                [$base,$bits]=array_pad(explode('/',$item,2),2,'128');
                if (!filter_var($base,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6) ||
                    !preg_match('/^[1-9][0-9]{0,2}$/D',$bits) || (int)$bits>128 ||
                    ($approved && (int)$bits<64)) throw new RuntimeException('Invalid IPv6 approval');
                $raw=inet_pton($base);
                if (($raw & self::prefixMask((int)$bits,16))!==$raw) throw new RuntimeException('Noncanonical IPv6 network');
                $range=inet_ntop($raw).'/'.$bits;
            }
            $ranges[$range]=true;
        }
        if (count($ranges)>$limit) throw new RuntimeException('Too many networks');
        return array_keys($ranges);
    }

    private static function prefixMask(int $bits,int $bytes):string
    {
        $full=intdiv($bits,8);
        $tail=$bits%8;
        return str_pad(str_repeat(chr(255),$full).($tail?chr(256-(1<<(8-$tail))):''),$bytes,chr(0));
    }

    private static function containsAddress(array $ranges,string $ip):bool
    {
        $raw=inet_pton($ip);
        foreach ($ranges as $range) {
            [$base,$bits]=explode('/',$range);
            $net=inet_pton($base);
            if (strlen($raw)===strlen($net) && ($raw & self::prefixMask((int)$bits,strlen($net)))===$net) return true;
        }
        return false;
    }

    private function localPrefixes():array
    {
        $ranges=[];
        foreach ($this->deployments as $profile)
            if (!empty($profile['routed6'])) $ranges[]=self::riskRanges($profile['routed6'],1)[0];
        return $ranges;
    }

    private static function combinedRules(array $manual,array $entries):array
    {
        $all=$manual;
        foreach ($entries as $ip=>$record)
            if (!self::containsAddress($manual,$ip)) $all[]=$ip.(str_contains($ip,':')?'/128':'/32');
        if (count($all)>512) throw new RuntimeException('Combined blacklist exceeds 512 rules');
        sort($all,SORT_STRING);
        return $all;
    }

    private function pruneRisk(string $node):void
    {
        $row=$this->riskStatus($node);
        if (!$row || !$row['entries']) return;
        $before=$row['entries'];
        $after=[];
        $local=array_merge(array_column($this->nodes,'ingress'),array_column($this->nodes,'egress'),...array_values(array_column($this->nodes,'slotEgress')),...array_values(array_column($this->nodes,'extraIngress')));
        foreach ($this->nodes as $config) array_push($local,...($config['echoPeers']??[]));
        $local6=$this->localPrefixes();
        $at=time();
        foreach ($before as $ip=>$owners) {
            if (in_array($ip,$local,true) || self::containsAddress($local6,$ip)) continue;
            $valid=array_filter($owners,static fn($until)=>$until>$at);
            if ($valid) $after[$ip]=$valid;
        }
        if ($before===$after) return;
        $this->query('UPDATE cn_risk_dns SET entries=? WHERE node=?',[json_encode($after,JSON_THROW_ON_ERROR),$node]);
        if (array_keys($before)!==array_keys($after))
            $this->log(['node'=>$node,'service'=>0,'before'=>array_keys($before),'after'=>array_keys($after)],'dns-expire','timer');
    }

    public function refreshRisk(string $node,array $cfg,callable $resolve):array
    {
        if (!isset($this->nodes[$node]) || !is_bool($cfg['enabled']??null))
            throw new RuntimeException('Invalid risk settings');
        $domains=$cfg['enabled']?($cfg['domains']??null):[];
        if (!is_array($domains) || count($domains)>64 || ($cfg['enabled'] && !$domains))
            throw new RuntimeException('Expected 1 to 64 risk domains');
        $protect=array_merge(self::riskRanges($cfg['protect']??'',512),$this->localPrefixes());
        foreach ($this->nodes as $n) {
            $protect[]=$n['ingress'].'/32';
            $protect[]=$n['egress'].'/32';
            foreach (array_merge($n['extraIngress']??[],$n['slotEgress']??[],$n['echoPeers']??[]) as $ip) $protect[]=$ip.'/32';
        }
        $old=$this->riskStatus($node);
        $before=$old['entries']??[];
        $now=time();
        $next=[];
        $failed=[];
        foreach ($domains as $host=>$allowed) {
            if (!is_string($host) || !str_contains($host,'.') || strtolower($host)!==$host ||
                !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || filter_var($host,FILTER_VALIDATE_IP))
                throw new RuntimeException('Invalid risk hostname');
            $ranges=self::riskRanges($allowed,32,true);
            if (!$ranges) throw new RuntimeException('Approved endpoint networks required');
            $families=[];
            foreach ($ranges as $range) $families[str_contains($range,':')?6:4]=true;
            if (isset($families[6]) && empty($this->deployments[$node]['routed6']))
                throw new RuntimeException('IPv6 risk rules require a routed IPv6 node');
            foreach (array_keys($families) as $family) {
                $records=$resolve($host,$family);
                if (!is_array($records) || !$records) $failed[$host]='no-answer-v'.$family;
                foreach (is_array($records)?$records:[] as $rr) {
                    $ip=$rr[$family===6?'ipv6':'ip']??'';
                    $valid=is_string($ip) && filter_var($ip,FILTER_VALIDATE_IP,($family===6?FILTER_FLAG_IPV6:FILTER_FLAG_IPV4)
                        |FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE);
                    if (!$valid || ($family===6 && !self::containsAddress(['2000::/3'],$ip)) ||
                        self::containsAddress(['100.64.0.0/10','192.0.0.0/24','192.0.2.0/24','192.88.99.0/24',
                            '198.18.0.0/15','198.51.100.0/24','203.0.113.0/24','224.0.0.0/4','2001:db8::/32',
                            '2001::/23','2002::/16','3fff::/20'],$ip) ||
                        !self::containsAddress($ranges,$ip) || self::containsAddress($protect,$ip)) {
                        $failed[$host]='unapproved-address-v'.$family;
                        continue;
                    }
                    $ip=inet_ntop(inet_pton($ip));
                    $next[$ip][$host]=$now+max(120,min(3600,(int)($rr['ttl']??0)+60));
                }
            }
            foreach ($before as $ip=>$owners) {
                $expires=$owners[$host]??0;
                if ($expires>$now && self::containsAddress($ranges,$ip) && !self::containsAddress($protect,$ip))
                    $next[$ip][$host]=max($expires,$next[$ip][$host]??0);
            }
        }
        ksort($next);
        return $this->atomic(function() use($node,$old,$before,$next,$failed,$now,$cfg){
            if ($this->riskStatus($node)!==$old) throw new RuntimeException('Concurrent refresh');
            $manual=$this->guard($node)['deny'];
            $after=self::combinedRules($manual,$next);
            $changed=$after!==self::combinedRules($manual,$before);
            $this->query('INSERT OR REPLACE INTO cn_risk_dns(node,entries,checked,errors,enabled) VALUES(?,?,?,?,?)',
                [$node,json_encode($next,JSON_THROW_ON_ERROR),$now,json_encode($failed,JSON_THROW_ON_ERROR),(int)$cfg['enabled']]);
            if ($changed) $this->log(['node'=>$node,'service'=>0,'before'=>array_keys($before),'after'=>array_keys($next)],'dns-guard','timer');
            $this->condition($node,'risk-dns',(bool)$failed,implode(', ',array_keys($failed)));
            return ['node'=>$node,'addresses'=>count($next),'changed'=>$changed,'errors'=>$failed];
        });
    }
}
