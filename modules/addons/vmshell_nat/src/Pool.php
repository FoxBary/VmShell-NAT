<?php
declare(strict_types=1);
namespace CloudNAT;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__.'/AdminAccess.php';
require_once __DIR__.'/Maintenance.php';
require_once __DIR__.'/Trace.php';
require_once __DIR__.'/Policy.php';
require_once __DIR__.'/Profiles.php';
require_once __DIR__.'/Inventory.php';
require_once __DIR__.'/IPv6.php';
require_once __DIR__.'/Plans.php';
require_once __DIR__.'/Jobs.php';
require_once __DIR__.'/Security.php';
require_once __DIR__.'/Metrics.php';
require_once __DIR__.'/Notices.php';
require_once __DIR__.'/Traffic.php';
require_once __DIR__.'/Registry.php';
require_once __DIR__.'/Reservations.php';
require_once __DIR__.'/Billing.php';
require_once __DIR__.'/Topups.php';
require_once __DIR__.'/Upgrades.php';
require_once __DIR__.'/UpgradeIPv6.php';
require_once __DIR__.'/RiskDNS.php';
require_once __DIR__.'/OutletHealth.php';
require_once __DIR__.'/Reachability.php';
require_once __DIR__.'/Migration.php';
final class Pool
{
    use UpgradeIPv6, Upgrades, Migration, Reachability, OutletHealth, RiskDNS, Topups, Reservations, Registry, Maintenance, Trace, AdminAudit, Policy, Profiles, Inventory, IPv6, Plans, Jobs, Security, Metrics, Notices, Traffic;
    private PDO $db;
    private array $nodes;

    public function __construct(string $path, array $nodes, array $deployments=[],private ?string $inventoryPath=null)
    {
        $this->nodes = $nodes;
        $this->deployments=$deployments;
        $this->uniqueNodes($nodes);
        // SQLite creates the lease file on first open. Restore the WHMCS process mask immediately.
        $mask=umask(0077);
        try {
            $this->db = new PDO("sqlite:$path", null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]);
        } finally {
            umask($mask);
        }
        $this->db->exec("PRAGMA busy_timeout=10000;
        CREATE TABLE IF NOT EXISTS cn_agent(node TEXT PRIMARY KEY,version TEXT,closed_ports INTEGER,at INTEGER);
        CREATE TABLE IF NOT EXISTS cn_echo(node TEXT,ip TEXT,at INTEGER,sample INTEGER,score INTEGER,streak INTEGER,manual INTEGER,changed INTEGER,PRIMARY KEY(node,ip));
        CREATE TABLE IF NOT EXISTS cn_fallback(node TEXT,ip TEXT,PRIMARY KEY(node,ip));
        CREATE TABLE IF NOT EXISTS cn_admin_log(id INTEGER PRIMARY KEY,at INTEGER NOT NULL,admin INTEGER NOT NULL,
            role TEXT NOT NULL,action TEXT NOT NULL,target TEXT NOT NULL,result TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_profiles(id INTEGER PRIMARY KEY,node TEXT,at INTEGER,admin INTEGER,revision INTEGER,before_json TEXT,after_json TEXT);
        CREATE TABLE IF NOT EXISTS cn_fence(node TEXT PRIMARY KEY);
        CREATE TABLE IF NOT EXISTS cn_inventory_required(id INTEGER PRIMARY KEY CHECK(id=1));
        CREATE TABLE IF NOT EXISTS cn_handoff(node TEXT PRIMARY KEY, prior_hash TEXT NOT NULL, next_digest TEXT NOT NULL, started INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_order_proof(service INTEGER PRIMARY KEY,owner INTEGER,order_id INTEGER,invoice_id INTEGER);
        CREATE TABLE IF NOT EXISTS cn_move_stage(service INTEGER PRIMARY KEY,plan TEXT);
        CREATE TABLE IF NOT EXISTS cn_move_cooldown(id INTEGER PRIMARY KEY AUTOINCREMENT,node TEXT,slot INTEGER,ip TEXT,expires INTEGER,UNIQUE(node,slot),UNIQUE(node,ip));
        CREATE TABLE IF NOT EXISTS cn_moves(service INTEGER PRIMARY KEY,owner INTEGER,product INTEGER,server INTEGER,node TEXT,slot INTEGER,ipv6 INTEGER,expires INTEGER,digest TEXT,UNIQUE(node,slot));
        CREATE TABLE IF NOT EXISTS cn_reservations(service INTEGER PRIMARY KEY,owner INTEGER,product INTEGER,server INTEGER,node TEXT,slot INTEGER,ipv6 INTEGER,expires INTEGER,UNIQUE(node,slot));
        CREATE TABLE IF NOT EXISTS cn_registry(node TEXT PRIMARY KEY,layout TEXT NOT NULL,at INTEGER NOT NULL,admin INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_nodes(node TEXT PRIMARY KEY, layout TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_leases(
            service INTEGER PRIMARY KEY, owner INTEGER NOT NULL, node TEXT NOT NULL,
            ip TEXT NOT NULL, slot INTEGER NOT NULL, ssh INTEGER NOT NULL, first INTEGER NOT NULL,
            last INTEGER NOT NULL, state TEXT NOT NULL, release_at INTEGER, overrides TEXT NOT NULL DEFAULT '[]',
            UNIQUE(node,slot), UNIQUE(node,ip));
        CREATE TABLE IF NOT EXISTS cn_notices(id INTEGER PRIMARY KEY,event TEXT UNIQUE,kind TEXT,owner INTEGER,service INTEGER,details TEXT,created INTEGER,due INTEGER,state TEXT,attempts INTEGER DEFAULT 0);
        CREATE INDEX IF NOT EXISTS cn_mail_due ON cn_notices(state,due);
        CREATE TABLE IF NOT EXISTS cn_ingress_due(service INTEGER PRIMARY KEY,attempt INTEGER,status TEXT);
        CREATE TABLE IF NOT EXISTS cn_ingress_check(service INTEGER PRIMARY KEY,owner INTEGER,node TEXT,source TEXT,
            port INTEGER,guest TEXT,revision INTEGER,checked INTEGER,ms INTEGER,failures INTEGER);
        CREATE TABLE IF NOT EXISTS cn_alerts(id INTEGER PRIMARY KEY,node TEXT,kind TEXT,opened INTEGER,last_seen INTEGER,closed INTEGER,detail TEXT);
        CREATE UNIQUE INDEX IF NOT EXISTS cn_open_alert ON cn_alerts(node,kind) WHERE closed IS NULL;
        CREATE TABLE IF NOT EXISTS cn_metrics(node TEXT,at INTEGER,data TEXT NOT NULL,PRIMARY KEY(node,at));
        CREATE TABLE IF NOT EXISTS cn_risk_dns(node TEXT PRIMARY KEY,entries TEXT,checked INTEGER,errors TEXT,enabled INTEGER);
        CREATE TABLE IF NOT EXISTS cn_guard(node TEXT PRIMARY KEY,deny TEXT NOT NULL,smtp INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_sources(service INTEGER PRIMARY KEY,nets TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_plans(node TEXT,product INTEGER,data TEXT NOT NULL,PRIMARY KEY(node,product));
        CREATE TABLE IF NOT EXISTS cn_subscription(service INTEGER PRIMARY KEY,product INTEGER NOT NULL,data TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_v6_policy(node TEXT PRIMARY KEY,quota INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_v6(address TEXT PRIMARY KEY,node TEXT NOT NULL,service INTEGER);
        CREATE INDEX IF NOT EXISTS cn_v6_owner ON cn_v6(service,node);
        CREATE TABLE IF NOT EXISTS cn_identity_hold(service INTEGER PRIMARY KEY,revision INTEGER NOT NULL,reason TEXT NOT NULL,approved_job INTEGER);
        CREATE TABLE IF NOT EXISTS cn_vm(service INTEGER PRIMARY KEY,server INTEGER,vmid TEXT,UNIQUE(server,vmid));
        CREATE TABLE IF NOT EXISTS cn_policy(node TEXT PRIMARY KEY,data TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS cn_sync(
            node TEXT PRIMARY KEY, revision INTEGER NOT NULL DEFAULT 1,
            acknowledged INTEGER NOT NULL DEFAULT 0, ack_at INTEGER, digest TEXT, error TEXT);
        CREATE TABLE IF NOT EXISTS cn_events(
            id INTEGER PRIMARY KEY, at INTEGER, service INTEGER, action TEXT, actor TEXT, snapshot TEXT);
        CREATE INDEX IF NOT EXISTS cn_epoch_history ON cn_events(service,action,id);");
        $this->jobSchema();
        $this->maintenanceSchema();
        $this->trafficSchema();
        $this->traceSchema();
        $this->atomic(function () {
            if ($this->inventoryPath!==null || $this->query('SELECT 1 FROM cn_vm LIMIT 1'))
                $this->query('INSERT OR IGNORE INTO cn_inventory_required VALUES(1)');
            $this->loadRegistry();
            foreach ($this->query('SELECT * FROM cn_nodes') as $row) {
                $id = $row['node'];
                if (!isset($this->nodes[$id]) || $this->layout($id) !== $row['layout'])
                    throw new RuntimeException("Node layout changed: $id. Migrate leases first.");
            }
            foreach ($this->nodes as $id => $n)
                $this->query('INSERT OR IGNORE INTO cn_sync(node) VALUES (?)',[$id]);
            foreach ($this->nodes as $id => $n)
                $this->query('INSERT OR IGNORE INTO cn_nodes VALUES (?,?)', [$id,$this->layout($id)]);
            $this->loadProfiles();
        });
    }

    private function layout(string $id): string
    {
        $layout = $this->nodes[$id];
        unset($layout['products']);
        ksort($layout);
        return json_encode($layout, JSON_THROW_ON_ERROR);
    }

    public function inlet(string $node,int $slot):string
    {
        $n=$this->nodes[$node]??throw new RuntimeException('Unknown node');
        if ($slot<0 || $slot>=$n['slots']) throw new RuntimeException('Invalid slot');
        $bank=intdiv($slot,$n['slotsPerIngress']??$n['slots']);
        return $bank?$n['extraIngress'][$bank-1]:$n['ingress'];
    }

    private static function validate(string $id, array $n): void
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,30}$/D',$id)) throw new RuntimeException('Invalid node ID');
        foreach (['server','sshStart','size','start','slots','quarantineHours'] as $k)
            if (!is_int($n[$k] ?? null) || $n[$k] < 1 || $n[$k] > 65535) throw new RuntimeException("Invalid $k");
        $width=$n['slots'];
        if (array_key_exists('slotsPerIngress',$n) || array_key_exists('extraIngress',$n)) {
            $width=$n['slotsPerIngress']??null;
            $extra=$n['extraIngress']??null;
            if (!is_int($width) || $width<1 || $width>=$n['slots'] || !is_array($extra) ||
                !array_is_list($extra) || count($extra)!==intdiv($n['slots']-1,$width))
                throw new RuntimeException('Invalid ingress bank layout');
            foreach ($extra as $addr)
                if (!is_string($addr) || !filter_var($addr,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
                    ip2long($addr)<16777216 || ip2long($addr)>=3758096384 || in_array(ip2long($addr)>>24,[127],true) ||
                    (ip2long($addr)>>16)===0xa9fe) throw new RuntimeException('Invalid extra ingress');
        }
        foreach (['ingress','egress'] as $k)
            if (!filter_var($n[$k] ?? '', FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) throw new RuntimeException("Invalid $k");
        $prefix = explode('/',$n['subnet'] ?? '')[0];
        if (!filter_var($prefix,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
            !preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.).*\.0\/24$/D',$n['subnet']) ||
            $n['ingress']===$n['egress'] || empty($n['products']) || !is_array($n['products']) ||
            !is_array($n['reserved'] ?? null) || $n['slots']>253 ||
            $n['sshStart']<1024 || $n['sshStart']+$width>$n['start'] ||
            $n['start']+$width*$n['size']>65536) throw new RuntimeException('Invalid address or port layout');
        foreach ($n['reserved'] as $port)
            if (!is_int($port) || $port<1 || $port>65535) throw new RuntimeException('Invalid reserved port');
    }

    private function query(string $sql,array $args=[]): array
    {
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q->columnCount() ? $q->fetchAll() : [];
    }

    private function atomic(callable $work)
    {
        if ($this->inJob) return $work();
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($this->generation>=0 && $this->generation!==$this->generation()) throw new RuntimeException('刷新节点配置后重试');
            $result=$work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function get(int $service): ?array
    {
        return $this->query('SELECT * FROM cn_leases WHERE service=?',[$service])[0] ?? null;
    }

    public function all(): array { return $this->query('SELECT * FROM cn_leases ORDER BY node,slot'); }
    public function history(): array { return $this->query('SELECT * FROM cn_events ORDER BY id DESC LIMIT 100'); }
    public function nodes(): array { return $this->nodes; }

    private function log(array $lease,string $action,string $actor): array
    {
        if ($action==='allocate' || $action==='reclaim') {
            $snapshot=$lease+['ipv6'=>array_column($this->query('SELECT address FROM cn_v6 WHERE service=?',[$lease['service']]),'address')];
        }
        $this->query('INSERT INTO cn_events(at,service,action,actor,snapshot) VALUES(?,?,?,?,?)',
            [time(),$lease['service'],$action,$actor,json_encode($snapshot??$lease,JSON_THROW_ON_ERROR)]);
        $this->query("UPDATE cn_sync SET revision=revision+1,digest=NULL WHERE node=?",[$lease['node']]);
        if (in_array($action,['map','ssh-sources'],true)) {
            $rev=$this->syncState($lease['node'])['revision'];
            $this->notice("config/{$lease['node']}/$rev",$action,['service'=>$lease['service'],'revision'=>$rev],$lease['owner'],$lease['service']);
        }
        return $lease;
    }

    public function reclaim(): int
    {
        return $this->atomic(function(){
            $this->expireReservations();
            $this->expireMoves();
            $rows=$this->query("SELECT l.* FROM cn_leases l JOIN cn_sync s ON l.node=s.node
                WHERE l.state='retired' AND l.release_at<=? AND s.acknowledged=s.revision AND s.ack_at IS NOT NULL",[time()]);
            $rows=array_filter($rows,fn($r)=>$this->syncState($r['node'])['ack_at']>=time()-$this->policy($r['node'])['receiptTTL']);
            foreach ($rows as $r) {
                $this->endMonthlyTopups($r);
                $this->log($r,'reclaim','cron');
                $this->query('UPDATE cn_v6 SET service=NULL WHERE service=?',[$r['service']]);
                $this->query('DELETE FROM cn_sources WHERE service=?',[$r['service']]);
                $this->query('DELETE FROM cn_applied_cap WHERE service=?',[$r['service']]);
                $this->query('DELETE FROM cn_throttle WHERE service=?',[$r['service']]);
                $this->query('UPDATE cn_upgrades SET revoked=? WHERE service=? AND revoked IS NULL',[time(),$r['service']]);
                $this->query('DELETE FROM cn_subscription WHERE service=?',[$r['service']]);
                $this->query('DELETE FROM cn_vm WHERE service=?',[$r['service']]);
                $this->query('DELETE FROM cn_leases WHERE service=?',[$r['service']]);
            }
            return count($rows);
        });
    }

    public function provision(int $server,int $product,int $service,int $owner,string $ip): ?array
    {
        $placement=$this->placement($server,$product,$service,$owner,$ip);
        if (!$placement) return null;
        [$id,$vmid]=$placement;
        $n=$this->nodes[$id];
        $offset=ip2long($ip)-ip2long(explode('/',$n['subnet'])[0]);
        if ($service<=0 || $owner<=0 || !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
            $offset<2 || $offset>254) throw new RuntimeException('Invalid service or guest IP');
        return $this->atomic(function() use($id,$service,$owner,$ip,$n,$server,$vmid,$product){
            $this->enforceInventory();
            if (!$this->get($service) && $this->maintenance($id)['paused']) throw new NodePaused($id);
            $bound=$this->query('SELECT * FROM cn_vm WHERE service=?',[$service])[0]??null;
            if ($bound && ($bound['server']!=$server || $bound['vmid']!==$vmid))
                throw new RuntimeException('VM identity conflict');
            if (!$bound && $vmid!==null)
                $this->query('INSERT INTO cn_vm VALUES (?,?,?)',[$service,$server,$vmid]);
            $old=$this->get($service);
            if ($old) {
                if (($this->subscription($service)['product']??$product)!==$product || $old['node']!==$id || $old['owner']!=$owner || $old['ip']!==$ip || $old['state']==='retired')
                    throw new RuntimeException('Service identity conflict');
                return $old;
            }
            if ($this->cooling($id,$ip)) throw new RuntimeException('Private address quarantined');
            $taken=array_column($this->query('SELECT slot FROM cn_leases WHERE node=?',[$id]),'slot');
            $proof=$this->paidProof((object)['id'=>$service,'userid'=>$owner,'packageid'=>$product,'server'=>$server]);
            if ($proof) $this->query('INSERT OR IGNORE INTO cn_order_proof VALUES(?,?,?,?)',
                [$service,$owner,$proof['order_id'],$proof['invoice_id']]);
            $this->expireReservations();
            $order=$this->query('SELECT * FROM cn_reservations WHERE service=?',[$service])[0]??null;
            if ($order) {
                if ($order['owner']!==$owner || $order['node']!==$id || $order['server']!==$server || $order['product']!==$product)
                    throw new RuntimeException('Reservation identity conflict');
                $this->dropReservation($order,'reservation-applied');
            }
            $taken=array_merge($taken,array_column($this->reservations($id),'slot'));
            if (count($taken)>=$this->policy($id)['salesLimit']) throw new RuntimeException('Sales limit reached');
            $plan=$this->planFor($id,$product);
            if (!$this->remaining($id,$product,$plan,1,$this->addressPool($id)['free']))
                throw new RuntimeException('套餐库存不足');
            foreach ($this->blocks($n) as $slot=>[$ssh,$first,$last]) {
                if (!self::acceptsSlot($n,$product,$slot) || ($order && $order['slot']!==$slot) || in_array($slot,$taken)) continue;
                $last=$first+$plan['ports']-1;
                $this->query('INSERT INTO cn_subscription VALUES(?,?,?)',[$service,$product,json_encode($plan,JSON_THROW_ON_ERROR)]);
                $this->query("INSERT INTO cn_leases(service,owner,node,ip,slot,ssh,first,last,state)
                    VALUES(?,?,?,?,?,?,?,?,'active')",[$service,$owner,$id,$ip,$slot,$ssh,$first,$last]);
                $this->reserveIPv6($id,$service,$plan['ipv6']);
                return $this->log($this->get($service),'allocate','whmcs');
            }
            throw new RuntimeException('No available port blocks');
        });
    }

    public function change(int $service,int $owner,string $state): ?array
    {
        return $this->atomic(function() use($service,$owner,$state){
            $r=$this->get($service);
            if (!$r) return null;
            if ($r['owner']!=$owner || !in_array($state,['active','suspended','retired'],true))
                throw new RuntimeException('Invalid transition');
            if ($this->query('SELECT service FROM cn_move_stage WHERE service=?',[$service]))
                throw new RuntimeException('Migration in progress');
            if ($state==='active') {
                if ($this->query('SELECT 1 FROM cn_identity_hold WHERE service=?',[$service]))
                    throw new RuntimeException('Identity isolation requires review');
                $this->requireBinding($service);
                if ($r['state']==='suspended') {
                    $product=$this->subscription($service)['product']??0;
                    $this->paidProof((object)['id'=>$service,'userid'=>$owner,'packageid'=>$product,
                        'server'=>$this->nodes[$r['node']]['server']]);
                }
            } else {
                if ($state==='retired') $this->query('DELETE FROM cn_identity_hold WHERE service=?',[$service]);
                else $this->query('UPDATE cn_identity_hold SET approved_job=NULL WHERE service=?',[$service]);
            }
            if ($state==='retired') $this->endMonthlyTopups($r);
            if ($r['state']===$state) return $r;
            if ($r['state']==='retired') throw new RuntimeException('Retired lease');
            $this->query('DELETE FROM cn_counters WHERE service=?',[$service]);
            $until=$state==='retired' ? time()+3600*$this->policy($r['node'])['quarantineHours'] : null;
            $this->query('UPDATE cn_leases SET state=?,release_at=? WHERE service=?',[$state,$until,$service]);
            if ($state!=='active') $this->endIngressCheck($r['node'],$service,$state);
            return $this->log($this->get($service),$state,'whmcs');
        });
    }

    public function map(int $service,int $owner,string $protocol,int $external,?int $internal,?int $revision=null):array
    {
        return $this->mappingChanges($service,$owner,[[$protocol,$external,$internal]],$revision,true);
    }

    public function batchMap(int $service,int $owner,string $text,int $revision,bool $commit=false):array
    {
        if (strlen($text)>4096 || !trim($text)) throw new RuntimeException('Invalid mapping list');
        $entries=[];
        foreach (preg_split('/\r\n|\r|\n/',trim($text)) as $i=>$line) {
            if (!trim($line)) continue;
            if (!preg_match('/^(tcp|udp)[ \t]+([1-9][0-9]{0,4})[ \t]+([1-9][0-9]{0,4}|-|off)$/iD',trim($line),$m))
                throw new RuntimeException('Invalid mapping line '.($i+1));
            $entries[]=[strtolower($m[1]),(int)$m[2],match(strtolower($m[3])){'-'=>null,'off'=>'off',default=>(int)$m[3]}];
        }
        if (count($entries)>128) throw new RuntimeException('Too many changes');
        return $this->mappingChanges($service,$owner,$entries,$revision,$commit);
    }

    private function mappingChanges(int $service,int $owner,array $entries,?int $revision,bool $commit):array
    {
        return $this->atomic(function() use($service,$owner,$entries,$revision,$commit){
            $r=$this->get($service);
            if (!$r || $r['owner']!==$owner || $r['state']!=='active') throw new RuntimeException('Mapping denied');
            $this->requireBinding($service);
            if ($revision!==null && $this->syncState($r['node'])['revision']!==$revision)
                throw new RuntimeException('Mapping revision changed');
            $rules=json_decode($r['overrides'],true,512,JSON_THROW_ON_ERROR);
            $policy=$this->policy($r['node']);
            $diff=[];
            $seen=[];
            foreach ($entries as [$protocol,$external,$internal]) {
                if (!in_array($protocol,['tcp','udp'],true) || $external<$r['first'] || $external>$r['last'] ||
                    ($internal!==null && $internal!=='off' && ($internal<1 || $internal>65535))) throw new RuntimeException('Mapping denied');
                if (!$policy['custom'] || !in_array($policy['protocol'],['both',$protocol],true))
                    throw new RuntimeException('Custom forwarding disabled');
                $key="$protocol/$external";
                if (isset($seen[$key])) throw new RuntimeException('Duplicate mapping');
                $seen[$key]=true;
                $old=$rules[$key]??null;
                if ($old===$internal) continue;
                $diff[$key]=[$old,$internal];
                if ($internal===null) unset($rules[$key]); else $rules[$key]=$internal;
            }
            if (count($rules)>$this->allowance($service,$r['node'])) throw new RuntimeException('Too many custom mappings');
            if (in_array('off',$rules,true) && !$this->agentInfo($r['node'])['close'] &&
                array_filter($diff,static fn($change)=>$change[1]==='off'))
                throw new RuntimeException('Port closure unavailable');
            if (!$commit) return $diff;
            if (!$diff) return $r;
            ksort($rules);
            $this->query('UPDATE cn_leases SET overrides=? WHERE service=?',[json_encode($rules),$service]);
            return $this->log($this->get($service),'map',"client/$owner");
        });
    }

    public function syncState(string $node): array
    {
        $r=$this->query('SELECT * FROM cn_sync WHERE node=?',[$node]);
        if (!$r) throw new RuntimeException('Unknown node');
        return $r[0];
    }

    public function acknowledge(string $node,int $revision,string $digest,bool $ok,array $metrics=[]): void
    {
        $this->atomic(function() use($node,$revision,$digest,$ok,$metrics){
            $state=$this->syncState($node);
            if ($revision!==$state['revision'] || !$state['digest'] || !hash_equals($state['digest'],$digest))
                throw new RuntimeException('Stale or invalid receipt');
            if ($metrics) $this->recordMetrics($node,$metrics);
            $this->inspectTables($node,$metrics,$ok);
            $this->recordAgent($node,$metrics,$ok);
            if ($ok) {
                if ($metrics) $this->recordTraffic($node,$metrics);
                $this->observeFlows($node,$revision,$metrics);
                $this->observePorts($node,$revision,$digest);
                $this->confirmRates($node,$revision);
                $this->confirmJobs($node,$revision);
                $this->query('UPDATE cn_sync SET acknowledged=?,ack_at=?,error=NULL WHERE node=?',
                    [$revision,time(),$node]);
                $this->confirmOutlets($node,$revision);
                $this->observeEcho($node,$metrics);
            } else {
                $this->query("UPDATE cn_sync SET error='node_apply_failed',ack_at=NULL WHERE node=?",[$node]);
            }
        });
    }

    public function snapshot(string $node): array
    {
        return $this->atomic(function() use($node){
            $this->pruneRisk($node);
            $this->reconcileRates($node);
            $data=$this->desired($node);
            $digest=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
            $this->query('UPDATE cn_sync SET digest=? WHERE node=?',[$digest,$node]);
            return $data+['issued'=>time(),'digest'=>$digest];
        });
    }

    public function applySessionFence(string $node): void
    {
        $this->atomic(function()use($node){
            $enabled=$this->deployments[$node]['sessionFence']??null;
            if (!isset($this->nodes[$node]) || !is_bool($enabled)) throw new RuntimeException('Explicit sessionFence boolean required');
            if ($enabled===(bool)$this->query('SELECT node FROM cn_fence WHERE node=?',[$node])) return;
            $this->query($enabled?'INSERT INTO cn_fence(node) VALUES(?)':'DELETE FROM cn_fence WHERE node=?',[$node]);
            $this->log(['node'=>$node,'service'=>0,'enabled'=>$enabled],'session-fence','cli');
            if ($enabled) {
                foreach ($this->query("SELECT * FROM cn_leases WHERE node=? AND state='active' ORDER BY slot",[$node]) as $lease)
                    $this->log($lease,'fence-reset','cli');
            }
            $this->desired($node);
        });
    }

    private function desired(string $node): array
    {
        if (!isset($this->nodes[$node])) throw new RuntimeException('Unknown node');
        $items=[];
        $guard=$this->guard($node);
        $failed=$this->fallbackList($node);
        if ($failed) $guard['fallback']=$failed;
        $guard+=array_intersect_key($this->nodes[$node],array_flip(['extraIngress','slotsPerIngress']));
        if (!empty($this->nodes[$node]['slotEgress'])) $guard['slotEgress']=$this->nodes[$node]['slotEgress'];
        $rules=self::combinedRules($guard['deny'],$this->riskStatus($node)['entries']??[]);
        $guard['deny']=[];
        foreach ($rules as $rule) {
            if (str_contains($rule,':')) $guard['deny6'][]=$rule;
            else $guard['deny'][]=$rule;
        }
        $fence=(bool)$this->query('SELECT node FROM cn_fence WHERE node=?',[$node]);
        if ($fence!==($this->deployments[$node]['sessionFence']??false))
            throw new RuntimeException('Apply session fence profile with bin/session-fence.php first');
        foreach ($this->query("SELECT * FROM cn_leases WHERE node=? AND state='active' ORDER BY slot",[$node]) as $r) {
            $item=['slot'=>(int)$r['slot'],'ip'=>$r['ip'],'maps'=>(object)array_map(static fn($v)=>$v==='off'?-1:$v,json_decode($r['overrides'],true,512,JSON_THROW_ON_ERROR))];
            $width=$r['last']-$r['first']+1;
            if ($width!==$this->nodes[$node]['size']) $item['ports']=$width;
            $sources=$this->sources($r['service'],$r['owner']);
            if ($sources) $item['sources']=$sources;
            $addresses=$this->addresses($r['service'],$r['owner']);
            if ($addresses) $guard['ipv6'][$r['ip']]=$addresses;
            $rate=$this->overageRate($r['service'],$r['owner']) ?: ($this->subscription($r['service'])['mbps']??0);
            if ($rate) $guard['rates'][$r['ip']]=$rate;
            if ($fence) {
                $epoch=$this->activationEpoch($r['service']);
                if ($epoch<1 || $epoch>4294967295) throw new RuntimeException('Missing or exhausted session epoch');
                $guard['epochs'][$r['ip']]=$epoch;
            }
            $items[]=$item;
        }
        $layout=array_intersect_key($this->nodes[$node],array_flip(['ingress','egress','subnet','sshStart','start','size','slots']));
        $policy=$this->policy($node);
        return ['node'=>$node,'guard'=>$guard,'guestSSH'=>$policy['guestSSH'],'protocol'=>$policy['protocol'],
            'maxMaps'=>$policy['custom']?$policy['maxMaps']:0,'layout'=>$layout,'revision'=>$this->syncState($node)['revision'],'leases'=>$items];
    }
}
