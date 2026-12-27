<?php
declare(strict_types=1);
namespace CloudNAT;
use RuntimeException;

trait Reservations
{
    private function reservations(string $node):array
    {
        return $this->query('SELECT *,0 AS moving FROM cn_reservations WHERE node=? AND expires>?
            UNION ALL SELECT service,owner,product,server,node,slot,ipv6,expires,1 AS moving FROM cn_moves
            WHERE node=? AND expires>?
            UNION ALL SELECT 0,0,0,0,node,slot,0,expires,2 FROM cn_move_cooldown WHERE node=?
            ORDER BY expires',[$node,time(),$node,time(),$node]);
    }

    private function checkReservations(string $node):void
    {
        if ($this->reservations($node)) throw new RuntimeException('存在开通预留，请等待完成或到期后重试');
    }

    private function reservationEvent(array $r,string $event):void
    {
        $this->query('INSERT INTO cn_events(at,service,action,actor,snapshot) VALUES(?,?,?,?,?)',
            [time(),$r['service'],$event,'whmcs',json_encode($r,JSON_THROW_ON_ERROR)]);
    }

    private function dropReservation(array $r,string $event):void
    {
        $this->query('DELETE FROM cn_reservations WHERE service=?',[$r['service']]);
        $this->reservationEvent($r,$event);
    }

    private function expireReservations():void
    {
        foreach ($this->query('SELECT * FROM cn_reservations WHERE expires<=?',[time()]) as $r)
            $this->dropReservation($r,'reservation-expired');
    }

    public function releaseReservation(int $service,int $owner,?int $attempt=null):void
    {
        $this->atomic(function() use($service,$owner,$attempt){
            if ($attempt!==null) {
                $last=$this->query("SELECT max(id) AS id FROM cn_events WHERE service=? AND action='reserve-order'",[$service])[0];
                if ($last['id']!==$attempt) return;
            }
            $r=$this->query('SELECT * FROM cn_reservations WHERE service=? AND owner=?',[$service,$owner])[0]??null;
            if ($r) $this->dropReservation($r,'reservation-released');
        });
    }

    private function paidProof(object $s):?array
    {
        $stored=$this->query('SELECT * FROM cn_order_proof WHERE service=?',[(int)$s->id])[0]??null;
        if (!$stored && !Billing::required((int)$s->packageid)) return null;
        $proof=Billing::verify($s);
        if ($stored && ($stored['owner']!==(int)$s->userid || $stored['order_id']!==$proof['order_id']
            || $stored['invoice_id']!==$proof['invoice_id'])) throw new RuntimeException('Initial invoice identity changed');
        return $proof;
    }

    public function reserveOrder(object $s,int $ttl=900):array
    {
        return $this->atomic(function() use($s,$ttl){
            $this->enforceInventory();
            $this->expireReservations();
            $service=(int)$s->id;
            $owner=(int)$s->userid;
            $product=(int)$s->packageid;
            $server=(int)$s->server;
            if (min($service,$owner,$server,$product)<1 || $ttl<60 || $ttl>3600 ||
                !in_array($s->domainstatus??null,['Pending','Active'],true) || $this->get($service))
                throw new RuntimeException('Invalid reservation request');
            $nodes=array_filter($this->nodes,fn($n)=>$n['server']===$server && in_array($product,$n['products'],true));
            if (count($nodes)!==1) throw new RuntimeException('Reservation requires one matching node');
            $node=array_key_first($nodes);
            $n=$nodes[$node];
            if ($this->maintenance($node)['paused']) throw new NodePaused($node);
            if ($this->inventoryPath) {
                $doc=$this->readInventory($this->inventoryPath);
                if (isset($doc['services'][$service]) || isset($doc['issues'][$service]))
                    throw new RuntimeException('Service already observed by inventory');
            }
            $old=$this->query('SELECT * FROM cn_reservations WHERE service=?',[$service])[0]??null;
            if ($old) {
                foreach (compact('owner','product','server','node') as $key=>$v)
                    if ($old[$key]!==$v) throw new RuntimeException('Reservation identity conflict');
                throw new RuntimeException('Provisioning already in progress');
            }
            $plan=$this->planFor($node,$product);
            $taken=array_column($this->query('SELECT slot FROM cn_leases WHERE node=?',[$node]),'slot');
            $taken=array_merge($taken,array_column($this->reservations($node),'slot'));
            if (count($taken)>=$this->policy($node)['salesLimit'] ||
                !$this->remaining($node,$product,$plan,1,$this->addressPool($node)['free']))
                throw new RuntimeException('Reservation capacity exhausted');
            foreach ($this->blocks($n) as $slot=>$_) {
                if (!self::acceptsSlot($n,$product,$slot) || in_array($slot,$taken,true)) continue;
                $ipv6=$plan['ipv6'];
                $expires=time()+$ttl;
                $r=compact('service','owner','product','server','node','slot','ipv6','expires');
                $this->query('INSERT INTO cn_reservations VALUES(?,?,?,?,?,?,?,?)',array_values($r));
                $proof=$this->paidProof($s);
                if ($proof) $this->query('INSERT OR IGNORE INTO cn_order_proof VALUES(?,?,?,?)',
                    [$service,$owner,$proof['order_id'],$proof['invoice_id']]);
                $this->reservationEvent($r+($proof??[]),'reserve-order');
                $r['attempt']=(int)$this->db->lastInsertId();
                return $r;
            }
            throw new RuntimeException('No available port blocks');
        });
    }
}
