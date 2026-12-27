<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Registry
{
    private function loadRegistry():void
    {
        foreach ($this->query('SELECT node,layout FROM cn_registry ORDER BY node') as $row) {
            $id=$row['node'];
            if (isset($this->nodes[$id])) throw new RuntimeException('Duplicate static and registered node');
            $this->nodes[$id]=json_decode($row['layout'],true,32,JSON_THROW_ON_ERROR);
        }
    }

    public function pendingNodes():array
    {
        return array_keys(array_filter(array_diff_key($this->deployments,$this->nodes),
            static fn($d)=>is_array($d) && isset($d['enroll'])));
    }

    public function registration(string $id,array $input):array
    {
        $this->enforceInventory();
        if (!in_array($id,$this->pendingNodes(),true)) throw new RuntimeException('未找到待登记的部署配置');
        $profile=$this->deployment($id);
        self::validateTiming($profile,300);
        $n=[];
        foreach (['server','products','subnet','ingress','egress'] as $key)
            $n[$key]=self::parseValue($key,$profile['enroll'][$key]??null);
        foreach (['start','sshStart','size','slots','reserved','quarantineHours'] as $key)
            $n[$key]=self::parseValue($key,$input[$key]??null);
        $n+=array_intersect_key($profile['enroll'],array_flip(['echoPeers','allowFallback','slotEgress','extraIngress','slotsPerIngress','dedicatedProducts']));
        $this->uniqueNodes($this->nodes+[$id=>$n]);
        foreach ($this->nodes as $other) {
            if (array_intersect([$other['ingress'],$other['egress']],[$n['ingress'],$n['egress']]))
                throw new RuntimeException('与现有节点公网地址冲突');
            if (!$this->inventoryPath && $other['server']===$n['server'] && array_intersect($n['products'],$other['products']))
                throw new RuntimeException('共享产品需要可信清单');
        }
        if ($this->inventoryPath) {
            $proof=dirname($this->inventoryPath).'/preflight-'.$id.'.json';
            $doc=$this->readInventory($proof,$this->nodes+[$id=>$n]);
            if (!empty($doc['issues']) || ($doc['guestCounts'][$id]??null)!==0)
                throw new RuntimeException('请先确认待登记节点为空且采集无异常');
        }
        $capacity=iterator_count($this->blocks($n));
        if (!$capacity) throw new RuntimeException('保留端口已占满全部分配组');
        return ['node'=>$id,'layout'=>$n,'capacity'=>$capacity,'generation'=>$this->generation,
            'deployment'=>hash('sha256',json_encode($profile,JSON_THROW_ON_ERROR))];
    }

    public function registerNode(array $preview,int $admin):void
    {
        if ($admin<1) throw new RuntimeException('缺少管理员');
        $id=$preview['node'];
        $n=$preview['layout'];
        $this->atomic(function() use($id,$n,$preview,$admin){
            if ($this->registration($id,$n)!==$preview) throw new RuntimeException('节点配置已变化，请重新预览');
            if ($this->inventoryPath) {
                $prior=$this->readInventory($this->inventoryPath,$this->nodes);
                if (isset($prior['guestCounts'][$id]) || in_array($id,array_column($prior['services'],'node'),true))
                    throw new RuntimeException('当前清单已包含候选节点');
                $this->query('DELETE FROM cn_handoff');
                $this->query('INSERT INTO cn_handoff VALUES(?,?,?,?)',[$id,$prior['_hash'],
                    PlacementConfig::digest($this->nodes+[$id=>$n]),time()]);
            }
            $this->query('INSERT INTO cn_registry VALUES(?,?,?,?)',[$id,json_encode($n,JSON_THROW_ON_ERROR),time(),$admin]);
            $layout=$n;
            unset($layout['products']);
            ksort($layout);
            $this->query('INSERT INTO cn_nodes VALUES(?,?)',[$id,json_encode($layout,JSON_THROW_ON_ERROR)]);
            $this->query('INSERT INTO cn_sync(node) VALUES(?)',[$id]);
            $this->query('INSERT INTO cn_maintenance(node,paused,reason,admin,at) VALUES(?,1,?,?,?)',
                [$id,'新节点等待部署验收',$admin,time()]);
            $this->query('INSERT INTO cn_events(at,service,action,actor,snapshot) VALUES(?,?,?,?,?)',
                [time(),0,'register-node',"admin/$admin",json_encode($preview,JSON_THROW_ON_ERROR)]);
        });
        $this->nodes[$id]=$n;
        $this->generation++;
    }
}
