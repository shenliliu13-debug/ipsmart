(function initializeExpiryMonitor(){
  'use strict';
  if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',initializeExpiryMonitor,{once:true});return;}
  const root=document.getElementById('ipipd-expiry');if(!root||root.dataset.initialized)return;root.dataset.initialized='1';
  const el=n=>document.getElementById('ipipd-expiry-'+n);
  const admin=root.dataset.adminBase;let busy=false,stopped=false;
  const format=v=>v?new Date(Number(v)*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false}):'未核实';
  async function get(url){const response=await Axios({method:'get',url,timeout:30000});const r=response&&response.data;if(!r||r.status!==200)throw new Error('查询未完成，请核对登录权限、模块和接口状态');return r.data;}
  function cell(tr,text){const td=document.createElement('td');td.textContent=text;td.style.padding='10px 8px';td.style.borderTop='1px solid #eee';tr.appendChild(td);return td;}
  function link(parent,text,path){const a=document.createElement('a');a.textContent=text;a.href=admin+path;parent.appendChild(document.createElement('br'));parent.appendChild(a);}
  function row(r){
    const tr=document.createElement('tr');
    const who=cell(tr,(r.client_name||'客户')+' #'+r.client_id+' / 产品 #'+r.host_id+' · 上游：'+(r.upstream_name||'名称暂未核实'));
    const local=document.createElement('div');local.textContent='本地商品名：'+(r.product_name||'未设置');who.appendChild(local);
    link(who,'查看产品', '/host_detail.htm?client_id='+Number(r.client_id)+'&id='+Number(r.host_id));
    cell(tr,(r.ip||'未绑定')+' / '+(r.upstream_ip||'未核实'));cell(tr,format(r.local_expiry));cell(tr,format(r.upstream_expiry));
    const reason=cell(tr,r.reasons.map(x=>x.message).join('；'));
    for(const b of r.pending_bills||[])link(reason,'查看原生账单 #'+b.order_id,'/order_details.htm?id='+Number(b.order_id));
    cell(tr,format(r.checked_at)+(r.cached?'（60 秒内缓存）':''));el('rows').appendChild(tr);el('table').hidden=false;
  }
  el('stop').addEventListener('click',()=>{stopped=true;el('stop').disabled=true;el('message').textContent='正在停止，等待当前查询结束；不会继续请求下一台。';});
  el('start').addEventListener('click',async()=>{
    if(busy)return;busy=true;stopped=false;el('start').disabled=true;el('stop').disabled=false;el('rows').replaceChildren();el('table').hidden=true;
    let checked=0,anomalies=0,after=0,until=0,total=0;
    try {
      do {
        const page=await get('/ipipd/expiry/hosts?after='+after+'&until='+until);until=page.until;total=page.total;
        for(const id of page.host_ids){
          if(stopped)break;
          el('message').textContent='检测中：已完成 '+checked+' / '+total+' 台，异常或待核实 '+anomalies+' 台。';
          const r=await get('/ipipd/expiry/host/'+Number(id));checked++;
          if(!r.normal){anomalies++;row(r);}
        }
        after=page.next_after;
      }while(after&&!stopped);
      el('message').textContent=(stopped?'已停止（非完整结果）':'检测完成')+'：已检测 '+checked+' / '+total+' 台，异常或待核实 '+anomalies+' 台。'+(!stopped&&!anomalies?'本次未发现异常。':'')+' 未执行扣款或修改到期时间。';
    }catch(e){el('message').textContent='检测未完成，已检测 '+checked+' 台；当前列表仅为部分结果，不能认定其他产品正常。'+(e.message||'请稍后重试');}
    finally{busy=false;el('start').disabled=false;el('stop').disabled=true;}
  });
}());
