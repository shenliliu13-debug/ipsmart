'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/recovery.js'),'utf8');
const flush=()=>new Promise(r=>setImmediate(r));
function page({gate=true,state='manual_review',post=null,loading=false}={}) {
  const nodes={},events={},calls=[];
  const node=()=>({value:'',dataset:{},textContent:'',hidden:true,disabled:false,children:[],listeners:{},addEventListener(n,f){this.listeners[n]=f;},appendChild(n){this.children.push(n);},replaceChildren(){this.children=[];}});
  const root=node(); root.querySelector=s=>nodes[s]||(nodes[s]=node());
  const document={readyState:loading?'loading':'complete',getElementById:()=>root,createElement:node,addEventListener:(n,f)=>{events[n]=f;}};
  const row={host_id:19,client_id:4,order_id:19,state,upstream_no:'<img src=x onerror=bad()>',last_code:'AUTORENEW_UNVERIFIED'};
  vm.runInNewContext(source,{document,Axios:async req=>{
    calls.push(req); if(req.method==='post' && post) return post(req);
    return {data:{status:200,data:req.method==='get'?{items:[row],recovery_enabled:gate}:{host_id:19,state:'delivered',message:'已交付',last_code:'DELIVERED'}}};
  }});
  return {calls,events,document,row,get:n=>root.querySelector('#ipipd-recovery-'+n)};
}
async function select(p){await flush();p.get('host').value='19';p.get('host').listeners.change();p.get('reason').value='Verify existing order';}
let passed=0;
async function test(n,f){await f();passed++;console.log('PASS '+n);}
(async()=>{
  await test('RU01 wait for footer then GET only',async()=>{const p=page({loading:true});assert.equal(p.calls.length,0);p.document.readyState='complete';p.events.DOMContentLoaded();await flush();assert.equal(p.calls.length,1);assert.equal(p.calls[0].method,'get');});
  await test('RU02 explicit confirmation, safe text, minimal payload',async()=>{const p=page();await select(p);p.get('prepare').listeners.click();assert.equal(p.calls.length,1);assert.equal(p.get('confirmation').hidden,false);assert.match(p.get('summary').textContent,/<img/);await p.get('confirm').listeners.click();const req=p.calls.find(c=>c.method==='post');assert.equal(req.url,'/ipipd/host/19/recover');assert.equal(JSON.stringify(req.data),JSON.stringify({reason:'Verify existing order',confirm:true}));});
  await test('RU03 cancellation and changed input invalidate confirmation',async()=>{const p=page();await select(p);p.get('prepare').listeners.click();p.get('cancel').listeners.click();await p.get('confirm').listeners.click();p.get('prepare').listeners.click();p.get('reason').listeners.input();await p.get('confirm').listeners.click();assert.equal(p.calls.filter(c=>c.method==='post').length,0);});
  await test('RU04 closed gate and unsupported state cannot submit',async()=>{for(const config of [{gate:false},{state:'ready'},{state:'processing'}]){const p=page(config);await select(p);assert.equal(p.get('prepare').disabled,true);p.get('prepare').listeners.click();await p.get('confirm').listeners.click();assert.equal(p.calls.filter(c=>c.method==='post').length,0);}});
  await test('RU05 double click makes one request and lost response requires new confirmation',async()=>{let reject;const late=new Promise((_,r)=>{reject=r;});const p=page({post:()=>late});await select(p);p.get('prepare').listeners.click();const first=p.get('confirm').listeners.click();await p.get('confirm').listeners.click();assert.equal(p.calls.filter(c=>c.method==='post').length,1);reject(new Error('Uncertain result'));await first;await p.get('confirm').listeners.click();assert.equal(p.calls.filter(c=>c.method==='post').length,1);assert.equal(p.get('confirmation').hidden,true);});
  console.log('RECOVERY UI RESULT passed='+passed+' failed=0; mock DOM/API');
})().catch(e=>{console.error(e);process.exitCode=1;});
