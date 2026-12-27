<script>
(()=>{
 const root=document.currentScript.closest('.cn');
 const one=q=>root.querySelector(q),all=q=>Array.from(root.querySelectorAll(q));
 const links=all('[data-page]'),nodes=all('[data-node]'),toolbar=one('[data-toolbar]');
 const picker=one('[data-node-filter]'),query=one('[data-search]'),state=one('[data-state-filter]');
 const product=one('[data-capacity-product]');
 function capacity(){
   if(!product)return;
   let total=0;
   all('[data-capacity-node]').forEach(row=>{
     row.hidden=!!picker.value && picker.value!==row.dataset.capacityNode ||
       !!product.value && product.value!==row.dataset.product;
     if(!row.hidden)total+=Number(row.dataset.qty);
   });
   one('[data-capacity-total]').textContent=product.value?'该产品剩余 '+total+' 组':'各套餐共享库存，请勿相加';
 }
 if(product)product.onchange=capacity;
 const valid=id=>links.some(a=>a.dataset.page===id);
 const topup=one('[data-topup-filter]');
 if(topup)topup.oninput=()=>all('[data-credit]').forEach(row=>row.hidden=!row.textContent.includes(topup.value.trim()));
 const audit=one('[data-audit-tools]');
 const auditText=audit.querySelector('input'),auditResult=audit.querySelector('select');
 function filterAudit(){
   let shown=0;
   const needle=auditText.value.trim().toLowerCase();
   all('[data-result]').forEach(row=>{
     row.hidden=(auditResult.value!=='' && row.dataset.result!==auditResult.value) ||
       !row.textContent.toLowerCase().includes(needle);
     if(!row.hidden)shown++;
   });
   audit.querySelector('output').textContent=shown+' 条记录';
 }
 auditText.oninput=auditResult.onchange=filterAudit;
 filterAudit();audit.hidden=false;
 let active='overview';
 function render(){
   capacity();
   const resource=['monitor','packages','network','settings','leases'].includes(active);
   const leases=active==='leases';
   toolbar.hidden=!resource;
   query.hidden=state.hidden=!leases;
   links.forEach(a=>{
     if(a.dataset.page===active)a.setAttribute('aria-current','page');
     else a.removeAttribute('aria-current');
   });
   all('[data-view]').forEach(v=>v.hidden=v.dataset.view!==active);
   const text=query.value.trim().toLowerCase();
   let count=0;
   nodes.forEach(n=>{
     n.hidden=!resource || !!picker.value && n.dataset.node!==picker.value;
     if(n.hidden)return;
     if(!leases){count++;return}
     let matches=0;
     for(const row of n.querySelectorAll('tr[data-state]')){
       const port=/^[0-9]{1,5}$/.test(text) && +text>=+row.dataset.first && +text<=+row.dataset.last;
       const hit=port || Array.from(row.cells).slice(0,5).some(cell=>cell.textContent.toLowerCase().includes(text));
       row.hidden=!hit || !!state.value && state.value!==row.dataset.state;
       if(!row.hidden)matches++;
     }
     n.hidden=!matches;
     count+=matches;
   });
   one('[data-toolbar] output').textContent=count+(leases?' 条租约':' 个节点');
 }
 function page(id){
   active=valid(id)?id:'overview';schedule();
   render();
 }
 function reset(){picker.value=query.value=state.value='';render()}
 links.forEach(a=>a.addEventListener('click',()=>page(a.dataset.page)));
 root.addEventListener('click',e=>{
   const a=e.target.closest('[data-jump]');
   if(!a)return;
   e.preventDefault();reset();picker.value=a.dataset.jump;page(a.dataset.destination||'leases');location.hash='cloudnat-'+active;
   toolbar.scrollIntoView({block:'nearest'});
 });
 picker.onchange=state.onchange=query.oninput=render;
 one('[data-clear]').onclick=reset;
 const dirty=new Set();
 root.addEventListener('input',e=>{
   if(e.target.form && !e.target.form.hasAttribute("data-trace") && root.contains(e.target.form)){
     dirty.add(e.target.form);one('.cn-dirty').hidden=false;
   }
 });
 root.addEventListener('submit',e=>{
   if([...dirty].some(f=>f!==e.target)&&!confirm('其他表单有未提交的修改。继续将丢弃那些输入，确定提交吗？'))e.preventDefault();
 });
 const bar=one('.cn-live'),stamp=bar.querySelector('output'),interval=one('[data-interval]'),btn=one('[data-refresh]');
 const token=<?=json_encode($nonce??'',JSON_HEX_TAG|JSON_HEX_AMP)?>;
 let timer,loading=false,failures=0;
 function schedule(){
   clearTimeout(timer);
   if(!loading && +interval.value && active==='overview' && !document.hidden && !bar.hidden)
     timer=setTimeout(refresh,Math.min(180,+interval.value*2**Math.min(failures,4))*1000);
 }
 async function refresh(){
   if(loading||document.hidden||active!=='overview'||bar.hidden)return;
   const current=one('[data-cn-summary]');
   if(current.contains(document.activeElement)){schedule();return}
   loading=btn.disabled=true;
   const abort=new AbortController(),deadline=setTimeout(()=>abort.abort(),10000);
   btn.textContent='更新中…';
   try{
     const url=new URL(location.href);url.hash='';
     const r=await fetch(url,{cache:'no-store',credentials:'same-origin',mode:'same-origin',redirect:'error',
       signal:abort.signal,headers:{'X-CloudNAT-Overview':token}});
     if(!r.ok)throw Error();
     const template=document.createElement('template');
     template.innerHTML=await r.text();
     const next=template.content.querySelector('[data-cn-summary]');
     if(!next||next.querySelector('script,form,iframe,object')||next.querySelectorAll('.cards article').length!==8||
       !/^\d{2}:\d{2}:\d{2}$/.test(next.dataset.sampled))throw Error();
     if(active!=='overview'||document.hidden||current.contains(document.activeElement))return;
     if([...next.querySelectorAll('[data-jump]')].some(a=>!nodes.some(n=>n.dataset.node===a.dataset.jump)))throw Error();
     current.replaceWith(next);
     stamp.textContent='🟢 概览更新 '+next.dataset.sampled+' UTC';
     delete stamp.dataset.error;failures=0;
   }catch{
     failures++;stamp.dataset.error='1';
     stamp.textContent='⚠ 更新失败 · 保留 '+current.dataset.sampled+' UTC 的数据，请检查登录状态或重载页面';
   }finally{
     clearTimeout(deadline);loading=btn.disabled=false;btn.textContent='↻ 刷新概览';schedule();
   }
 }
 bar.hidden=!token||!['http:','https:'].includes(location.protocol);
 btn.onclick=refresh;interval.onchange=schedule;
 document.addEventListener('visibilitychange',schedule);
 const hash=()=>location.hash.replace(/^#cloudnat-/,'');
 window.addEventListener('hashchange',()=>{if(valid(hash()))page(hash())});
 const review=one('.cn-review');
 if(one('[data-move-result]'))page('tasks');else if(one('[data-registration]'))page('network');else if(one('[data-trace-result]'))page('audit');else if(review){
   picker.value=review.closest('[data-node]').dataset.node;
   page('network');
 }else page(hash());
})();
</script>
