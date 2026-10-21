'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/client/renewal.js'),'utf8');
const flush=()=>new Promise(r=>setImmediate(r));
function page({gate=true,enabled=true,late=null}={}){
  const nodes={},calls=[];const node=()=>({value:'30',dataset:{hostId:'19'},disabled:false,textContent:'',children:[],listeners:{},addEventListener(k,f){this.listeners[k]=f;},appendChild(c){this.children.push(c);},replaceChildren(){this.children=[];}});
  const get=id=>nodes[id]||(nodes[id]=node());
  const response=data=>({data:{status:200,data}});
  const Axios={get:async url=>{calls.push({url,method:'get'});return response({enabled,can_bill:gate,items:[{id:1,order_id:21,days:30,price:'20.00',currency:'CNY',state:'unpaid'}]});},
    post:async(url,data)=>{calls.push({url,data,method:'post'});if(url.endsWith('/quote'))return response({host_id:19,days:data.days,price:'20.00',currency:'CNY',expected_expiry:1802592000});if(late)return late;return response({order_id:21});}};
  vm.runInNewContext(source,{document:{readyState:'complete',getElementById:get,createElement:node},window:{Axios,crypto:{randomUUID:()=> '12345678-1234-4123-8123-123456789abc'}}});
  return {get:n=>get('ipipd-renewal-'+n),calls};
}
let passed=0;async function test(n,f){await f();passed++;console.log('PASS '+n);}
(async()=>{
  await test('YU01 initial render reads history only and links native bill',async()=>{const p=page();await flush();assert.equal(p.calls.length,1);assert.equal(p.get('create').disabled,true);assert.equal(p.get('history').children[0].children[0].href,'/orderDetail.htm?id=21');});
  await test('YU02 quote then explicit bill, no payment or upstream data accepted',async()=>{const p=page();await flush();await p.get('quote').listeners.click();assert.equal(p.get('create').disabled,false);await p.get('create').listeners.click();const r=p.calls.filter(c=>c.method==='post')[1];assert.equal(JSON.stringify(r.data),JSON.stringify({days:30,request_key:'12345678-1234-4123-8123-123456789abc',expected_price:'20.00'}));assert.equal(p.get('create').disabled,true);});
  await test('YU03 changed cycle invalidates old quote',async()=>{const p=page();await flush();await p.get('quote').listeners.click();p.get('days').value='60';p.get('days').listeners.change();await p.get('create').listeners.click();assert.equal(p.calls.filter(c=>c.method==='post').length,1);});
  await test('YU04 closed gate permits quote but never bill',async()=>{const p=page({gate:false});await flush();await p.get('quote').listeners.click();assert.equal(p.get('create').disabled,true);await p.get('create').listeners.click();assert.equal(p.calls.filter(c=>c.method==='post').length,1);});
  await test('YU05 duplicate click and lost reply cannot automatically recreate bill',async()=>{let reject;const late=new Promise((_,r)=>reject=r);const p=page({late});await flush();await p.get('quote').listeners.click();const first=p.get('create').listeners.click();await p.get('create').listeners.click();reject(new Error('reply lost'));await first;await p.get('create').listeners.click();assert.equal(p.calls.filter(c=>c.method==='post').length,2);assert.equal(p.get('create').disabled,true);});
  console.log('RENEWAL UI RESULT passed='+passed+' failed=0; mock DOM/API only');
})().catch(e=>{console.error(e);process.exitCode=1;});
