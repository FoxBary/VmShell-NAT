<?php
use CloudNAT\Pool;
use function CloudNAT\esc;
$nonce=$nonce??"";
$labels=Pool::NETWORK+Pool::DEPLOY;
$profile=$p->profile($id);
$hidden=static function()use($id,$sync,$nonce){
    echo '<input type="hidden" name="cn_policy" value="'.esc($id).'"><input type="hidden" name="cn_version" value="'.esc($sync['revision']).'"><input type="hidden" name="cn_admin_token" value="'.esc($nonce??'').'">';
};
$show=static fn($v)=>esc(is_array($v)?implode(', ',$v):$v);
$selected=isset($review)&&$review['id']===$id;
?>
<?php if (!empty($n["allowFallback"]) && $can("outlet-preview") && $stock[$id]["maintenance"]["paused"]!==2) require __DIR__."/outlet-form.php"; ?>
<details class="cn-network" <?=$selected||empty($nonce)?'open':''?>>
<summary>🌐 地址池与部署参数 · 预览后提交</summary>
<?php if($selected): ?>
<section class="cn-review">
<h3>变更预览 · <?=esc($id)?> · v<?=esc($review['rev'])?></h3>
<p>占用 <?=$review['occupied']?> 组（含隔离） · 扣除保留端口后可用容量 <?=$review['usable']?> 组 · 每户 <?=$review['after']['size']?> 个端口</p>
<table><tr><th>参数</th><th>当前值</th><th>拟修改为</th></tr>
<?php foreach($review['changes'] as $key=>[$from,$to]): ?>
<tr><td><?=$labels[$key]?></td><td><?=$show($from)?></td><td><?=$show($to)?></td></tr>
<?php endforeach; ?></table>
<?php if($review['blocked']): ?><b style="color:#b63638">仍有在用、暂停或隔离中的租约，不能调整地址池或接口。</b>
<?php else: ?>
<p>保存后需要重新生成并安装节点配置包。当前在线节点不会自动切换网卡或端口池。</p>
<form method="post"><?php $hidden(); ?><input type="hidden" name="cn_ticket" value="<?=esc($ticket)?>"><button name="cn_action" value="commit">确认保存新版本</button></form>
<?php endif; ?></section>
<?php endif; ?>
<form method="post">
<?php $hidden(); ?>
<fieldset <?=!$can('preview')?'disabled':''?> style="border:0;padding:0">
<?php foreach(['网络与产品'=>Pool::NETWORK,'节点同步'=>Pool::DEPLOY] as $title=>$group): ?>
<h4><?=esc($title)?></h4>
<?php if(!array_intersect_key($profile,$group)): ?><p>未导入 deployment.json，暂时只显示网络参数。</p><?php endif; ?>
<div class="cn-grid">
<?php foreach(array_intersect_key($group,$profile) as $key=>$label): ?>
<label><?=$label?><input <?=$key!=='reserved'?'required':''?> type="<?=is_int($profile[$key])?'number':'text'?>" name="config[<?=$key?>]" value="<?=$show($profile[$key])?>"></label>
<?php endforeach; ?></div>
<?php endforeach; ?>
<button name="cn_action" value="preview">预览变更影响</button>
</fieldset></form>
<?php foreach($p->versions($id) as $ver): ?>
<form method="post"><?php $hidden(); ?>
<input type="hidden" name="rollback" value="<?=esc($ver['id'])?>">
<p>v<?=esc($ver['revision'])?> · <?=gmdate('Y-m-d H:i:s',$ver['at'])?> UTC · admin/<?=esc($ver['admin'])?>　<button <?=!$can('rollback')?'disabled':''?> name="cn_action" value="rollback">预览撤销此版本及后续变更</button></p>
</form>
<?php endforeach; ?></details>
