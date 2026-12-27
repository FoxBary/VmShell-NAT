<?php
use function CloudNAT\esc;
$metrics=$p->monitor($id);
$agentInfo=$p->agentInfo($id);
$now=$metrics['current'];
$series=$metrics['series'];
$mark=['missing'=>'尚未采样','stale'=>'采样已过期','fresh'=>'采样有效'][$metrics['status']];
$fmt=static fn($k,$unit='')=>isset($now[$k])?number_format($now[$k],3).$unit:'—';
?>
<details class="cn-network" open>
<summary>📈 节点监控 · <?=esc($mark)?> · <?=$metrics['last']?gmdate('Y-m-d H:i:s',$metrics['last']).' UTC':'等待 Agent 上报'?></summary>
<?php if (($p->deployment($id)['monitorNativeBridge']??false)===true): ?>
<p>🛡️ 原生网桥 · <?=esc($p->bridgeHealth($id,$now))?></p>
<?php endif ?>
<p>Agent <?=esc($agentInfo['version']??'版本未知')?> · 关闭业务端口 <?= $agentInfo['close']?'可用':($agentInfo['fresh']?'未确认支持':'缺少近期回执') ?></p>
<?php if ($series): ?>
<div class="cn-grid">
<?php foreach (['cpu'=>'CPU 使用率','ram'=>'内存使用率','ct'=>'连接跟踪占用'] as $k=>$label): ?>
<article><?=$label?><strong style="--c:<?=($now[$k]??0)>=90?'#b43f31':'#137a78'?>"><?=isset($now[$k])?$now[$k].'%':'—'?></strong>
<?php if (isset($now[$k])): ?><meter aria-label="<?=$label?>" style="width:100%" min="0" high="90" optimum="25" max="100" value="<?=$now[$k]?>"></meter><?php endif; ?>
</article>
<?php endforeach; ?>
<article>1 分钟负载<strong style="--c:#395eb1"><?=isset($now['load100'])?number_format($now['load100']/100,2):'—'?></strong></article>
</div>
<p>转发规则核对 · <?=esc(['initial'=>'首次记录','matched'=>'与上轮一致','updated'=>'已应用新策略','changed-before'=>'应用前发现差异','unreadable-before'=>'应用前无法读取','unreadable-after'=>'应用后无法读取','mismatch-after'=>'重放后仍有差异','invalid-proof'=>'本地校验记录无效','write-failed'=>'校验记录写入失败','apply-failed'=>'应用失败'][$now['table_status']??'']??'无近期数据')?></p>
<p>出口连接采样 <?=esc(['partial'=>'部分采样','sampled'=>'完成本轮采样','unavailable'=>'不可用'][$now['flow_status']??'']??'未上报')?></p>
<p>最近采样的网关防护
<?php foreach (['isolateGateway'=>'网关隔离','gatewayDNS'=>'内网 DNS','gatewayNTP'=>'内网 NTP','sessionFence'=>'会话隔离'] as $field=>$name): ?>
 · <?=$name?> <?=isset($now[$field])?($now[$field]?'开启':'关闭'):'未上报'?>
<?php endforeach; ?>
 · 每户出站 SYN <?=isset($now['maxNewTCP'])?($now['maxNewTCP']?$now['maxNewTCP'].' / 秒':'不限'):'未上报'?></p>
<p>公网接口 <?=esc($now['wan']??'—')?> · 入站 <?=$fmt('rx',' Mbps')?> · 出站 <?=$fmt('tx',' Mbps')?> · 连接跟踪 <?=$now['ct_count']??'—'?> / <?=$now['ct_max']??'—'?> · 上个区间丢包 Rx / Tx <?=$now['rx_lost']??'—'?> / <?=$now['tx_lost']??'—'?></p>
<?php $peak=max(array_merge([0],array_column($series,'rx'),array_column($series,'tx'))); ?>
<?php if (array_column($series,'rx') || array_column($series,'tx')): ?>
<svg viewBox="0 0 610 94" role="img" aria-label="近期带宽变化，蓝色入站，绿色出站" style="display:block;width:100%;max-height:156px;background:white;border-radius:10px">
<?php foreach ([15,50,85] as $y): ?><path d="M0 <?=$y?>H610" stroke="#e3edf5"/><?php endforeach; ?>
<?php foreach ($series as $i=>$point): foreach (['rx'=>'#2874ca','tx'=>'#0a9584'] as $key=>$color):
if (!isset($point[$key])) continue;
$height=round(80*$point[$key]/max(0.001,$peak),2); ?>
<rect x="<?=10*$i+($key==='rx'?0:4)?>" y="<?=85-$height?>" width="4" height="<?=max(1,$height)?>" fill="<?=$color?>"><title><?=gmdate('H:i:s',$point['at'])?> UTC · <?=$key?> <?=$point[$key]?> Mbps</title></rect>
<?php endforeach; endforeach; ?></svg>
<p>🔵 入站　🟢 出站 · 最近 <?=count($series)?> 个采样点 · 峰值 <?=$peak?> Mbps · 按采样顺序显示</p>
<?php endif; ?>
<?php endif; ?>
<div>节点整体数据，非客户计费流量。空值表示缺少可用样本。</div>
</details>
<?php $alerts=$p->alerts($id); $labels=['native-bridge'=>'原生网桥防护异常','ingress'=>'SSH 公网入口核验','port-support'=>'已配置关闭端口，但节点能力未确认','tables'=>'转发规则运行状态异常','risk-refresh'=>'风险地址刷新超时','echo-stale'=>'出口探测数据缺失或过期','echo-default'=>'默认出口探测异常','echo-primary'=>'主出口探测异常','fallback'=>'已切至备用出口','flow'=>'出口采样缺失或不完整','boundary'=>'网关防护与部署参数不符','inventory'=>'全局虚拟机清单异常','heartbeat'=>'监控采样缺失','receipt'=>'缺少有效回执','apply'=>'规则应用失败','cpu'=>'CPU 使用率高','ram'=>'内存使用率高','ct'=>'连接跟踪占用高']; ?>
<?php if ($alerts): ?>
<details class="cn-network" open><summary>🔔 健康事件 · <?=count(array_filter($alerts,fn($a)=>!$a['closed']))?> 项待恢复</summary>
<?php foreach($alerts as $alert): ?>
<div><?= $alert['closed']?(str_contains($alert['detail'],' / monitoring stopped: ')?'⚪ 监控停止':'🟢 已恢复'):'🔴 待恢复'?> · <?=esc($labels[explode('/',$alert['kind'])[0]]??$alert['kind'])?> · <?=esc($alert['detail'])?> · <?=gmdate('m-d H:i:s',$alert['opened'])?> → <?=gmdate('m-d H:i:s',$alert['closed']??$alert['last_seen'])?> UTC</div>
<?php endforeach; ?></details>
<?php endif; ?>

<?php if ($checks=$p->ingressChecks($id)): ?>
<details class="cn-network"><summary>🌐 SSH 公网入口核验 · <?=count($checks)?> 项</summary>
<p>仅检查 SSH 协议响应。未验证密码、主机身份或实际登录。超过 15 分钟或配置版本变化后须复验。</p>
<table><thead><tr><th>服务</th><th>端口</th><th>来源</th><th>最近核验 UTC</th><th>响应</th><th>连续失败</th></tr></thead><tbody>
<?php $syncCheck=$p->syncState($id); foreach ($checks as $check): ?>
<tr><td>#<?=$check['service']?></td><td><?=$check['port']?></td><td><?=esc($check['source'])?></td>
<td><?=gmdate('m-d H:i:s',$check['checked'])?></td>
<td><?=$check['checked']<time()-900 || $check['revision']!==$syncCheck['revision']?'待复验':($check['failures']?'⚠️ 无有效响应':'✅ SSH · '.$check['ms'].' ms')?></td>
<td><?=$check['failures']?></td></tr>
<?php endforeach; ?></tbody></table></details>
<?php endif ?>
