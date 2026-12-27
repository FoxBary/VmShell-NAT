<?php use function CloudNAT\esc; ?>
<?php if (empty($fragment)): ?>
<div data-view="overview">
<div class="cn-live">
<output aria-live="polite">📊 数据时间 <?=gmdate('H:i:s')?> UTC</output>
<label>刷新间隔 <select data-interval><option value="0">手动</option><option value="15">15 秒</option><option value="30" selected>30 秒</option><option value="60">60 秒</option></select></label>
<button type="button" data-refresh>↻ 刷新概览</button>
</div>
<?php endif; ?>
<div data-cn-summary data-sampled="<?=gmdate('H:i:s')?>">
<div class="cards">
<?php foreach([
 ['🖥️ 计算节点',count($stock),'#315ab9'],['🌐 公网 IPv4',count(array_unique($ips)),'#12779a'],
 ['🟢 活动租约',$counts['active']??0,'#087966'],['🔌 业务端口',$allocated,'#584aac'],
 ['📦 可售端口组',array_sum(array_column($stock,'free')),'#057555'],
 ['⏸️ 暂停服务',$counts['suspended']??0,'#965607'],['⏳ 回收隔离',$counts['retired']??0,'#834196'],
 ['📡 同步待核验',$issues,$issues?'#b33645':'#087966']
] as [$title,$number,$color]): ?>
<article style="--c:<?=$color?>"><?=$title?><strong><?=number_format($number)?></strong></article>
<?php endforeach; ?></div>
<section><h3>端口库存 · 按节点查看</h3>
<?php foreach ($stock as $key=>$item):
$used=count($item['leases']);$cap=$item['usable']; ?>
<div class="cn-cap"><a data-jump="<?=esc($key)?>" href="#cn-<?=esc($key)?>"><?=esc($key)?></a>
<meter aria-label="<?=esc($key)?> 端口组占用" min="0" max="<?=max(1,$cap)?>" value="<?=$used?>"></meter>
<span>占用 <?=$used?> / <?=$cap?>　开通预留 <?=count($item['orders'])?>　保留组 <?=$item['reserved']?>　销售上限 <?=$item['limit']?></span>
<b><?=$item['maintenance']['paused']===2?'已归档':($item['maintenance']['paused']?'维护中 · 等待 '.$item['maintenance']['waiting']:'可售 '.$item['free'].' 组')?></b></div>
<?php endforeach; ?></section>
<section><h3>节点运行状态 · UTC</h3>
<table><thead><tr><th>节点</th><th>规则回执</th><th>已应用 / 目标</th><th>最近成功</th><th>采样时间</th><th>CPU</th><th>内存</th><th>连接跟踪</th><th>↓ 入 / ↑ 出 · Mbps</th><th>近 24 次 CPU</th></tr></thead>
<tbody>
<?php foreach ($stock as $key=>$item):
$sync=$item['sync'];
$metrics=$p->monitor($key);
$statuses[$key]=$sync['error']?'应用失败':($sync['revision']!=$sync['acknowledged']?'等待同步':($sync['ack_at']<time()-$p->policy($key)['receiptTTL']?'回执过期':'节点已应用'));
if ($item['maintenance']['paused']===2) $statuses[$key]='已归档';
?>
<tr><td><a href="#cn-<?=esc($key)?>" data-jump="<?=esc($key)?>" data-destination="monitor"><?=esc($key)?></a></td>
<td style="color:<?=$statuses[$key]==='节点已应用'?'#087156':'#b33645'?>"><?=esc($statuses[$key])?></td>
<td><?=esc($sync['acknowledged'])?> / <?=esc($sync['revision'])?></td>
<td><?=$sync['ack_at']?gmdate('m-d H:i:s',$sync['ack_at']):'—'?></td>
<td><?=esc(['fresh'=>'有效','stale'=>'已过期','missing'=>'未采样'][$metrics['status']])?> <?=$metrics['last']?gmdate('m-d H:i:s',$metrics['last']):''?></td>
<?php foreach(['cpu','ram','ct'] as $field): $v=$metrics['current'][$field]??null; ?>
<td style="color:<?=$v>=90?'#ae253f':($v>=75?'#965607':'#334960')?>"><?=is_numeric($v)?number_format($v,1).'%':'—'?></td>
<?php endforeach; ?>
<td><?=implode(' / ',array_map(static fn($dir)=>isset($metrics['current'][$dir])?number_format($metrics['current'][$dir],3):'—',['rx','tx']))?></td>
<td>
<?php $points=array_slice($metrics['series'],-24); if (array_column($points,'cpu')): ?>
<svg width="96" height="26" viewBox="0 0 96 26" role="img" aria-label="CPU 历史采样，空位表示无数据">
<?php foreach ($points as $i=>$point): if (!isset($point['cpu'])) continue;
$cpu=$point['cpu'];$h=max(1,round($cpu*0.25,1)); ?>
<rect x="<?=4*(24-count($points)+$i)?>" y="<?=26-$h?>" width="3" height="<?=$h?>" rx="1" fill="<?=$cpu>=90?'#d94357':($cpu>=75?'#da8a1d':'#0b9689')?>"><title><?=gmdate('H:i:s',$point['at'])?> UTC · <?=$cpu?>%</title></rect>
<?php endforeach; ?></svg>
<?php else: ?>—<?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></section></div>
<?php if (empty($fragment)): ?></div><?php endif; ?>
