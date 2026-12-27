<?php
use function CloudNAT\esc;
$previewing=($outletReview['node']??null)===$id;
$choices=array_diff(array_unique($n['slotEgress']),[$n['egress']]);
$modes=['failover'=>'切换到默认出口','restore'=>'恢复主出口'];
if (!empty($n['echoPeers'])) $modes['auto']='解除人工锁定';
?>
<details class="cn-network" open>
<summary>🔀 出口管理 · 默认出口 <?=esc($n['egress'])?></summary>
<?php if ($previewing): ?>
<section class="cn-review">
<h4><?=esc($modes[$outletReview['mode']])?> · <?=esc($id)?> · 版本 <?=$outletReview['rev']?></h4>
<p>主出口 <?=esc($outletReview['ip'])?> · 当前策略 <?=esc($outletReview['current'])?> → <?=esc($outletReview['target'])?></p>
<p>涉及 <?=count($outletReview['services'])?> 项在用服务 · <?=esc(implode(', ',$outletReview['services'])?:'无')?> · 原因 <?=esc($outletReview['reason'])?></p>
<p>仅新连接采用新路由。<?=empty($n['echoPeers'])?'':($outletReview['mode']==='auto'?'重新累计探测结果。':'本次操作将锁定此主出口，需手动解除锁定才能恢复自动探测切换。')?></p>
<form method="post"><?php $hidden(); ?>
<input type="hidden" name="cn_ticket" value="<?=esc($outletTicket)?>">
<button name="cn_action" value="outlet-commit">确认提交 · 5 分钟内有效</button>
</form></section>
<?php else: ?>
<form class="cn-grid" method="post"><?php $hidden(); ?>
<label>主出口<select name="primary"><?php foreach ($choices as $ip): ?>
<option value="<?=esc($ip)?>"><?=esc($ip)?> · <?=in_array($ip,$failed,true)?'已切换':'主用'?></option>
<?php endforeach ?></select></label>
<label>操作<select name="mode"><?php foreach ($modes as $key=>$text): ?>
<option value="<?=$key?>"><?=$text?></option>
<?php endforeach ?></select></label>
<label>操作原因<input name="reason" required maxlength="120" placeholder="维护工单或故障原因"></label>
<button name="cn_action" value="outlet-preview">预览影响范围</button>
</form>
<?php endif ?>
</details>
