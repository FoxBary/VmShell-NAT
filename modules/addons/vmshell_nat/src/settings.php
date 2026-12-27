<?php use function CloudNAT\esc; use CloudNAT\Pool; ?>
<?php $maintenance=$stock[$id]['maintenance']; ?>
<details class="cn-network" <?=$maintenance['paused']?'open':''?>>
<summary>🛠️ 新租约分配 · <?=[0=>'开放',1=>'维护中',2=>'已归档'][$maintenance['paused']]?> · 等待 <?=$maintenance['waiting']?> 项</summary>
<p>暂停仅阻止新分配，不会从 WHMCS 商店下架产品，也不会中断已有客户。恢复前须收到最新规则回执。</p>
<?php if ($maintenance['id']): ?><p>上次操作 <?=gmdate('Y-m-d H:i:s',$maintenance['at'])?> UTC · 管理员 #<?=$maintenance['admin']?> · <?=esc($maintenance['reason'])?></p><?php endif; ?>
<?php if ($can('maintenance') && $maintenance['paused']!==2): ?>
<form method="post" class="cn-grid">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce)?>">
<input type="hidden" name="cn_policy" value="<?=esc($id)?>">
<input type="hidden" name="maintenance_id" value="<?=$maintenance['id']?>">
<input type="hidden" name="pause" value="<?=$maintenance['paused']?'0':'1'?>">
<label>操作原因<input name="reason" required maxlength="120"></label>
<button name="cn_action" value="maintenance"><?=$maintenance['paused']?'恢复分配并重新排队':'暂停新分配'?></button>
</form>
<?php endif; ?>
<?php if ($maintenance['paused']):
$archived=$maintenance['paused']===2;
$checks=$archived?[]:$p->drainChecks($id); ?>
<h4>📦 <?=$archived?'恢复归档节点':'安全下线检查'?></h4>
<div class="cn-grid"><?php foreach ($checks as $label=>$ok): ?>
<span><?=$ok?'✅':'⏳'?> <?=esc($label)?></span>
<?php endforeach; ?></div>
<p>归档保留配置及历史，暂停节点健康告警。恢复后仍处于维护状态，须等待新回执才能开放分配。不会删除或关闭虚拟机。</p>
<?php if ($can('archive')): ?>
<form method="post" class="cn-grid">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce)?>">
<input type="hidden" name="cn_policy" value="<?=esc($id)?>">
<input type="hidden" name="maintenance_id" value="<?=$maintenance['id']?>">
<label>输入节点名 <?=esc($id)?> 确认<input required name="confirm_node" autocomplete="off"></label>
<label>操作原因<input name="reason" required maxlength="120"></label>
<button name="cn_action" value="<?=$archived?'restore':'archive'?>" <?=in_array(false,$checks,true)?'disabled':''?>><?=$archived?'恢复到维护状态':'归档节点'?></button>
</form>
<?php endif; endif; ?></details>
<details open>
<summary style="cursor:pointer;font-weight:600;color:#206384">⚙️ 节点参数 · <?=esc($id)?></summary>
<p>WHMCS 服务器 #<?=esc($n['server'])?> · 产品 <?=esc(implode(', ',$n['products']))?> · SSH <?=esc($n['sshStart'])?>–<?=esc($n['sshStart']+($n['slotsPerIngress']??$n['slots'])-1)?> · 业务 <?=esc($n['start'])?>–<?=esc($n['start']+($n['slotsPerIngress']??$n['slots'])*$n['size']-1)?> · 预留 <?=esc(implode(', ',$n['reserved'])?:'无')?></p>
<form method="post">
<fieldset <?=!$can('policy')?'disabled':''?> style="border:0;padding:0">
<input type="hidden" name="cn_policy" value="<?=esc($id)?>">
<input type="hidden" name="cn_version" value="<?=esc($sync['revision'])?>">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce??'')?>">
<div class="cn-grid">
<?php foreach(Pool::FIELDS as $key=>[$label,$min,$max]): if($key==='salesLimit')$max=$n['slots']; ?>
<label><?=esc($label)?><input type="number" required name="<?=esc($key)?>" min="<?=$min?>" max="<?=$max?>" value="<?=esc($policy[$key])?>"></label>
<?php endforeach; ?>
<label>业务协议<select name="protocol"><?php foreach(['both'=>'TCP + UDP','tcp'=>'TCP','udp'=>'UDP'] as $k=>$label): ?><option value="<?=$k?>" <?=$policy['protocol']===$k?'selected':''?>><?=$label?></option><?php endforeach; ?></select></label>
<label>客户自定义映射<select name="custom"><option value="1" <?=$policy['custom']?'selected':''?>>允许</option><option value="0" <?=!$policy['custom']?'selected':''?>>关闭</option></select></label>
<button type="submit"><?=!$can('policy')?'仅预览':'保存节点策略'?></button>
</div></fieldset></form>
<p>上限设为 0 可暂停新分配。隔离期仅应用于后续终止的服务。端口池和地址变更需迁移。</p>
<?php foreach($p->policyChanges($id) as $event):
$change=json_decode($event['snapshot'],true); ?>
<div><?=gmdate('Y-m-d H:i:s',$event['at'])?> UTC · <?=esc($event['actor'])?>
<?php foreach($change['after'] as $k=>$v): if($change['before'][$k]!==$v): ?>
 · <?=esc(Pool::FIELDS[$k][0]??$k)?> <?=esc(json_encode($change['before'][$k]))?> → <?=esc(json_encode($v))?>
<?php endif; endforeach; ?></div>
<?php endforeach; ?>
</details>
<?php $v6=$stock[$id]['v6']; ?>
<details class="cn-network"><summary>🌐 IPv6 地址池 · 可用 <?=$v6['free']?> / <?=count($v6['rows'])?> · 每户 <?=$v6['quota']?></summary>
<p>仅管理预留库存，不写入网卡或路由。整表保存，移除地址前须确认无占用。每户设为 0 可关闭新分配。</p>
<form method="post"><fieldset <?=!$can('ipv6')?'disabled':''?> style="border:0;padding:0">
<input type="hidden" name="cn_policy" value="<?=esc($id)?>">
<input type="hidden" name="cn_version" value="<?=esc($sync['revision'])?>">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce??'')?>">
<textarea aria-label="IPv6 地址清单" style="width:100%;font:13px monospace" name="addresses" rows="6" placeholder="每行一个 IPv6 地址"><?=esc(implode("\n",array_column($v6['rows'],'address')))?></textarea>
<label>每户预留 <input type="number" name="quota" required min="0" max="16" value="<?=$v6['quota']?>"></label>
<button name="cn_action" value="ipv6">保存 IPv6 清单</button>
</fieldset></form>
<?php foreach($v6['rows'] as $entry): if ($entry['service']===null) continue; ?>
<div><code><?=esc($entry['address'])?></code> → 服务 #<?=esc($entry['service'])?></div>
<?php endforeach; ?></details>
<?php $guard=$p->guard($id); $risk=$p->riskStatus($id); ?>
<?php if ($risk && $risk['enabled']): ?>
<details class="cn-network"><summary>🛡️ 风险域名 · <?=count($risk['entries'])?> 个双栈端点 · <?=gmdate('m-d H:i:s',$risk['checked'])?> UTC</summary>
<?php if ($risk['checked']<time()-180): ?><p>⚠️ 刷新已过期</p><?php endif; ?>
<?php foreach (json_decode($risk['errors'],true) as $host=>$error): ?><p>⚠️ <?=esc($host)?> · <?=esc($error)?></p><?php endforeach; ?>
<table><tr><th>IP</th><th>风险域名</th><th>有效至 UTC</th></tr>
<?php foreach ($risk['entries'] as $ip=>$owners): foreach ($owners as $host=>$until): ?>
<tr><td><?=esc($ip)?></td><td><?=esc($host)?></td><td><?=gmdate('m-d H:i:s',$until)?></td></tr>
<?php endforeach; endforeach; ?></table></details>
<?php endif; ?>
<details class="cn-network"><summary>🛡️ 转发防护 · <?=count($guard['deny'])?> 条黑名单 · SMTP 25 <?=$guard['smtp']?'限制':'允许'?></summary>
<p>仅作用于此节点客户 IPv4 转发。黑名单双向优先于客户白名单。每行一个 IPv4 或 CIDR，最多 512 条，保存后完整替换。</p>
<form method="post"><fieldset <?=!$can('guard')?'disabled':''?> style="border:0">
<input type="hidden" name="cn_policy" value="<?=esc($id)?>">
<input type="hidden" name="cn_version" value="<?=esc($sync['revision'])?>">
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce??'')?>">
<textarea name="deny" rows="5" style="width:100%" aria-label="双向黑名单"><?=esc(implode("\n",$guard['deny']))?></textarea>
<select name="smtp" aria-label="客户 TCP 25 出站策略"><option value="1">阻止客户主动连接 TCP 25</option><option value="0" <?=$guard['smtp']?'':'selected'?>>允许 TCP 25 出站</option></select>
<button name="cn_action" value="guard">保存转发策略</button>
</fieldset></form></details>
