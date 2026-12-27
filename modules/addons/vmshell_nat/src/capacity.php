<?php
use function CloudNAT\esc;
$catalogIds=[];
foreach ($stock as $groupInfo) {
    if ($groupInfo['maintenance']['paused']!==2) $catalogIds+=array_fill_keys(array_keys($groupInfo['plans']),true);
}
ksort($catalogIds);
?>
<section data-view="packages">
<h3>📦 多入口库存对照</h3>
<label>产品 <select data-capacity-product><option value="">全部产品</option>
<?php foreach ($catalogIds as $pid=>$_unused): ?><option value="<?=esc($pid)?>">#<?=esc($pid)?></option><?php endforeach; ?>
</select></label> · <output data-capacity-total>各套餐共享库存，请勿相加</output>
<p>按当前库存试算下一笔新订单，不锁定资源。SSH 独立分配，实际交付以节点回执为准。</p>
<div class="cn-scroll"><table><thead><tr><th>节点 / 入口</th><th>套餐</th><th>剩余组数</th><th>SSH</th><th>业务端口</th><th>出口</th><th>状态</th></tr></thead><tbody>
<?php foreach ($stock as $key=>$groupInfo):
if ($groupInfo['maintenance']['paused']===2) continue;
$receipt=$groupInfo['sync'];
$stale=$receipt['error'] || $receipt['acknowledged']!==$receipt['revision'] ||
    $receipt['ack_at']>time() || $receipt['ack_at']<time()-$p->policy($key)['receiptTTL'];
foreach ($groupInfo['plans'] as $pid=>$offer):
$nextGroup=$offer['next'];
$warnings=$offer['constraints'];
if ($stale) $warnings[]='回执待核对'; ?>
<tr data-capacity-node="<?=esc($key)?>" data-product="<?=esc($pid)?>" data-qty="<?=$offer['available']?>">
<td><a href="#cloudnat-packages" data-jump="<?=esc($key)?>" data-destination="packages"><?=esc($key)?></a> · <?=esc($nextGroup['ingress']??'—')?></td>
<td>#<?=esc($pid)?> <?=esc($offer['name'])?></td><td><b><?=$offer['available']?></b></td>
<td><?=esc($nextGroup['ssh']??'—')?></td><td><?=$nextGroup?esc($nextGroup['first'].' – '.$nextGroup['last']):'—'?></td>
<td><?=esc($nextGroup['egress']??'—')?></td>
<td style="color:<?=$warnings?'#985508':'#086653'?>"><?=esc($warnings?'⚠ '.implode(' · ',$warnings):'✓ 近期回执正常')?></td></tr>
<?php endforeach; endforeach; ?>
</tbody></table></div></section>
