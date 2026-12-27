<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Policy
{
    public const FIELDS = [
        'guestSSH'=>['客户 SSH 内部端口',1,65535,22],
        'maxMaps'=>['每户自定义映射上限',0,64,64],
        'quarantineHours'=>['回收隔离（小时）',1,65535,72],
        'receiptTTL'=>['回执有效期（秒）',60,3600,300],
        'salesLimit'=>['可用端口组数上限',0,253,50],
    ];

    public function policy(string $id): array
    {
        if (!isset($this->nodes[$id])) throw new RuntimeException('节点不存在');
        $row=$this->query('SELECT data FROM cn_policy WHERE node=?',[$id]);
        if ($row) return json_decode($row[0]['data'],true,32,JSON_THROW_ON_ERROR);
        $n=$this->nodes[$id];
        return ['guestSSH'=>22,'maxMaps'=>64,'quarantineHours'=>$n['quarantineHours'],
                'receiptTTL'=>300,'salesLimit'=>$n['slots'],'protocol'=>'both','custom'=>true];
    }

    public function configure(string $id,int $revision,array $values,int $admin): void
    {
        $this->atomic(function() use($id,$revision,$values,$admin){
            $this->checkReservations($id);
            if ($admin<1 || $this->syncState($id)['revision']!==$revision)
                throw new RuntimeException('版本已变更，请刷新后重新核对');
            $prior=$this->policy($id);
            $new=[];
            foreach (self::FIELDS as $k=>[$label,$min,$max]) {
                if ($k==='salesLimit') $max=$this->nodes[$id]['slots'];
                $x=$values[$k]??null;
                if ((!is_string($x)&&!is_int($x)) || !preg_match('/^(0|[1-9][0-9]{0,4})$/D',(string)$x) ||
                    (int)$x<$min || (int)$x>$max) throw new RuntimeException("$label 范围 {$min}–{$max}");
                $new[$k]=(int)$x;
            }
            if (!in_array($values['protocol']??null,['tcp','udp','both'],true) ||
                !in_array($values['custom']??null,['0','1'],true)) throw new RuntimeException('协议或自定义开关无效');
            $new['protocol']=$values['protocol'];
            $new['custom']=$values['custom']==='1';
            self::validateTiming($this->deployment($id),$new['receiptTTL']);
            if ($prior===$new) return;
            $leases=$this->query("SELECT * FROM cn_leases WHERE node=? AND state!='retired'",[$id]);
            if ($leases && ($prior['guestSSH']!==$new['guestSSH'] || $prior['protocol']!==$new['protocol']))
                throw new RuntimeException('仍有在用或已暂停服务，禁止直接改变 SSH 目标或业务协议');
            foreach ($leases as $r) {
                $count=count(json_decode($r['overrides'],true,512,JSON_THROW_ON_ERROR));
                if ($count>$new['maxMaps'] || (!$new['custom'] && $count))
                    throw new RuntimeException('已有自定义规则超出新策略，请先迁移');
            }
            $this->query('INSERT OR REPLACE INTO cn_policy VALUES (?,?)',[$id,json_encode($new)]);
            $this->log(['service'=>0,'node'=>$id,'before'=>$prior,'after'=>$new],'policy',"admin/$admin");
        });
    }

    public function policyChanges(string $node): array
    {
        return $this->query("SELECT at,actor,snapshot FROM cn_events WHERE action='policy'
            AND json_extract(snapshot,'$.node')=? ORDER BY id DESC LIMIT 10",[$node]);
    }
}
