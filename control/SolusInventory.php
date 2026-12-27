<?php
declare(strict_types=1);
namespace CloudNAT;
require_once __DIR__.'/../modules/addons/vmshell_nat/src/PlacementConfig.php';
use PDO;
use RuntimeException;

final class SolusInventory
{
    private static function positive(mixed $id):int {
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,15}$/D',(string)$id))
            throw new RuntimeException('Invalid identity');
        return (int)$id;
    }

    public static function fetch(array $master,int $node):array
    {
        $url=$master['url'];
        $u=parse_url($url);
        if (($u['scheme']??null)!=='https' || empty($u['host']) || isset($u['user']) || isset($u['query']) ||
            isset($u['fragment']) || ($u['path']??'')!=='/api/admin/command.php' || empty($master['id']) || empty($master['key']))
            throw new RuntimeException('Invalid SolusVM endpoint or credentials');
        $body='';
        $ch=curl_init($url);
        $options=[
            CURLOPT_POST=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>15,CURLOPT_PROXY=>'',
            CURLOPT_POSTFIELDS=>http_build_query(['id'=>$master['id'],'key'=>$master['key'],
                'action'=>'node-virtualservers','nodeid'=>self::positive($node),'rdtype'=>'json']),
            CURLOPT_WRITEFUNCTION=>static function($h,$bytes)use(&$body){
                if (strlen($body)+strlen($bytes)>8388608) return 0;
                $body.=$bytes;
                return strlen($bytes);
            }
        ];
        if (!empty($master['ca'])) $options[CURLOPT_CAINFO]=$master['ca'];
        curl_setopt_array($ch,$options);
        if (!curl_exec($ch) || curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200)
            throw new RuntimeException("Node $node HTTPS API unavailable ".curl_errno($ch)."");
        $result=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        if (($result['status']??null)!=='success' || !is_array($result['virtualservers']??null) ||
            !array_is_list($result['virtualservers'])) throw new RuntimeException("Node $node invalid inventory response");
        return $result['virtualservers'];
    }

    // Only read non-orderable, admin-only product fields provisioned by the trusted module.
    public static function services(PDO $db,int $server,int $product,int $field):array
    {
        $query=$db->prepare("SELECT id FROM tblcustomfields WHERE type='product' AND relid=? AND id=?
            AND adminonly='on' AND COALESCE(showorder,'')<>'on'");
        $query->execute([$product,$field]);
        if (!$query->fetchColumn()) throw new RuntimeException("Missing protected vserverid field for product $product");
        $query=$db->prepare("SELECT h.id,h.userid,h.server,h.packageid,h.dedicatedip,h.domainstatus,v.value AS vserverid
            FROM tblhosting h LEFT JOIN tblcustomfieldsvalues v ON v.relid=h.id AND v.fieldid=?
            WHERE h.server=? AND h.packageid=? AND h.domainstatus IN ('Active','Pending','Suspended')");
        $query->execute([$field,$server,$product]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function build(array $nodes,array $cfg,callable $fetch,callable $read):array
    {
        $at=time();
        if (!$nodes) throw new RuntimeException('Empty node configuration');
        $unassigned=$guestCounts=$guestIps=$machines=$used=$pairs=$seen=$services=$errors=$customerVM=[];
        foreach ($nodes as $name=>$n) {
            $server=self::positive($n['server']);
            if (empty($n['products']) || !is_array($n['products'])) throw new RuntimeException('Missing products');
            $remote=self::positive($cfg['nodes'][$name]??null);
            if (isset($seen[$server][$remote])) throw new RuntimeException('Duplicate node mapping');
            $seen[$server][$remote]=true;
            foreach ($n['products'] as $product) $pairs[$server][self::positive($product)]=true;
            $guestCounts[$name]=0;
            foreach ($fetch($cfg['masters'][$server],$remote) as $vm) {
                $guestCounts[$name]++;
                if (strtolower($vm['type']??'')!=='kvm') continue;
                $vid=self::positive($vm['vserverid']??null);
                $vmid=$vm['ctid-xid']??'';
                if (!is_string($vmid) || !preg_match('/^kvm[1-9][0-9]{0,15}$/D',$vmid) ||
                    isset($machines[$server][$vid]) || isset($used[$server][$vmid]))
                    throw new RuntimeException('Ambiguous SolusVM identity');
                // Account for unmanaged guests too, before joining WHMCS records.
                $guestIp=$vm['ipaddress']??null;
                if (is_string($guestIp) && filter_var($guestIp,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
                    && (ip2long($guestIp)&0xffffff00)===ip2long(explode('/',$n['subnet'])[0])) {
                    if (isset($guestIps[$name][$guestIp])) throw new RuntimeException('Duplicate guest address');
                    $guestIps[$name][$guestIp]=true;
                }
                $used[$server][$vmid]=true;
                $machines[$server][$vid]=['node'=>$name,'vmid'=>$vmid,'ip'=>$vm['ipaddress']??null];
            }
        }
        foreach ($pairs as $server=>$products) foreach ($products as $product=>$_) {
            $field=self::positive($cfg['fields'][$product]??null);
            foreach ($read($server,$product,$field) as $s) {
                $id=self::positive($s['id']);
                if (isset($services[$id]) || isset($errors[$id])) throw new RuntimeException('Duplicate service record');
                if (($s['domainstatus']??null)==='Pending' && empty($s['vserverid'])) {
                    $unassigned[$server][$product]=($unassigned[$server][$product]??0)+1;
                    continue;
                }
                if (empty($s['vserverid'])) {$errors[$id]='missing_vserverid';continue;}
                $vid=self::positive($s['vserverid']);
                if (isset($customerVM[$server][$vid])) throw new RuntimeException('VM referenced by multiple services');
                $customerVM[$server][$vid]=true;
                $vm=$machines[$server][$vid]??null;
                if (!$vm) {$errors[$id]='missing_vm';continue;}
                $n=$nodes[$vm['node']];
                $ip=$vm['ip'];
                if (self::positive($s['server'])!==$server || self::positive($s['packageid'])!==$product ||
                    !in_array($product,$n['products'],true) || !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) ||
                    $ip!==trim((string)$s['dedicatedip']) || (ip2long($ip)&0xffffff00)!==ip2long(explode('/',$n['subnet'])[0]) ||
                    (ip2long($ip)&255)<2 || (ip2long($ip)&255)>254) {
                    $errors[$id]='placement_conflict';continue;
                }
                $services[$id]=$vm+['owner'=>self::positive($s['userid']),'server'=>$server,'product'=>$product,'vserverid'=>$vid];
            }
        }
        if (time()-$at>120) throw new RuntimeException('Collection too slow');
        return ['unassigned'=>$unassigned,'guestCounts'=>$guestCounts,'placementDigest'=>PlacementConfig::digest($nodes),'generated'=>$at,'services'=>(object)$services,'issues'=>(object)$errors];
    }

    public static function publish(string $path,array $doc):void
    {
        $dir=dirname($path);
        if (!is_dir($dir) || (fileperms($dir)&0022) || is_link($path)) throw new RuntimeException('Unsafe destination');
        $tmp=$dir.'/.inventory-'.bin2hex(random_bytes(12));
        $out=fopen($tmp,'xb');
        try {
            $data=json_encode($doc,JSON_THROW_ON_ERROR);
            if (strlen($data)>8388608 || fwrite($out,$data)!==strlen($data) || !fflush($out) || !fsync($out))
                throw new RuntimeException('Inventory write failure');
            fclose($out);
            if (!chmod($tmp,0640) || !rename($tmp,$path)) throw new RuntimeException('Inventory publish failure');
        } finally {if (is_file($tmp)) unlink($tmp);}
    }
}
