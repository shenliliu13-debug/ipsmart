(function initializeRenewalRecords(){
  'use strict';
  if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',initializeRenewalRecords,{once:true});return;}
  const root=document.getElementById('ipipd-admin-renewals');if(!root||root.dataset.initialized)return;root.dataset.initialized='1';
  const el=n=>document.getElementById('ipipd-admin-renewals-'+n);let busy=false;
  const states={unpaid:'待付款',ready:'已付款待处理',submitting:'提交中',processing:'上游处理中',uncertain:'结果待核实',manual_review:'需人工核实',failed_confirmed:'上游失败，需核对款项',delivered:'续费已确认',cancelled:'已取消'};
  async function refresh(){
    if(busy)return;busy=true;el('refresh').disabled=true;
    try {
      const response=await Axios({method:'get',url:'/ipipd/renewals'});const r=response&&response.data;
      if(!r||r.status!==200)throw new Error(r&&r.msg||'续费记录读取失败');
      el('list').replaceChildren();
      for(const item of r.data.items){const li=document.createElement('li');li.textContent='续费 #'+item.id+' · Host #'+item.host_id+' · 客户 #'+item.client_id+' · 本地账单 #'+item.order_id+' · 上游续费订单：'+(item.upstream_no||'尚未确认')+' · 外部请求号：'+item.external_no+' · '+(states[item.state]||item.state)+' · 提交次数 '+item.attempts+' · '+item.last_code;el('list').appendChild(li);}
      el('message').textContent=(r.data.can_bill?'续费收款已开放。':'续费收款未开放。')+' 最近 '+r.data.items.length+' 条记录（最多 100 条）。刷新仅查询本地记录。';
    }catch(e){el('message').textContent=e.message||'续费记录读取失败';}finally{busy=false;el('refresh').disabled=false;}
  }
  el('refresh').addEventListener('click',refresh);refresh();
}());
