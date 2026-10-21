(function initializeRenewal(){
  'use strict';
  if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',initializeRenewal,{once:true});return;}
  const root=document.getElementById('ipipd-renewal');if(!root||root.dataset.initialized)return;root.dataset.initialized='1';
  const el=n=>document.getElementById('ipipd-renewal-'+n),host=Number(root.dataset.hostId);
  let quote=null,key=null,busy=false,enabled=false,canBill=false;
  const labels={unpaid:'待付款',ready:'已付款，等待续费',submitting:'续费提交中',processing:'上游处理中',uncertain:'结果待核实，请勿重复付款',manual_review:'需要管理员核实',failed_confirmed:'上游失败，请联系管理员处理款项',delivered:'续费已确认',cancelled:'已取消'};
  const message=t=>{el('message').textContent=t;};
  function controls(){el('days').disabled=busy||!enabled;el('quote').disabled=busy||!enabled;el('create').disabled=busy||!canBill||!quote;el('refresh').disabled=busy;}
  function invalidate(){quote=null;key=null;el('price').textContent='';controls();}
  function unwrap(r){if(!r||!r.data||r.data.status!==200)throw new Error(r&&r.data&&r.data.msg||'请求失败');return r.data.data;}
  async function refresh(){
    const data=unwrap(await window.Axios.get('/ipipd/host/'+host+'/renewals'));enabled=data.enabled===true;canBill=data.can_bill===true;
    el('history').replaceChildren();
    for(const r of data.items||[]){
      const li=document.createElement('li');li.textContent='续费 #'+r.id+' / '+r.days+' 天 / '+r.price+' '+r.currency+' / '+(labels[r.state]||r.state)+(r.last_code?' / '+r.last_code:'')+' ';
      const link=document.createElement('a');link.href='/orderDetail.htm?id='+Number(r.order_id);link.textContent='查看账单 #'+r.order_id;li.appendChild(link);el('history').appendChild(li);
    }
    if(!enabled)message('手动续费尚未开放，不会生成账单或扣款。');else if(!canBill)message('目前可查看报价与记录，暂不开放收款。');
    controls();
  }
  async function run(fn){if(busy)return;busy=true;controls();try{await fn();}catch(e){message(e&&e.data&&e.data.msg||e.message||'结果待核实，请刷新记录');}finally{busy=false;controls();}}
  el('days').addEventListener('change',invalidate);
  el('quote').addEventListener('click',()=>run(async()=>{
    invalidate();const days=Number(el('days').value);const q=unwrap(await window.Axios.post('/ipipd/host/'+host+'/renewals/quote',{days}));
    if(q.host_id!==host||q.days!==days||!/^\d+\.\d{2}$/.test(q.price))throw new Error('报价无效');
    quote=q;key=window.crypto.randomUUID();el('price').textContent=q.price+' '+q.currency+' / '+days+' 天；预计到期：'+new Date(q.expected_expiry*1000).toLocaleString()+'（以上游确认结果为准）';message(canBill?'价格已读取。生成账单前还会校验上游实例。':'价格已读取；收款仍未开放，不会生成账单或扣款。');
  }));
  el('create').addEventListener('click',()=>run(async()=>{
    if(!quote||!canBill)return;
    const q=quote,intentKey=key;quote=null; // Uncertain response requires explicit refresh/requote; never auto-submit twice.
    const r=unwrap(await window.Axios.post('/ipipd/host/'+host+'/renewals',{days:q.days,request_key:intentKey,expected_price:q.price}));
    message('续费账单 #'+r.order_id+' 已生成或已存在，请从下方账单链接使用原生支付。到期时间尚未延长。');await refresh();
  }));
  el('refresh').addEventListener('click',()=>run(refresh));run(refresh);
}());
