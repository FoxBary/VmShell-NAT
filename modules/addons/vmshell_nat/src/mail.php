<?php
use CloudNAT\Pool;
use function CloudNAT\esc;
$mode=['admin'=>'仅管理员','all'=>'管理员与客户'][getenv('CLOUDNAT_MAIL')?:'off']??'关闭';
$delivery=['disabled'=>'未启用','pending'=>'待发送','sending'=>'提交中','uncertain'=>'需核对投递','expired'=>'超过一天','failed'=>'失败','superseded'=>'服务已变化','accepted'=>'接口已接受'];
?>
<section><h3>📧 通知中心 · <?=$mode?></h3>
<p>通过 WHMCS 邮件接口投递。已接受不代表已到达收件箱。仅展示最近 40 条记录。</p>
<details class="cn-network"><summary>中英文邮件模板 · <?=count(Pool::TEMPLATES)?> 类</summary>
<?php foreach(Pool::TEMPLATES as $kind=>[$icon,$en,$cn]): ?>
<div><?=$icon?> <?=esc($cn)?> · <?=esc($en)?></div>
<?php endforeach; ?></details>
<table><tr><th>编号</th><th>通知</th><th>对象</th><th>状态</th><th>尝试</th><th>登记时间 UTC</th></tr>
<?php foreach($p->notices() as $mail): ?>
<tr><td>#<?=$mail['id']?></td><td><?=esc(Pool::TEMPLATES[$mail['kind']][2])?></td>
<td><?=$mail['service']?'服务 #'.$mail['service']:'管理员'?></td>
<td><?=esc($delivery[$mail['state']])?></td><td><?=$mail['attempts']?></td><td><?=gmdate('Y-m-d H:i:s',$mail['created'])?></td></tr>
<?php endforeach; ?></table></section>
