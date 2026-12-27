<?php use function CloudNAT\esc;
use CloudNAT\AdminAccess;
$role=$role??'viewer';
$can=static fn($operation)=>!empty($nonce) && AdminAccess::allowed($role,$operation);
?>
<style>
.cn{font:14px/1.6 system-ui;color:#172c46;background:#f3f6fa;padding:22px;border-radius:18px}
.cn header{padding:20px 26px;border-radius:14px;background:linear-gradient(105deg,#10253e,#174c68);color:white}
.cn h2{font:600 25px system-ui;color:white;margin:5px 0}.cn small{color:#66e4d4;letter-spacing:2px}
.cn .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:14px;margin:16px 0}
.cn article,.cn section{background:white;border:1px solid #dce6ee;border-radius:13px;padding:16px;overflow:auto;margin-bottom:8px}
.cn strong{display:block;font-size:26px;color:var(--c)}.cn h3{font-size:16px}
.cn table{width:100%;text-align:left;white-space:nowrap;font-variant-numeric:tabular-nums}
.cn th,.cn td{padding:10px;border-bottom:1px solid #e9eef4}.cn th{background:#f5f8fc}.cn code{color:#146482}
.cn-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:14px;align-items:end;margin:12px 0}
.cn-grid label{font-size:12px;color:#45617a}.cn-grid input,.cn-grid select,.cn-grid button{box-sizing:border-box;width:100%;display:block;border:1px solid #cddce6;border-radius:7px;height:36px;background:white;margin-top:5px;padding:6px 10px;font:14px system-ui}
.cn-grid button{background:#087a72;color:white;cursor:pointer}.cn-grid button:disabled{opacity:.6;cursor:default}
.cn-network{margin:15px 0;padding:16px;background:#f3f8fc;border:1px solid #dce7f0;border-radius:12px}
.cn-network summary{cursor:pointer;color:#1b5679;font-weight:600}.cn-network button{border:none;background:#175889;color:white;font-size:13px;border-radius:7px;padding:9px 16px;cursor:pointer}
.cn-network button:disabled{opacity:.55}.cn-network .cn-review{margin-top:12px;border-left:4px solid #c58923}.cn-network h4{color:#365d79;margin-bottom:0}

.cn{container-type:inline-size;font-size:13px;font-variant-numeric:tabular-nums}
.cn .cards{grid-template-columns:repeat(8,minmax(0,1fr));gap:10px}
.cn .cards article{border-top:3px solid var(--c);padding:12px;margin:0;font-size:12px;color:#364c64;background:linear-gradient(120deg,#fff,color-mix(in srgb,var(--c) 6%,white))}
.cn .cards strong{font:650 24px/1.25 system-ui;margin-top:8px}
.cn .cn-cap{display:grid;grid-template-columns:110px 1fr auto 100px;align-items:center;gap:16px;padding:9px 0;border-top:1px solid #edf2f7}
.cn .cn-cap meter{width:100%;height:17px}
.cn .cn-cap b{color:#057555;text-align:right}
@container(max-width:1080px){.cn .cards{grid-template-columns:repeat(4,1fr)}}
@container(max-width:680px){.cn .cards,.cn .cn-cap{grid-template-columns:repeat(2,1fr)}.cn .cn-cap span{grid-column:1/-1}.cn .cn-cap b{grid-area:1/2}.cn .cn-cap meter{grid-column:1/-1}}
.cn .cn-live{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 12px;padding:10px 14px;background:white;border:1px solid #dce6ee;border-radius:12px}
.cn .cn-live output{display:inline;margin-right:auto;color:#087966;font-weight:600;font-size:12px}
.cn .cn-live output[data-error]{color:#b33645}
.cn .cn-live button,.cn .cn-live select{font:inherit;padding:6px 10px;border-radius:8px;margin:0;width:auto}
.cn .cn-live select{background:#f2f6fb;color:#294863;border:1px solid #cfdceb}
</style>
<div class="cn">
<header><small>VMSHELL / CLOUDNAT</small><h2>网络资源中心</h2>当前权限 · <?=esc(AdminAccess::LABELS[$role])?>　端口分配与服务状态 · 显示控制端配置，节点生效情况须单独核验</header>
<?php
require __DIR__.'/summary.php';
?>
<?php require __DIR__.'/navigation.php'; require __DIR__.'/overview.php'; require __DIR__.'/enrollment.php'; require __DIR__.'/capacity.php'; ?>
<?php foreach($p->nodes() as $id=>$n):
$sync=$stock[$id]['sync'];$policy=$p->policy($id);
$status=$statuses[$id];
?>
<section data-node="<?=esc($id)?>" id="cn-<?=esc($id)?>"><h3><?=esc($id)?> · 入口 <?=esc(implode(' / ',array_merge([$n['ingress']],$n['extraIngress']??[])))?> → 出口 <?=esc(implode(' / ',array_unique(array_merge([$n['egress']],$n['slotEgress']??[]))))?></h3>
<?php if (!empty($n['allowFallback'])): $failed=$p->fallbackList($id); ?>
<p>出口切换策略 · <?= $failed ? esc(implode(' / ',$failed).' → '.$n['egress']) : '正常分配' ?> · 以节点回执为准</p>
<?php if (!empty($n['echoPeers'])): ?>
<div>双点探测 · <?= ($probes=$p->outletHealth($id))?'':'等待回执' ?>
<?php foreach ($probes as $probe): ?>
<span><?=esc($probe['ip'])?> · <?= !$probe['at'] || time()-$probe['at']>$policy['receiptTTL']?'无近期数据':$probe['score'].'/2' ?> · <?= $probe['manual']?'手动锁定':'自动' ?></span>
<?php endforeach ?></div>
<?php endif ?>
<?php endif ?>
<p><b><?=esc($status)?></b> · 目标版本 <?=esc($sync['revision'])?> · 已确认 <?=esc($sync['acknowledged'])?> · 最近成功 <?= $sync['ack_at'] ? gmdate('Y-m-d H:i:s',$sync['ack_at']).' UTC':'—' ?></p>
<p><?=esc($n['subnet'])?> · 每组 <?=esc($n['size'])?> 个 <?=$policy['protocol']==='both'?'TCP / UDP':esc(strtoupper($policy['protocol']))?> 端口 · 独立 SSH</p>
<?php foreach(['monitor','packages','settings','network'] as $part): ?>
<div data-view="<?=$part?>"><?php require __DIR__."/$part.php"; ?></div>
<?php endforeach; ?>
<div data-view="leases" class="cn-scroll">
<table><tr><th>服务</th><th>客户</th><th>VMID</th><th>内网 IPv4</th><th>SSH</th><th>业务端口</th><th>本月双向流量 · GiB</th><th>自定义</th><th>状态</th></tr>
<?php foreach($rows as $r): if($r['node']!==$id)continue; ?>
<tr data-state="<?=esc($r['state'])?>" data-first="<?=(int)$r['first']?>" data-last="<?=(int)$r['last']?>"><td>#<?=esc($r['service'])?></td><td>#<?=esc($r['owner'])?></td><td><?=esc($r['vmid']??'未绑定')?></td><td><?=esc($r['ip'])?></td><td><?=esc($p->inlet($id,$r['slot']))?>:<?=esc($r['ssh'])?></td><td><code><?=esc($r['first'])?> – <?=esc($r['last'])?></code></td><td><?php $usage=$p->usage($r['service'],$r['owner']); if ($usage): ?>
<?php if ($cap=$p->overageRate($r['service'],$r['owner'])): ?><b>超额限速 <?=$cap?> Mbps</b> · <?php endif; ?>
<?=number_format(($usage['up']+$usage['down'])/1073741824,3)?> / <?=$usage['limit']?$usage['limit']/1073741824:'∞'?>
<?=($usage['at']??0)<(time()-$policy['receiptTTL'])*1000?' · 过期':''?><?=$usage['gaps']?' · 缺口 '.$usage['gaps']:''?>
<?php else: ?>未采样<?php endif; ?></td><td><?=count(json_decode($r['overrides'],true))?></td><td><span class="cn-state"><?=esc(['active'=>'运行中','suspended'=>'已暂停','retired'=>'回收隔离'][$r['state']]??$r['state'])?></span></td></tr>
<?php endforeach; ?></table></div></section>
<?php endforeach; ?>
<div data-view="tasks"><?php require __DIR__.'/tasks.php'; ?></div>
<div data-view="mail"><?php require __DIR__.'/mail.php'; ?></div>
<div data-view="audit">
<?php require __DIR__."/trace-form.php"; ?>
<?php $results=['started'=>'待核实','denied'=>'权限拒绝','csrf'=>'令牌无效','accepted'=>'请求已处理','failed'=>'处理失败']; ?>
<?php if ($role==='owner' && ($reviews=$p->addonReview())): ?>
<section><h3>⚠️ 增购对账 · <?=count($reviews)?> 条待复核</h3>
<p>按最近一次成功对账展示。按附加实例编号核对 WHMCS 订单与付款信息，修复后由下一轮对账重新判断。连续次数按相同原因统计。</p>
<table><thead><tr><th>类型</th><th>附加实例</th><th>复核原因</th><th>连续次数</th><th>首次 UTC</th><th>最近 UTC</th></tr></thead><tbody>
<?php foreach ($reviews as $review): ?>
<tr><td><?=$review['kind']==='capacity'?'⚡ 容量':'📦 流量'?></td><td>#<?=esc($review['instance'])?></td>
<td><?=esc($review['reason'])?></td><td><?=esc($review['hits'])?></td>
<td><?=gmdate('Y-m-d H:i:s',$review['first_seen'])?></td><td><?=gmdate('Y-m-d H:i:s',$review['last_seen'])?></td></tr>
<?php endforeach; ?></tbody></table></section>
<?php endif; ?>
<?php if ($role==='owner' && ($quarantine6=$p->quarantinedUpgrades())): ?>
<section><h3>🔒 IPv6 增购退款隔离 · <?=count($quarantine6)?> 个</h3>
<p>到期后仍须核对撤销回执、旧客户机地址和静态邻居清理工单。此处仅供核查。</p>
<table><thead><tr><th>节点</th><th>服务</th><th>增购实例</th><th>地址</th><th>撤销版本</th><th>最早回收 UTC</th></tr></thead>
<tbody><?php foreach ($quarantine6 as $q6): ?>
<tr><td><?=esc($q6['node'])?></td><td>#<?=$q6['service']?></td><td>#<?=$q6['instance']?></td>
<td><code><?=esc($q6['address'])?></code></td><td><?=$q6['revision']?></td><td><?=gmdate('Y-m-d H:i:s',$q6['expires'])?></td></tr>
<?php endforeach; ?></tbody></table></section>
<?php endif; ?>
<?php if ($role==='owner' && ($purchases=$p->upgradeHistory())): ?>
<section><h3>⚡ 端口及带宽增购 · 最近 100 条 · UTC</h3>
<table><thead><tr><th>服务</th><th>账单</th><th>实例</th><th>业务端口</th><th>单向带宽</th><th>IPv6</th><th>权益</th><th>最近变更</th></tr></thead><tbody>
<?php foreach ($purchases as $purchase): ?>
<tr><td>#<?=$purchase['service']?></td><td>#<?=$purchase['invoice']?></td><td>#<?=$purchase['instance']?></td>
<td>+<?=$purchase['ports']?></td><td>+<?=$purchase['mbps']?> Mbps</td><td>+<?=$purchase['ipv6']?></td><td><?=$purchase['revoked']?'已回收':'已登记'?></td>
<td><?=gmdate('Y-m-d H:i:s',$purchase['revoked']??$purchase['created'])?></td></tr>
<?php endforeach; ?></tbody></table></section>
<?php endif; ?>
<?php if ($role==='owner' && ($credits=$p->topupHistory())): ?>
<section><h3>📦 流量加购 · 最近 100 条 · UTC</h3>
<input type="search" data-topup-filter aria-label="筛选加购记录" placeholder="月份、服务、账单或实例编号">
<table><thead><tr><th>月份</th><th>服务</th><th>账单</th><th>附加实例</th><th>额度</th><th>状态</th><th>最近操作</th></tr></thead><tbody>
<?php foreach ($credits as $credit): ?>
<tr data-credit><td><?=esc($credit['month'])?></td><td>#<?=esc($credit['service'])?></td>
<td>#<?=esc($credit['invoice'])?></td><td>#<?=esc($credit['instance'])?></td>
<td><?=esc($credit['gib'])?> GiB</td><td><?=$credit['revoked']?($credit['retired']?'⚪ 服务已终止':'🔴 已撤回'):($credit['month']===gmdate('Y-m')?'🟢 本月已登记':'⚪ 已到期')?></td>
<td><?=gmdate('Y-m-d H:i:s',$credit['revoked']??$credit['created'])?></td></tr>
<?php endforeach; ?></tbody></table></section>
<?php endif; ?>
<section><h3>管理员请求 · 最近 100 条 · UTC</h3>
<div class="cn-tools" data-audit-tools hidden>
<input type="search" aria-label="筛选管理员操作" placeholder="管理员编号、节点、任务或动作">
<select aria-label="按结果筛选"><option value="">全部结果</option>
<?php foreach($results as $code=>$label): ?><option value="<?=$code?>"><?=$label?></option><?php endforeach; ?>
</select><output aria-live="polite"></output></div>
<table><tr><th>时间</th><th>管理员</th><th>角色</th><th>动作</th><th>目标</th><th>结果</th></tr>
<?php foreach ($p->adminHistory() as $log): ?>
<tr data-result="<?=esc($log['result'])?>"><td><?=gmdate('Y-m-d H:i:s',$log['at'])?></td><td>#<?=esc($log['admin'])?></td>
<td><?=esc(AdminAccess::LABELS[$log['role']]??'—')?></td><td><?=esc($log['action'])?></td>
<td><?=esc($log['target']?:'—')?></td><td><?=esc($results[$log['result']]??'—')?></td></tr>
<?php endforeach; ?></table></section>
<section><h3>近期操作 · 最近 100 条 · UTC</h3>
<?php foreach($p->history() as $event): ?>
<div><?=gmdate('Y-m-d H:i:s',$event['at'])?> · #<?=esc($event['service'])?> · <?=esc($event['actor'])?> · <?=esc($event['action'])?></div>
<?php endforeach; ?></section></div></div></div>
<?php require __DIR__."/navigate.php"; ?>
</div>
