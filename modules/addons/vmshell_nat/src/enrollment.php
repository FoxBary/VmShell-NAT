<?php
use function CloudNAT\esc;
if (!$can('register-preview')) return;
?>
<div data-view="network">
<?php foreach ($p->pendingNodes() as $candidate):
$settings=$p->deployment($candidate);
$seed=$settings['enroll'];
$ready=isset($registration) && $registration['node']===$candidate; ?>
<details class="cn-network" open>
<summary>➕ 登记节点 · <?=esc($candidate)?></summary>
<p>预置入口 <?=esc(implode(' / ',array_merge([$seed['ingress']??'—'],$seed['extraIngress']??[])))?> → 出口 <?=esc($seed['egress']??'—')?> · <?=esc($seed['subnet']??'—')?> · WHMCS #<?=esc($seed['server']??'—')?></p>
<form method="post" class="cn-grid">
<input type="hidden" name="cn_policy" value="<?=esc($candidate)?>">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce)?>">
<?php if ($ready): $layout=$registration['layout']; ?>
<?php if (!empty($layout['slotEgress'])): ?><div>固定出口（从槽位 0 起，未列出使用默认出口）<code><?=esc(implode(' / ',$layout['slotEgress']))?></code></div><?php endif ?>
<div data-registration>可用 <?=$registration['capacity']?> 组 · 每户 <?=$layout['size']?> 个业务端口 · SSH 从 <?=$layout['sshStart']?> 开始 · 业务从 <?=$layout['start']?> 开始</div>
<div>产品 <?=esc(implode(', ',$layout['products']))?> · 保留 <?=esc(implode(', ',$layout['reserved'])?:'无')?> · 隔离 <?=$layout['quarantineHours']?> 小时</div>
<input type="hidden" name="cn_ticket" value="<?=esc($registrationToken)?>">
<button name="cn_action" value="register">确认登记并暂停分配</button>
<?php else: ?>
<?php foreach (['sshStart'=>3001,'start'=>10000,'size'=>1000,'slots'=>50,'reserved'=>'','quarantineHours'=>72] as $key=>$default): ?>
<label><?=esc(CloudNAT\Pool::NETWORK[$key]??'回收隔离（小时）')?>
<input name="layout[<?=$key?>]" value="<?=$default?>" <?=$key==='reserved'?'':'required inputmode="numeric"'?>></label>
<?php endforeach; ?>
<button name="cn_action" value="register-preview">核对端口容量</button>
<?php endif; ?>
</form>
<p>登记前请配置独立节点证书与采集映射。登记后须重新采集并核对回执。</p>
</details>
<?php endforeach; ?>
</div>
