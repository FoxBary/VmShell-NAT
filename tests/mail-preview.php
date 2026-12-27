<?php
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../modules/addons/vmshell_nat/src/bootstrap.php';
use CloudNAT\Pool;
echo '<!doctype html><html lang="zh"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CloudNAT · 邮件预览</title><style>body{margin:2%;background:#edf3f9;color:#193249;font:14px system-ui}main{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,440px),1fr))}h1{font-size:20px;padding:0 14px}</style><h1>邮件预览 · 模拟数据 · 未投递</h1><main>';
$i=0;
foreach(Pool::TEMPLATES as $kind=>$titles) {
    $data=match($kind) {
        'pause-sales','resume-sales'=>['node'=>'cn01','jobs'=>2,'reason'=>'Scheduled maintenance'],
        'limited','restored-rate'=>['service'=>1001,'revision'=>39,'detail'=>$kind==='limited'?'3 Mbps':'Plan'],
        'traffic','exhausted'=>['service'=>1001,'period'=>'2026-01','detail'=>$kind==='traffic'?'80%':'100%'],
        'create','active','resize'=>['product'=>102,'job'=>41,'service'=>1001,'ingress'=>'203.0.113.10','egress'=>'203.0.113.20','ssh'=>3001,'ports'=>'10000–10999'],
        'daily','monthly'=>['period'=>$kind==='daily'?'2026-01-31':'2026-01','nodes'=>3,'alerts'=>2,'jobs'=>45,'events'=>89],
        'review'=>['job'=>41,'service'=>1001,'reason'=>'Service identity changed'],
        'alert','resolved'=>['node'=>'cn01','metric'=>'ct','detail'=>$kind==='alert'?'94%':'65%'],
        'suspended','retired'=>['job'=>41,'service'=>1001],
        default=>['service'=>1001,'revision'=>65],
    };
    $item=['kind'=>$kind,'id'=>++$i,'created'=>1769904000,'details'=>json_encode($data)];
    foreach ([true,false] as $zh) echo '<div>'.Pool::message($item,$zh)['custommessage'].'</div>';
}
echo '</main></html>';
