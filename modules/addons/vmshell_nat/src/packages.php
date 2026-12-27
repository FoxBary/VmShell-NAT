<?php use function CloudNAT\esc; ?>
<details class="cn-network"><summary>📦 WHMCS 产品套餐 · <?=count($stock[$id]['plans'])?> 个产品</summary>
<p>同类出口的产品共享端口组，库存不可相加。更改仅影响新开通，已有套餐保持原配额并受节点策略限制。单个客户独占一整组，未售端口不转发。流量按 UTC 自然月累计，仅依据有效采样限速，跨月自动恢复。</p>
<?php foreach ($stock[$id]['plans'] as $pid=>$package): ?>
<article>
<b>#<?=$pid?> · <?=esc($package['name'])?><?php if (isset($p->nodes()[$id]['dedicatedProducts'])): ?> · <?=in_array($pid,$p->nodes()[$id]['dedicatedProducts'],true)?'独立 IPv4 出口':'共享出口'?><?php endif ?>　可售 <?=$package['available']?> 台</b>
<?php if (CloudNAT\Billing::required($pid)): ?>
<span style="color:#076452;background:#dff6ee;border-radius:12px;padding:4px 9px">💳 首单已付核验 · 开通前预留</span>
<?php endif; ?>
<form method="post">
<fieldset <?=!$can('plan')?'disabled':''?> style="border:0;padding:0">
<input type="hidden" name="cn_policy" value="<?=esc($id)?>">
<input type="hidden" name="cn_version" value="<?=esc($sync['revision'])?>">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce??'')?>">
<input type="hidden" name="product" value="<?=$pid?>">
<div class="cn-grid">
<label>套餐名称<input name="name" required value="<?=esc($package['name'])?>"></label>
<?php foreach (['mbps'=>['上下行各 Mbps · 0 不限',10000],'overageMbps'=>['超额 Mbps · 0 仅提醒',10000],'trafficGiB'=>['月流量 GiB · 0 不限',1000000],'ports'=>['业务端口数',$n['size']],'ipv6'=>['IPv6 数量',16],'maps'=>['映射上限',$policy['maxMaps']],'limit'=>['销售上限 · 0 停售',$n['slots']]] as $field=>[$label,$max]): ?>
<label><?=$label?><input type="number" required min="<?=$field==='ports'?1:0?>" max="<?=$max?>" name="<?=$field?>" value="<?=min($max,$package[$field])?>"></label>
<?php endforeach; ?>
<button name="cn_action" value="plan">保存套餐</button>
<button name="cn_action" value="reset-plan" formnovalidate>恢复节点默认值</button>
</div></fieldset></form></article>
<?php endforeach; ?></details>
