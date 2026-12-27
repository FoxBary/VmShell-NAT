<?php
use function CloudNAT\esc;
$hiddenMove=static function($fields)use($nonce){
    foreach (['cn_admin_token'=>$nonce]+$fields as $key=>$val)
        echo '<input type="hidden" name="'.esc($key).'" value="'.esc($val).'">';
};
$moveQueue=$p->migrationQueue();
if (isset($movePreview['choice']) && !isset($movePreview['holdId'])) array_unshift($moveQueue,$movePreview);
?>
<section <?=!empty($moveResult)?'data-move-result':''?>>
<h3>🔀 跨节点迁移 · NAT 转发</h3>
<p>仅迁移网络分配。请单独迁移虚拟机与磁盘，核对 WHMCS 绑定。撤销源转发会中断该服务。</p>
<form method="post" action="#cloudnat-tasks">
<?php $hiddenMove(['cn_action'=>'move-preview']); ?>
<label>服务 ID <input type="number" min="1" name="service" required></label>
<label>目标产品 ID <input type="number" min="1" name="product" required></label>
<label>目标节点 <select name="cn_policy" required><option value="">请选择</option>
<?php foreach ($p->nodes() as $name=>$unused): ?><option><?=esc($name)?></option><?php endforeach; ?></select></label>
<button>预览分配</button></form>
<?php if (isset($movePreview['message'])): ?><p role="status"><?=esc($movePreview['message'])?></p><?php endif; ?>
<?php if (isset($movePreview['errors'])) foreach ($movePreview['errors'] as $issue): ?><p role="alert">⚠ <?=esc($issue)?></p><?php endforeach; ?>
<?php foreach ($moveQueue as $m):
$heldNow=isset($m['holdId']); $staged=!empty($m['staged']);
$fields=['service'=>$m['service'],'cn_policy'=>$m['dest']]; ?>
<article><h3>#<?=esc($m['service'])?> · <?=esc($m['source'])?> → <?=esc($m['dest'])?> · <?=$staged?'源转发撤销中或已撤销':($heldNow?'预留至 '.gmdate('H:i:s',$m['expires']).' UTC':'未预留')?></h3>
<table><thead><tr><th>分配</th><th>入口</th><th>出口</th><th>SSH</th><th>业务端口</th></tr></thead><tbody>
<?php foreach (['原节点'=>$m['original'],'目标节点'=>$m['choice']] as $label=>$side): if (!$side) continue; ?>
<tr><td><?=$label?></td><td><?=esc($side['ingress'])?></td><td><?=esc($side['egress'])?></td><td><?=esc($side['ssh'])?></td><td><?=esc($side['first'])?> – <?=esc($side['last'])?></td></tr>
<?php endforeach; ?></tbody></table>
<?php foreach ($m['remap'] as $route=>$map): ?><div><?=esc($route)?> → 外部 <?=esc($map['external'])?> · 内部 <?=esc($map['internal'])?></div><?php endforeach; ?>
<?php if (!$heldNow && !$m['errors']): ?>
<form method="post" action="#cloudnat-tasks"><?php $hiddenMove($fields+['cn_action'=>'move-hold','digest'=>$m['digest'],'product'=>$m['product']]); ?><button>预留 15 分钟</button></form>
<?php elseif ($heldNow): ?>
<?php foreach ($m['versions'] as $node=>$rev): ?><p><?=esc($node)?> · <?=esc($m['issues'][$node]??'✓ 回执已核对')?></p><?php endforeach; ?>
<?php if ($staged): ?><p>源节点回执通过后重新采集库存。恢复原节点需保留原绑定，切换需匹配新 VMID 和私网地址。</p><?php endif; ?>
<?php foreach (($staged?['abort'=>'恢复原节点','transfer'=>'切换至目标节点']:['cancel'=>'取消预留','drain'=>'暂停并撤销源转发']) as $op=>$title):
$locked=$op==='abort'?isset($m['issues'][$m['source']]):($op!=='cancel' && $m['issues']); ?>
<form method="post" action="#cloudnat-tasks"><?php $hiddenMove($fields+['cn_action'=>'move-'.$op,'ticket'=>$m['holdId']]); ?>
<?php if ($op==='transfer'): ?><label>目标 VMID <input name="vmid" required></label><label>目标私网 IPv4 <input name="ip" required></label><?php endif; ?>
<label>输入服务 ID 确认 <input name="confirm_service" required pattern="<?=esc($m['service'])?>"></label>
<button <?=$locked?'disabled':''?>><?=$title?></button></form>
<?php endforeach; endif; ?></article>
<?php endforeach; ?></section>
