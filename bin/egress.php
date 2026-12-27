<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
if ($argc!==2 && ($argc!==5 || !in_array($argv[2],['failover','restore','auto'],true) || !ctype_digit($argv[4]))) {
    fwrite(STDERR,"Usage: php bin/egress.php NODE [failover|restore|auto PRIMARY_IP REVISION]\n");
    exit(2);
}
$p=CloudNAT\pool();
$id=$argv[1];
$n=$p->nodes()[$id]??throw new RuntimeException('Unknown node');
if ($argc===5 && $argv[2]==='auto') $p->resumeOutlet($id,$argv[3],(int)$argv[4]);
$s=$argc===5 && $argv[2]!=='auto'?$p->switchOutlet($id,$argv[3],$argv[2]==='failover',(int)$argv[4]):$p->syncState($id);
echo json_encode(['node'=>$id,'health'=>$p->outletHealth($id),'enabled'=>$n['allowFallback']??false,'default'=>$n['egress'],
    'primaries'=>array_values(array_unique($n['slotEgress']??[])),'fallback'=>$p->fallbackList($id),
    'revision'=>$s['revision'],'acknowledged'=>$s['acknowledged'],'ack_at'=>$s['ack_at'],'error'=>$s['error']],JSON_THROW_ON_ERROR),"\n";
