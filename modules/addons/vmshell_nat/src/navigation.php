<style>
.cn [hidden]{display:none!important}
.cn .cn-shell{display:grid;grid-template-columns:166px minmax(0,1fr);gap:16px;margin-top:16px}
.cn .cn-rail{align-self:start;position:sticky;top:64px;background:#122c45;border-radius:14px;padding:10px}
.cn .cn-rail a{display:flex;align-items:center;padding:11px;gap:10px;color:#d4e5f4;text-decoration:none;border-radius:8px;margin:3px 0;white-space:nowrap}
.cn .cn-rail a:hover{background:#203f59}
.cn .cn-rail [aria-current]{background:#146d72;color:white;font-weight:650;box-shadow:inset 3px 0 #53e3c2}
.cn .cn-rail span{font-size:16px}
.cn .cn-shell h3{margin:4px 0 14px}
.cn .cn-shell .cards{margin-top:0}
.cn .cn-tools{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;color:#355573}
.cn .cn-tools :is(select,input,button){font:inherit;padding:7px 10px;color:#173e58;border:1px solid #bfcedc;border-radius:8px;background:white;min-width:0;max-width:100%;box-sizing:border-box}
.cn .cn-tools input{flex:1 1 190px}
.cn .cn-tools button{cursor:pointer}
.cn .cn-tools output{color:#08766c;font-weight:600}
.cn .cn-scroll{overflow-x:auto}
.cn .cn-scroll tbody tr:hover{background:#f3fafe}
.cn .cn-state{color:#087156;background:#e5f8f1;padding:3px 8px;border-radius:10px;white-space:nowrap}
.cn [data-state=suspended] .cn-state{background:#fff3de;color:#984e07}
.cn [data-state=retired] .cn-state{background:#f4edff;color:#663b90}
.cn .cn-dirty{font-size:12px;background:#fff3de;padding:6px 10px;color:#804500;border-radius:8px;margin-bottom:12px}
.cn .cn-rail a:focus-visible,.cn .cn-tools :focus-visible{outline:3px solid #26b6ce;outline-offset:2px}
@container(max-width:1250px){.cn .cn-shell .cards{grid-template-columns:repeat(4,minmax(0,1fr))}}
@container(max-width:850px){.cn .cn-shell{display:block}.cn .cn-rail{position:static;display:flex;overflow:auto;margin-bottom:12px;padding:5px}.cn .cn-rail a{padding:7px 10px}}
@container(max-width:550px){.cn .cn-shell .cards{grid-template-columns:repeat(2,minmax(0,1fr))}.cn .cn-shell h3{font-size:14px;overflow-wrap:anywhere}.cn .cn-grid{grid-template-columns:1fr}.cn .cn-grid label,.cn fieldset{min-width:0}.cn .cn-network{padding:9px}}
</style>
<div class="cn-shell">
<noscript><style>.cn .cn-shell{display:block}.cn .cn-rail{display:none}</style></noscript>
<nav class="cn-rail" aria-label="CloudNAT 管理">
<?php foreach (['overview'=>['📊','资源概览'],'leases'=>['🔌','端口与租约'],'monitor'=>['📈','监控告警'],'packages'=>['📦','产品套餐'],'settings'=>['🛡️','策略与安全'],'network'=>['🌐','网络部署'],'tasks'=>['📋','任务队列'],'mail'=>['✉️','邮件通知'],'audit'=>['🕒','操作审计']] as $key=>[$icon,$label]): ?>
<a href="#cloudnat-<?=$key?>" data-page="<?=$key?>"><span aria-hidden="true"><?=$icon?></span><?=$label?></a>
<?php endforeach; ?>
</nav>
<div style="min-width:0">
<div class="cn-dirty" hidden role="status">有未提交的修改，切换分区会保留输入。提交表单或刷新会重载整个页面。</div>
<div class="cn-tools" data-toolbar hidden>
<label>节点 <select data-node-filter><option value="">全部节点</option>
<?php foreach(array_keys($stock) as $key): ?><option><?=CloudNAT\esc($key)?></option><?php endforeach; ?></select></label>
<input type="search" data-search aria-label="查找租约" placeholder="服务、客户、VMID、IP 或端口">
<select data-state-filter aria-label="租约状态"><option value="">全部状态</option><option value="active">运行中</option><option value="suspended">已暂停</option><option value="retired">回收隔离</option></select>
<button type="button" data-clear>重置</button>
<output aria-live="polite"></output>
</div>
