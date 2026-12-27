<?php
use function CloudNAT\{esc,pool};
$policy=pool()->policy($r['node']);
$protos=$policy['protocol']==='both'?['tcp','udp']:[$policy['protocol']];
$zh=str_starts_with(strtolower((string)($_SESSION['Language']??$vars['language']??'english')),'chin') || str_starts_with(strtolower($_SESSION['Language']??''),'zh');
$t=static fn($en,$cn)=>$zh?$cn:$en;
$subscription=pool()->subscription($id);
$policy['maxMaps']=pool()->allowance($id,$r['node']);
$ipv6=pool()->addresses($id,$client);
$canClose=pool()->agentInfo($r['node'])['close'];
$rules=json_decode($r['overrides'],true,512,JSON_THROW_ON_ERROR);
$publicInlet=pool()->inlet($r['node'],$r['slot']);
$ssh="ssh -p {$r['ssh']} root@{$publicInlet}";
$sync=pool()->syncState($r['node']);
$confirmed=$sync['ack_at']<=time() && !$sync['error'] && $sync['acknowledged']===$sync['revision'] && $sync['ack_at']>=time()-$policy['receiptTTL'];
$cap=pool()->overageRate($id,$client);
$fields=[
    ['🌐 '.$t('Public Ingress','公网入口'),$publicInlet],
    ['↗ '.($confirmed && $r['state']==='active'?$t('Outbound IP','出口地址'):$t('Configured Outbound IP','配置出口地址'))
        .(isset($n['dedicatedProducts'])?' · '.(in_array($subscription['product']??null,$n['dedicatedProducts'],true)?$t('Dedicated','独立'):$t('Shared','共享')):''),pool()->outlet($r['node'],$r['slot'])],
    ['🏠 '.$t('Private IP','内网地址'),$r['ip']],
    ['⚡ '.$t('Bandwidth per Direction','单方向带宽'),$cap?$cap.' Mbps · '.$t('Quota Limit','超额限速').' · '.($confirmed?$t('Applied','已应用'):$t('Pending','待确认')):(($subscription['mbps']??0)?$subscription['mbps'].' Mbps':$t('No Plan Cap','套餐不限速'))],
    ['🔑 SSH',$ssh],
    ['🔌 '.strtoupper(implode(' + ',$protos)),$r['first'].'–'.$r['last']],
    ['📦 '.$t('Port Count','业务端口数'),(string)($r['last']-$r['first']+1)]
];
foreach ($ipv6 as $v) $fields[]=['🌍 IPv6 · '.$t('Reserved Only','仅预留'),$v];
?>
<style>
.cn-c{--bg:#f0f5fa;--panel:white;--ink:#1a3451;--sub:#496380;--accent:#006a64;background:var(--bg);color:var(--ink);padding:16px;border-radius:16px;font:14px/1.55 system-ui;margin:12px 0}
.cn-c header,.cn-c .cn-line,.cn-c form{display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between}
.cn-c header{background:linear-gradient(110deg,#112c50,#126e77);border-radius:12px;padding:18px;color:white}
.cn-c header b{font-size:19px}.cn-c header span{padding:4px 10px;background:#ffffff20;border-radius:20px}
.cn-c .cn-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,245px),1fr));gap:10px;margin:12px 0}
.cn-c article,.cn-c details{border-radius:12px;padding:14px;background:var(--panel);min-width:0}
.cn-c article{border-top:3px solid #2894ac}.cn-c article:nth-child(3n+2){border-color:#9070d8}.cn-c article:nth-child(3n){border-color:#19a185}
.cn-c .cn-line{margin-top:8px}.cn-c samp{overflow-wrap:anywhere;font:600 14px/1.5 monospace;flex:1;min-width:120px}
.cn-c button,.cn-c input,.cn-c select{padding:7px 10px;border:1px solid #8095ad66;border-radius:8px;background:var(--bg);color:var(--ink);font:inherit}
.cn-c button,.cn-c summary{cursor:pointer;color:var(--accent);font-weight:600}.cn-c form{align-items:end;justify-content:start;margin:12px 0}
.cn-c label{color:var(--sub);font-size:13px;flex:1;min-width:100px}.cn-c input,.cn-c select{display:block;width:100%;box-sizing:border-box}
.cn-c button[type=submit]{background:#067469;color:white}.cn-c .cn-note{color:var(--sub);font-size:13px;margin:8px 0}
@media(prefers-color-scheme:dark){.cn-c{--bg:#102036;--panel:#1b314c;--ink:#ecf6ff;--sub:#bed3e7;--accent:#7ce6d0}}
</style>
<section class="cn-c">
<header><b>CloudNAT · #<?=esc($id)?> <?=esc($subscription['name']??'')?></b>
<span><?=$r['state']==='active'?$t('Active','已启用'):$t('Suspended','已暂停')?> · <?=$confirmed?$t('Rules Acknowledged','规则已回执'):$t('Awaiting Confirmation','等待节点确认')?></span></header>
<?php if ($bonus=$subscription['upgrades']??null): ?>
<article>⚡ <?=$t('Included Add-ons','已计入增购')?> · +<?=(int)$bonus['ports']?> <?=$t('Ports','业务端口')?> · +<?=(int)$bonus['mbps']?> Mbps · +<?=(int)$bonus['ipv6']?> IPv6</article>
<?php endif; ?>
<?php $usage=pool()->usage($id,$client); ?>
<article style="margin:12px 0">
<b>📈 <?=$t('Monthly Traffic','本月流量')?> · <?=gmdate('Y-m')?> UTC</b>
<?php if (!empty($subscription['overageMbps'])): ?>
<div class="cn-note"><?=esc($t('After quota, per direction until next UTC month','超额后每方向限速，下个 UTC 月恢复'))?> · <?=(int)$subscription['overageMbps']?> Mbps</div>
<?php endif; ?>
<?php if ($usage): ?>
<div class="cn-line">
<span>↑ <?=number_format($usage['up']/1073741824,3)?> GiB</span>
<span>↓ <?=number_format($usage['down']/1073741824,3)?> GiB</span>
<b><?=number_format(($usage['up']+$usage['down'])/1073741824,3)?> / <?=$usage['limit']?$usage['limit']/1073741824:'∞'?> GiB</b>
</div>
<?php if ($usage['limit']): ?>
<meter aria-label="Traffic" style="width:100%" min="0" max="100" high="80" optimum="20" value="<?=min(100,100*($usage['up']+$usage['down'])/$usage['limit'])?>"></meter>
<?php endif; ?>
<div class="cn-note"><?=$t('Sampling gaps','采样缺口')?> <?=$usage['gaps']?> · <?=($usage['at']??0)<(time()-$policy['receiptTTL'])*1000?$t('Stale','已过期'):gmdate('m-d H:i:s',intdiv($usage['at'],1000)).' UTC'?> · <?=$t('Estimated, not billed','仅供参考，未扣费')?></div>
<?php else: ?>
<div class="cn-note"><?=$t('Waiting for verified interface readings','等待核实网卡并采样')?> · <?=$t('Plan limit','套餐额度')?> <?=($subscription['trafficGiB']??0)?:'∞'?> GiB</div>
<?php endif; ?>
<?php if ($bonus=pool()->extraGiB($id,$client)): ?>
<div class="cn-note">📦 <?=$t('Extra Traffic This Month','本月加购流量')?> +<?=$bonus?> GiB · <?=gmdate('Y-m')?> UTC</div>
<?php endif; ?></article>
<?php if (isset($batchError)): ?>
<div role="alert"><?= $batchError==='stale'?$t('Rules changed. Review the latest list and preview again.','规则已更新，请核对最新列表后重新预览。'):$t('Nothing saved. Check syntax, duplicate ports, assigned range and quota.','未保存。请检查格式、重复端口、分配范围和配额。') ?></div>
<?php elseif (isset($batchPreview)): ?>
<div role="status"><?= $batchPreview?$t('Preview only · Not saved','仅预览 · 尚未保存'):$t('No changes','没有变化') ?></div>
<?php elseif ($msg): ?><div role="status"><?=$t('Saved · Pending Node Sync','已保存，等待节点同步')?></div><?php endif; ?>
<div class="cn-tiles">
<?php foreach($fields as [$label,$value]): ?>
<article><?=esc($label)?><div class="cn-line"><samp><?=esc($value)?></samp>
<button type="button" data-copy><?= $t('Copy','复制') ?></button></div></article>
<?php endforeach; ?>
</div>
<?php if ($r['state']==='active'): ?>
<details><summary>🛡️ <?=$t('SSH Source Allowlist','SSH 来源白名单')?> · <?=count(pool()->sources($id,$client))?></summary>
<p><?=$t('Up to 16 IPv4 addresses or CIDRs. Include your own IP before saving. Empty allows all sources subject to node policy. Applies to the configured guest SSH port, including aliases.','最多 16 个 IPv4 或网段。保存前请包含当前出口 IP。留空允许所有符合节点策略的来源。限制同样适用于映射到 SSH 内部端口的其他入口。')?></p>
<form method="post">
<input type="hidden" name="cn_service" value="<?=esc($id)?>">
<input type="hidden" name="cn_nonce" value="<?=esc($nonce)?>">
<input type="hidden" name="cn_revision" value="<?=$sync['revision']?>">
<textarea name="cn_sources" aria-label="SSH IPv4" rows="4" style="width:100%"><?=esc(implode("\n",pool()->sources($id,$client)))?></textarea>
<button type="submit"><?=$t('Save Allowlist','保存白名单')?></button>
</form></details>
<?php endif; ?>
<?php if ($r['state']==='active' && $policy['custom'] && $policy['maxMaps']>0): ?>
<details open><summary>🔀 <?=$t('Custom Forwarding','自定义转发')?> · <?=count($rules)?> / <?=$policy['maxMaps']?></summary>
<?php foreach($rules as $key=>$value): [$type,$port]=explode('/',$key); ?>
<div class="cn-line"><samp><?=esc($key)?> → <?=esc($value==='off'?$t('Closed','已关闭'):$value)?></samp>
<button type="button" data-edit="<?=esc($key)?>" data-value="<?=esc($value)?>"><?=$t('Edit','编辑')?></button>
<button type="button" data-edit="<?=esc($key)?>" data-value=""><?=$t('Reset','恢复同端口')?></button></div>
<?php endforeach; ?>
<form method="post" autocomplete="off">
<input type="hidden" name="cn_service" value="<?=esc($id)?>">
<input type="hidden" name="cn_nonce" value="<?=esc($nonce)?>">
<input type="hidden" name="cn_revision" value="<?=$sync['revision']?>">
<label><?=$t('Protocol' ,'协议')?><select name="cn_protocol"><?php foreach($protos as $proto): ?><option><?=esc($proto)?></option><?php endforeach; ?></select></label>
<label><?=$t('Public Port','公网端口')?><input required type="number" min="<?=$r['first']?>" max="<?=$r['last']?>" name="cn_src"></label>
<label><?=$t('Guest Port','内部端口')?><input type="number" min="1" max="65535" name="cn_dst"></label>
<label><input type="checkbox" name="cn_close" value="1" <?=$canClose?'':'disabled'?>> <?=$t('Close Public Port','关闭公网端口')?></label>
<button type="submit"><?=$t('Save','保存')?></button>
</form>
<div class="cn-note"><?=$t('Save with a blank guest port to restore same-port forwarding. This does not block the port.','内部端口留空后保存，恢复同端口转发。该操作不会关闭端口。')?></div>
<?php if (!$canClose): ?>
<p role="status"><?=$t('Closing new ports is unavailable until the node confirms support. Existing closure rules are retained.','节点尚未确认支持，暂不可新增关闭规则。已有关闭配置会保留。')?></p>
<?php endif ?>
<details <?=isset($batchPreview)?'open':''?>>
<summary>📋 <?=$t('Batch Edit','批量编辑')?></summary>
<p><?=$t('One rule per line. Use off to close, - to restore same-port forwarding. Unlisted rules stay unchanged.','每行一条，使用 off 关闭，使用 - 恢复同端口转发。未列出的规则保持不变。')?></p>
<form method="post">
<input type="hidden" name="cn_service" value="<?=esc($id)?>">
<input type="hidden" name="cn_nonce" value="<?=esc($nonce)?>">
<input type="hidden" name="cn_revision" value="<?=$sync['revision']?>">
<textarea name="cn_lines" required maxlength="4096" aria-label="TCP / UDP" style="width:100%;font-family:monospace" rows="5" placeholder="tcp <?=$r['first']?> 443&#10;udp <?=$r['first']?> -"><?=esc($text??implode("\n",array_map(static fn($k,$v)=>str_replace('/',' ',$k).' '.$v,array_keys($rules),$rules)))?></textarea>
<button type="submit" name="cn_batch" value="preview"><?=$t('Preview Changes','预览变更')?></button>
</form>
<?php if (!empty($batchPreview)): ?>
<?php foreach ($batchPreview as $k=>[$before,$after]): ?>
<div class="cn-line"><samp><?=esc($k)?></samp><b><?=esc($before??$t('Default','默认'))?> → <?=esc($after??$t('Default','默认'))?></b></div>
<?php endforeach ?>
<form method="post">
<input type="hidden" name="cn_service" value="<?=esc($id)?>">
<input type="hidden" name="cn_nonce" value="<?=esc($nonce)?>">
<input type="hidden" name="cn_revision" value="<?=$revision?>">
<input type="hidden" name="cn_ticket" value="<?=esc($batchTicket)?>">
<button type="submit" name="cn_batch" value="commit"><?=$t('Apply Preview','应用预览中的变更')?> · <?=count($batchPreview)?></button>
</form>
<?php endif ?>
</details>
</details>
<?php endif; ?>
<details><summary>📖 <?=$t('Connection Guide','连接指南')?></summary>
<p><?=$t('Use the public ingress and the dedicated SSH port. For other services, listen on the guest port and allow it in the guest firewall.','使用公网入口和专用 SSH 端口登录。其他服务需监听对应内部端口，并在虚拟机防火墙中放行。')?></p>
<button type="button" data-export><?=$t('Download Connection Details','下载连接信息')?></button>
</details>
<script>
(()=>{
 const root=document.currentScript.parentElement;
 const closePort=root.querySelector('[name=cn_close]');
 if(closePort)closePort.addEventListener('change',()=>{
    closePort.form.elements.cn_dst.disabled=closePort.checked;
 });
 root.querySelector('[name=cn_lines]')?.addEventListener('input',()=>{
   const commit=root.querySelector('[name=cn_batch][value=commit]');
   if(commit)commit.disabled=true;
 });
 root.addEventListener('click',async e=>{
   const b=e.target.closest('button');
   if(!b)return;
   if(b.hasAttribute('data-copy')){
     const text=b.previousElementSibling.textContent;
     try{await navigator.clipboard.writeText(text);b.textContent='✓'}
     catch{window.prompt('<?=$t('Copy','复制')?>',text)}
   }else if(b.dataset.edit){
     const form=root.querySelector('[name=cn_src]').form, [type,port]=b.dataset.edit.split('/');
     form.elements.cn_protocol.value=type;
     form.elements.cn_src.value=port;
     form.elements.cn_dst.value=b.dataset.value==='off'?'':b.dataset.value;
     if(form.elements.cn_close.disabled && b.dataset.value==='off'){
       form.elements.cn_dst.focus();
       form.elements.cn_dst.required=true;
       return;
     }
     form.elements.cn_dst.required=false;
     form.elements.cn_close.checked=b.dataset.value==='off';
     form.elements.cn_dst.disabled=form.elements.cn_close.checked;
     (form.elements.cn_close.checked?form.elements.cn_close:form.elements.cn_dst).focus();
   }else if(b.hasAttribute('data-export')){
     const a=document.createElement('a');
     const data=Array.from(root.querySelectorAll('.cn-tiles article'),x=>x.firstChild.textContent+' '+x.querySelector('samp').textContent);
     a.download='CloudNAT-<?=intval($id)?>.txt';
     a.href=URL.createObjectURL(new Blob([data.join('\n')],{type:'text/plain'}));
     a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000);
   }
 });
})();
</script>
</section>
