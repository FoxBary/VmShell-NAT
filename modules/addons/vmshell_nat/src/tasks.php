<?php
use function CloudNAT\esc;
if ($can('move-preview')) require __DIR__.'/move-form.php';
$jobs=$p->jobs();
$holds=$p->identityHolds();
$states=['held'=>'⏸️ 维护等待','queued'=>'📥 排队','sync'=>'📡 等待回执','applied'=>'✅ 节点已应用','retry'=>'⏳ 等待重试','review'=>'⚠️ 人工复核','superseded'=>'↪ 已被后续事件替代'];
$actions=['resize'=>'套餐变更','create'=>'开通','active'=>'恢复','suspended'=>'暂停','retired'=>'终止'];
?>
<?php foreach (($stock??[]) as $key=>$group): if (empty($group['orders'])) continue; ?>
<section><h3>⏳ 开通与迁移预留 · <?=esc($key)?> · <?=count($group['orders'])?> 组</h3>
<table><thead><tr><th>服务</th><th>客户</th><th>产品</th><th>SSH 端口</th><th>IPv6 配额</th><th>到期时间 UTC</th></tr></thead>
<tbody><?php foreach ($group['orders'] as $order): ?>
<tr><td><?=['开通','迁移','迁移隔离'][$order['moving']??0]?> #<?=$order['service']?></td><td>#<?=$order['owner']?></td><td>#<?=$order['product']?></td>
<td><?=esc($p->inlet($key,$order['slot']))?>:<?=$p->nodes()[$key]['sshStart']+($order['slot']%($p->nodes()[$key]['slotsPerIngress']??$p->nodes()[$key]['slots']))?></td><td><?=$order['ipv6']?></td>
<td><?=$order['expires']==253402300799?'等待切换或恢复':gmdate('Y-m-d H:i:s',$order['expires'])?></td></tr>
<?php endforeach; ?></tbody></table></section>
<?php endforeach; ?>
<section><h3>📋 自动化任务 · UTC</h3>
<div>优先显示未完成任务，最多 100 条。节点回执不代表公网可达。重试仅更新 NAT 租约，不重复创建虚拟机或扣费。</div>
<?php if (!$jobs): ?><p>暂无 WHMCS 自动化任务</p><?php endif; ?>
<?php foreach ($jobs as $job):
$hold=$job['action']==='active' && in_array($job['status'],['review','queued','retry'],true)
    ? ($holds[$job['service']]??null) : null; ?>
<details class="cn-network">
<summary>#<?=$job['id']?> · 服务 #<?=$job['service']?> · <?=$actions[$job['action']]?> · <?=$states[$job['status']]?> · <?=gmdate('m-d H:i:s',$job['updated'])?></summary>
<p>节点 <?=esc($job['node']??'待确认')?> · 版本 <?=esc($job['revision']??'—')?> · 本轮执行 <?=$job['attempts']?> 次</p>
<?php if ($hold): ?>
<p><strong>🛡️ 身份冲突隔离 · <?=esc($hold['reason'])?></strong> · 撤销版本 #<?=$hold['revision']?> · <?=$hold['confirmed']?'已收到节点回执':'尚无有效撤销回执'?></p>
<p>端口仍保留。请先核对客户归属、VMID、私网地址及 WHMCS 服务状态，确认无误后再批准恢复。</p>
<?php if ($hold['reason']==='ip' && $hold['confirmed'] && $job['status']==='review' && $can('rebind')): ?>
<form method="post" class="cn-grid">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce)?>">
<input type="hidden" name="cn_policy" value="<?=esc($hold['node'])?>">
<input type="hidden" name="cn_version" value="<?=$p->syncState($hold['node'])['revision']?>">
<input type="hidden" name="job" value="<?=$job['id']?>">
<label>核对原私网地址 <?=esc($p->get($job['service'])['ip'])?><input name="old_ip" required maxlength="15"></label>
<label>清单中新私网地址<input name="new_ip" required maxlength="15"></label>
<label>变更原因<input name="reason" required maxlength="120"></label>
<button name="cn_action" value="rebind">更新地址并保持隔离</button>
</form>
<?php endif ?>
<?php endif; ?>
<?php if ($job['status']==='retry'): ?><p>最早重试 <?=gmdate('Y-m-d H:i:s',$job['due'])?></p><?php endif; ?>
<?php foreach ($p->jobHistory($job['id']) as $entry): ?>
<div><?=gmdate('Y-m-d H:i:s',$entry['at'])?>　<?=$states[$entry['status']]?>　<?=esc($entry['detail'])?></div>
<?php endforeach; ?>
<?php if (in_array($job['status'],['review','retry'],true) && $can('retry')): ?>
<form method="post">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce)?>">
<button name="cn_retry" value="<?=$job['id']?>" <?=$hold && !$hold['confirmed']?'disabled':''?>><?=$hold?'批准复核并恢复转发':'下次定时任务重新核验'?></button>
</form>
<?php endif; ?></details>
<?php endforeach; ?></section>
