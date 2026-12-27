<?php
$stock=$p->inventory();
$rows=[];$allocated=0;$issues=0;$ips=[];
foreach ($stock as $key=>$item) {
    $node=$p->nodes()[$key];
    $ips[]=$node['ingress'];array_push($ips,...($node['extraIngress']??[]));$ips[]=$node['egress'];array_push($ips,...($node['slotEgress']??[]));
    $receipt=$item['sync'];
    if ($item['maintenance']['paused']===2) continue;
    if ($receipt['error'] || $receipt['revision']!=$receipt['acknowledged'] ||
        $receipt['ack_at']<time()-$p->policy($key)['receiptTTL']) $issues++;
    foreach ($item['leases'] as $lease) {
        $rows[]=$lease;
        if ($lease['state']!=='retired') $allocated+=$lease['last']-$lease['first']+1;
    }
}
$counts=array_count_values(array_column($rows,'state'));
