'use strict';
// Dependency-free DOM/event fixtures: execute shipped JS, no network or browser storage.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const base = path.resolve(__dirname, '../../public/plugins/server/ipipd/template/client');
function deferred() { let resolve; const promise = new Promise(r => { resolve = r; }); return {promise, resolve}; }
function page(type, api) {
  const nodes = {}, events = {}, timers = new Map(); let nextTimer = 0;
  const ids = type === 'delivery' ? ['','product','notice','status','ip','port','expiry','user','password','secret','hide','reveal','refresh'] : ['','price','add'];
  for (const suffix of ids) {
    const id = 'ipipd-' + type + (suffix ? '-' + suffix : '');
    nodes[id] = {dataset:{hostId:'9',productId:'5'}, value:suffix === 'days' ? '30' : '', textContent:'', hidden:suffix === 'secret', disabled:['reveal','hide','add'].includes(suffix), listeners:{},
      addEventListener(name, fn) { this.listeners[name] = fn; }};
  }
  const doc = {hidden:false,getElementById:id => nodes[id],addEventListener:(name,fn) => { events[name] = fn; }};
  const window = {Axios:api,addEventListener:(name,fn) => { events[name] = fn; },setTimeout:fn => { timers.set(++nextTimer,fn); return nextTimer; },clearTimeout:id => timers.delete(id)};
  vm.runInNewContext(fs.readFileSync(path.join(base,type+'.js'),'utf8'),{document:doc,window,Number,Date,Error});
  return {nodes,events,timers,doc,get:suffix => nodes['ipipd-'+type+'-'+suffix]};
}
const reply = data => ({data:{status:200,data}});
const delivered = {host_id:9,state:'delivered',credentials_available:true,ip:'192.0.2.10',port:1080,expires_at:2000000000};
const flush = () => new Promise(resolve => setImmediate(resolve));
let passed = 0;
async function test(name, fn) { await fn(); passed++; console.log('PASS '+name); }
(async function () {
  await test('U01: status never requests credentials; reveal uses explicit POST and safely treats values as text',async () => {
    const calls=[];
    const p=page('delivery',{get:async url => { calls.push(['GET',url]); return reply(delivered); },post:async url => { calls.push(['POST',url]); return reply({...delivered,credentials:{username:'<img onerror=alert(1)>',password:'fixture-pass'}}); }});
    await flush(); assert.equal(calls.length,1); assert.equal(p.get('secret').hidden,true);
    await p.get('reveal').listeners.click(); assert.equal(calls[1][0],'POST'); assert.match(calls[1][1],/\/credentials$/);
    assert.equal(p.get('user').value,'<img onerror=alert(1)>'); assert.equal(p.get('secret').hidden,false);
    assert.equal(p.timers.size,1); [...p.timers.values()][0](); assert.equal(p.get('password').value,''); assert.equal(p.get('secret').hidden,true);
  });
  await test('U02: hidden page ignores a late credential response',async () => {
    const late=deferred(); const p=page('delivery',{get:async () => reply(delivered),post:() => late.promise}); await flush();
    const request=p.get('reveal').listeners.click(); p.doc.hidden=true; p.events.visibilitychange();
    late.resolve(reply({...delivered,credentials:{username:'fixture-user',password:'fixture-secret'}})); await request;
    assert.equal(p.get('password').value,''); assert.equal(p.get('secret').hidden,true); assert.equal(p.get('reveal').disabled,true);
  });
  await test('U03: refresh invalidates pending reveal and non-active delivery stays masked',async () => {
    const late=deferred(); let latest=delivered;
    const p=page('delivery',{get:async () => reply(latest),post:() => late.promise}); await flush();
    const request=p.get('reveal').listeners.click(); latest={...delivered,credentials_available:false}; await p.get('refresh').listeners.click();
    late.resolve(reply({...delivered,credentials:{username:'u',password:'p'}})); await request;
    assert.equal(p.get('secret').hidden,true); assert.equal(p.get('reveal').disabled,true);
  });
  await test('U04: response for another host fails closed',async () => {
    const p=page('delivery',{get:async () => reply({...delivered,host_id:10})}); await flush();
    assert.equal(p.get('reveal').disabled,true); assert.equal(p.get('ip').textContent,'—');
  });
  await test('U05: server supplies cycle; add-cart payload contains no browser cycle, price or upstream identity',async () => {
    const old=deferred(),calls=[];
    const p=page('order',{post:(url,body) => { calls.push({url,body}); if(calls.length===1) return old.promise; return Promise.resolve(reply({price:'38.00',price_total:'38.00'})); }});
    assert.equal(p.get('add').disabled,true); old.resolve(reply({price:'38.00',price_total:'38.00',billing_cycle:'60 天'})); await flush();
    assert.match(p.get('price').textContent,/38\.00.*60 天/); await p.get('add').listeners.click();
    const call=calls.at(-1); assert.equal(call.url,'/cart'); assert.equal(JSON.stringify(call.body),JSON.stringify({product_id:5,qty:1,config_options:{}}));
    assert.equal(p.get('add').disabled,true);
  });
  await test('U06: unsupported discounts and uncertain add replies prevent blind repeat',async () => {
    const p=page('order',{post:async () => reply({price:'20.00',price_total:'18.00'})}); await flush(); assert.equal(p.get('add').disabled,true);
    let writes=0; const q=page('order',{post:async url => { if(url==='/cart') { writes++; throw new Error('lost reply'); } return reply({price:'20.00',price_total:20}); }});
    await flush(); await q.get('add').listeners.click(); await q.get('add').listeners.click(); assert.equal(writes,1); assert.equal(q.get('add').disabled,true);
  });
  await test('U07: manual review reason and sandbox exception are displayed as plain text',async () => {
    const p=page('delivery',{get:async () => reply({host_id:9,state:'manual_review',credentials_available:false,review_message:'自动续费状态待核实'})});
    await flush(); assert.match(p.get('status').textContent,/等待人工核实/); assert.match(p.get('notice').textContent,/自动续费/); assert.equal(p.get('reveal').disabled,true);
    const q=page('delivery',{get:async () => reply({...delivered,notice:'<b>未知</b>',product_name:'<img onerror=alert(1)>'})});
    await flush(); assert.equal(q.get('notice').textContent,'<b>未知</b>'); assert.equal(q.get('product').textContent,'<img onerror=alert(1)>');
    assert.match(q.get('status').textContent,/已开通/);
  });
  console.log('UI RESULT passed='+passed+' failed=0; mocked DOM/API, no network, not full Web acceptance.');
})().catch(error => { console.error(error); process.exitCode=1; });
