<?php
use function CloudNAT\esc;
$param=static fn($k,$fallback='')=>is_string($_POST[$k]??null)?trim($_POST[$k]):$fallback;
$ipQuery=$param('trace_ip');
$when=$param('trace_at',gmdate('Y-m-d H:i:s'));
$proto=$param('trace_proto','tcp');
$outbound=$param('trace_direction')==='out';
$flowAccess=in_array($role,['owner','security'],true);
$portQuery=$param('trace_port');
?>
<section>
<h3>🔎 历史端口归属 · UTC</h3>
<p>入口依据规则回执。出口依据单独启用的连接采样。成功回执表示节点已应用规则，不证明发生过连接。</p>
<form method="post" data-trace>
<input type="hidden" name="cn_admin_token" value="<?=esc($nonce??'')?>">
<div class="cn-grid">
<?php if ($flowAccess): ?><label>查询方向<select name="trace_direction"><option value="in">入口映射</option><option value="out" <?=$outbound?'selected':''?>>出口采样 ±5 分钟</option></select></label><?php endif; ?>
<label>公网 IPv4<input name="trace_ip" required maxlength="15" value="<?=esc($ipQuery)?>" placeholder="203.0.113.10"></label>
<label>端口<input name="trace_port" type="number" min="1" max="65535" required value="<?=esc($portQuery)?>"></label>
<label>协议<select name="trace_proto"><option value="tcp">TCP</option><option value="udp" <?=$proto==='udp'?'selected':''?>>UDP</option></select></label>
<label>时间 · UTC<input name="trace_at" required value="<?=esc($when)?>" placeholder="YYYY-MM-DD HH:MM:SS"></label>
<button name="cn_trace" value="1" <?=empty($nonce)?'disabled':''?>>查询归属</button>
</div></form>
<?php if (isset($_POST['cn_trace']) && !empty($nonce)): ?>
<div data-trace-result role="status">
<?php
$traceRequest=null;
$traceOk=false;
try {
    $traceToken=hash_equals($nonce,$param('cn_admin_token'));
    $denied=$outbound && !$flowAccess;
    $traceRequest=$p->beginRequest($admin,$role,'trace',$outbound?'outbound':'inbound',!$traceToken?'csrf':($denied?'denied':'started'));
    if ($denied) throw new RuntimeException('出口记录仅限主管理员和安全策略管理员查询');
    if (!$traceToken) throw new RuntimeException('请刷新页面后重新查询');
    $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$when,new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d H:i:s')!==$when) throw new RuntimeException('UTC 时间格式无效');
    if ($outbound) {
        $flows=$p->traceOutbound($ipQuery,(int)filter_var($portQuery,FILTER_VALIDATE_INT),$proto,$date->getTimestamp());
        $traceOk=true;
        echo '<p>仅展示前后五分钟内的采样。短连接可能遗漏，未命中不能排除访问。请与对端地址和端口核对。</p>';
        if (!$flows) echo '<p>没有可匹配的出口样本。</p>';
        if (count($flows)>100) echo '<p>结果超过 100 条，仅显示最近 100 条。</p>';
        foreach (array_slice($flows,0,100) as $flow): ?>
        <article><?=gmdate('Y-m-d H:i:s',$flow['at'])?> UTC · <?=esc($flow['node'])?> · 客户 #<?=$flow['owner']?> · 服务 #<?=$flow['service']?>
        <br><code><?=esc($flow['ip'])?>:<?=$flow['source']?> → <?=esc($flow['egress'])?>:<?=$flow['port']?> → <?=esc($flow['peer'])?>:<?=$flow['dest']?></code></article>
        <?php endforeach;
    } else {
    $trace=$p->traceInbound($ipQuery,(int)filter_var($portQuery,FILTER_VALIDATE_INT),$proto,$date->getTimestamp());
    $traceOk=true;
    if (!$trace['observations']) echo '<p>此时间没有有效回执，无法判断归属。</p>';
    if ($trace['observations']>1) echo '<p>同秒发生版本切换或存在多条观测，请结合日志复核，不能唯一归属。</p>';
    if ($trace['observations'] && !$trace['matches']) echo '<p>所查协议及端口在对应回执中没有活动映射。</p>';
    foreach ($trace['matches'] as $hit): ?>
    <article>客户 #<?=$hit['owner']?> · 服务 #<?=$hit['service']?> · <?=esc($hit['node'])?> / <?=esc($hit['vmid']??'未绑定 VMID')?> · 目标 <code><?=esc($hit['ip'])?>:<?=$hit['destination']?></code>
    <br>规则版本 <?=$hit['revision']?> · 首次回执 <?=gmdate('Y-m-d H:i:s',$hit['first_seen'])?> · 最近回执 <?=gmdate('Y-m-d H:i:s',$hit['last_seen'])?></article>
    <?php endforeach;
    }
} catch(Throwable $error) {echo esc(get_class($error)===RuntimeException::class?$error->getMessage():'查询失败，请核对输入');}
finally {if ($traceRequest!==null && $traceToken) $p->endRequest($traceRequest,$traceOk);} ?>
</div><?php endif; ?>
</section>
