'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/expiry.js'),'utf8');
function page(handler){
  const nodes={},calls=[];
  const node=()=>({dataset:{adminBase:'/gkctlrjs'},style:{},hidden:false,disabled:false,textContent:'',children:[],listeners:{},addEventListener(k,f){this.listeners[k]=f;},appendChild(c){this.children.push(c);},replaceChildren(){this.children=[];}});
  const get=id=>nodes[id]||(nodes[id]=node());
  vm.runInNewContext(source,{document:{readyState:'complete',getElementById:get,createElement:node},Axios:async req=>{calls.push(req);return {data:{status:200,data:await handler(req.url)}};}});
  return {get:n=>get('ipipd-expiry-'+n),calls,start:()=>get('ipipd-expiry-start').listeners.click()};
}
const bad={host_id:19,client_id:4,client_name:'<script>bad</script>',product_name:'NYC',ip:'192.0.2.1',upstream_ip:'192.0.2.1',local_expiry:1800000000,upstream_expiry:1800000000,checked_at:1800000000,normal:false,reasons:[{message:'已付款待核实'}],pending_bills:[{order_id:21}]};
let passed=0;async function test(n,f){await f();passed++;console.log('PASS '+n);}
(async()=>{
  await test('EU01 no automatic upstream scan on page load; normal rows hidden',async()=>{const p=page(async u=>u.includes('/hosts?')?{host_ids:[19],next_after:0,until:19,total:1}:{...bad,normal:true});assert.equal(p.calls.length,0);await p.start();assert.equal(p.get('table').hidden,true);assert.match(p.get('message').textContent,/本次未发现异常/);assert.ok(p.calls.every(c=>c.method==='get'));});
  await test('EU02 anomalies use text and native host/bill links without upstream orders',async()=>{const p=page(async u=>u.includes('/hosts?')?{host_ids:[19],next_after:0,until:19,total:1}:bad);await p.start();const cells=p.get('rows').children[0].children;assert.match(cells[0].textContent,/<script>/);assert.equal(cells[0].children[2].href,'/gkctlrjs/host_detail.htm?client_id=4&id=19');assert.equal(cells[4].children[1].href,'/gkctlrjs/order_details.htm?id=21');assert.equal(p.get('table').hidden,false);});
  await test('EU06 upstream display and local custom names remain separate, only GETs',async()=>{const p=page(async u=>u.includes('/hosts?')?{host_ids:[19],next_after:0,until:19,total:1}:{...bad,upstream_name:'美国-纽约',product_name:'我的精品线路'});await p.start();const cell=p.get('rows').children[0].children[0];assert.match(cell.textContent,/上游：美国-纽约/);assert.equal(cell.children[0].textContent,'本地商品名：我的精品线路');assert.ok(p.calls.every(c=>c.method==='get'));});
  await test('EU03 paginated scan is sequential and bounded by initial upper id',async()=>{let active=0;const p=page(async u=>{assert.equal(active,0);active++;await Promise.resolve();active--;if(u.includes('after=0'))return {host_ids:[19],next_after:19,until:22,total:2};if(u.includes('/hosts?')){assert.match(u,/until=22/);return {host_ids:[22],next_after:0,until:22,total:2};}return {...bad,normal:true};});await p.start();assert.equal(p.calls.length,4);assert.match(p.get('message').textContent,/2 \/ 2/);});
  await test('EU04 stop and duplicate click never begin another host query',async()=>{let release;const p=page(async u=>u.includes('/hosts?')?{host_ids:[19,20],next_after:0,until:20,total:2}:new Promise(r=>release=r));const run=p.start();await new Promise(r=>setImmediate(r));await p.start();p.get('stop').listeners.click();release(bad);await run;assert.equal(p.calls.length,2);assert.match(p.get('message').textContent,/非完整结果/);assert.equal(p.get('start').disabled,false);});
  await test('EU05 failed requests show incomplete results, never all clear',async()=>{const p=page(async()=>{throw new Error('offline');});await p.start();assert.match(p.get('message').textContent,/检测未完成/);assert.doesNotMatch(p.get('message').textContent,/未发现异常/);});
  console.log('EXPIRY UI RESULT passed='+passed+' failed=0; mocked DOM/API');
})().catch(e=>{console.error(e);process.exitCode=1;});
