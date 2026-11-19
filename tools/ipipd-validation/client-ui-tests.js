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
  const ids = type === 'delivery' ? ['','product','notice','status','ip','port','expiry','user','password','secret','hide','reveal','refresh','reset','reset-confirm','reset-confirm-submit','reset-cancel','reset-info'] : ['','options','options-status','region','isp-type','line','cidr','price','add'];
  for (const suffix of ids) {
    const id = 'ipipd-' + type + (suffix ? '-' + suffix : '');
    nodes[id] = {dataset:{hostId:'9',productId:'5'}, value:suffix === 'days' ? '30' : '', textContent:'', hidden:['secret','reset-confirm','reset-info'].includes(suffix), disabled:['reveal','hide','add','reset'].includes(suffix), listeners:{},
      addEventListener(name, fn) { this.listeners[name] = fn; }};
  }
  const doc = {hidden:false,getElementById:id => nodes[id],addEventListener:(name,fn) => { events[name] = fn; }};
  if (type === 'order') {
    const makeElement = () => ({value:'',textContent:'',children:[],className:'',classList:{toggle(name,on){if(on)this.className=name;else if(this.className===name)this.className='';}},appendChild(child){this.children.push(child);},setAttribute(){},querySelector(selector){if(selector==='input:checked') return this.children.find(child => child && child.type==='radio' && child.checked) || null; if(selector==='input') return this.children.find(child => child && child.type==='radio') || null; return null;},querySelectorAll(selector){if(selector==='input') return this.children.filter(child => child && child.type==='radio'); if(selector==='.ipipd-choice') return this.children; return [];}});
    doc.createElement = makeElement;
    for (const suffix of ['isp-type','line','cidr']) {
      const node = nodes['ipipd-order-' + suffix];
      node.children = [];
      node.replaceChildren = function () { this.children = []; };
      node.appendChild = function (child) { this.children.push(child); };
      node.querySelector = function (selector) { if (selector === 'input:checked') { for (const card of this.children) { const input = card.querySelector('input:checked'); if (input) return input; } } return null; };
      node.querySelectorAll = function (selector) { if (selector === 'input') return this.children.flatMap(card => card.querySelectorAll('input')); if (selector === '.ipipd-choice') return this.children; return []; };
      node.setAttribute = function (name, value) { this[name] = value; };
    }
  }
  const window = {Axios:api,confirm:() => true,addEventListener:(name,fn) => { events[name] = fn; },setTimeout:fn => { timers.set(++nextTimer,fn); return nextTimer; },clearTimeout:id => timers.delete(id)};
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
  await test('U05: native pricing owns the display; add-cart payload contains no browser cycle, price or upstream identity',async () => {
    const html=fs.readFileSync(path.join(base,'order.html'),'utf8');
    assert.doesNotMatch(html,/不会预留库存|售价采用|未配置价格的周期不可购买|加入购物车不会扣费/);
    assert.doesNotMatch(html,/购买代理实例|加入 IDCsmart 购物车|id="ipipd-order-isp"/);
    assert.match(html,/>加入购物车</);
    const old=deferred(),calls=[];
    const variantKey='a'.repeat(64);
    const lines=reply({country_name:'美国',city_name:'洛杉矶',currency_code:'CNY',isp_name:'原生 IP',region:{country_name:'美国',city_name:'洛杉矶'},options:[{variant_key:variantKey,business_type:'line',isp_type:2,tag:'NONE',tag_name:'普通',line_name:'普通',available_count:999,cidrs:[]}],default_tag:'NONE',default_variant_key:variantKey});
    const p=page('order',{get:async()=>lines,post:(url,body) => { calls.push({url,body}); if(calls.length===1) return old.promise; return Promise.resolve(reply({price:'38.00',price_total:'38.00'})); }});
    assert.equal(p.get('add').disabled,true); old.resolve(reply({price:'38.00',price_total:'38.00',billing_cycle:'60 天'})); await flush();
    assert.equal(p.get('price').textContent,'¥38.00 / 60 天'); assert.equal(p.get('options-status').textContent,''); await p.get('add').listeners.click();
    const call=calls.at(-1); assert.equal(call.url,'/cart'); assert.equal(JSON.stringify(call.body),JSON.stringify({product_id:5,qty:1,config_options:{ipipd_variant_key:variantKey,ipipd_isp_type:2,ipipd_line_tag:'NONE',ipipd_cidr:''}}));
    assert.equal(p.get('add').disabled,true);
    assert.equal(p.get('region').textContent,'美国 - 洛杉矶');
  });
  await test('U05A: all upstream line and CIDR choices are rendered as visible cards',async () => {
    const lines=reply({isp_types:[{isp_type:2,isp_name:'原生 IP',options:[{tag:'NONE',tag_name:'普通',line_name:'普通',available_count:999,cidrs:[{cidr:'203.0.113.0/24',available_count:12},{cidr:'198.51.100.0/24',available_count:8}]},{tag:'RECOMMENDED',tag_name:'推荐',line_name:'推荐',available_count:500,cidrs:[{cidr:'192.0.2.0/24',available_count:4}]}]},{isp_type:1,isp_name:'广播 IP',options:[{tag:'NONE',tag_name:'普通',available_count:300,cidrs:[{cidr:'198.18.0.0/24',available_count:3}]}]}],default_isp_type:2,default_tag:'NONE'});
    const p=page('order',{get:async()=>lines,post:async()=>reply({price:'20.00',price_total:'20.00'})}); await flush();
    assert.equal(p.get('isp-type').querySelectorAll('input').length,2);
    assert.equal(p.get('line').querySelectorAll('input').length,2);
    assert.equal(p.get('cidr').querySelectorAll('input').length,3);
    const cardText=group=>group.children.map(card=>card.children[1].children[0].textContent).join(' ');
    assert.match(cardText(p.get('line')),/普通/);
    assert.match(cardText(p.get('cidr')),/203\.0\.113\.0\/24/);
    p.get('cidr')._value='203.0.113.0/24';
    p.get('line').children[0].children[0].checked=false; p.get('line').children[1].children[0].checked=true; p.get('line').listeners.change();
    assert.equal(p.get('cidr')._value,''); assert.equal(p.get('cidr').children[0].children[0].checked,true);
  });
  await test('U05B: profit pricing follows the selected route cost and keeps the native quote in sync',async () => {
    const normalKey='a'.repeat(64),recommendedKey='b'.repeat(64),quoted=[];
    const lines=reply({currency_code:'CNY',isp_types:[{isp_type:2,isp_name:'原生 IP',options:[
      {variant_key:normalKey,business_type:'line',isp_type:2,tag:'NONE',line_name:'普通',available_count:100,sale_price:'30.00',cidrs:[]},
      {variant_key:recommendedKey,business_type:'line',isp_type:2,tag:'RECOMMENDED',line_name:'推荐',available_count:100,sale_price:'24.00',cidrs:[]}
    ]}],default_isp_type:2,default_variant_key:normalKey});
    const p=page('order',{get:async()=>lines,post:async(url,body)=>{
      quoted.push({url,body});
      const recommended=body.config_options.ipipd_variant_key===recommendedKey;
      const price=recommended?'24.00':'30.00';
      return reply({price,price_total:price,billing_cycle:'30 天'});
    }});
    await flush();
    const lineCards=p.get('line').children;
    assert.equal(lineCards[0].children[1].children[2].textContent,'¥30.00 / 30 天');
    assert.equal(lineCards[1].children[1].children[2].textContent,'¥24.00 / 30 天');
    assert.equal(p.get('price').textContent,'¥30.00 / 30 天');
    lineCards[0].children[0].checked=false; lineCards[1].children[0].checked=true;
    p.get('line').listeners.change(); await flush();
    assert.equal(quoted.at(-1).body.config_options.ipipd_variant_key,recommendedKey);
    assert.equal(p.get('price').textContent,'¥24.00 / 30 天');
  });
  await test('U08: anonymous visitors use the public read-only route and keep the native guest-cart flow',async () => {
    const calls=[];
    const lines=reply({options:[{tag:'NONE',tag_name:'普通',line_name:'普通',available_count:999,cidrs:[]}],default_tag:'NONE'});
    const p=page('order',{get:async url => { calls.push(['GET',url]); return lines; },post:async url => { calls.push(['POST',url]); return reply({price:'20.00',price_total:'20.00',duration:2592000}); }});
    await flush();
    assert.equal(calls[0][1],'/ipipd/public/product/5/options');
    assert.equal(p.get('line').disabled,false); assert.equal(p.get('add').disabled,false);
    assert.equal(p.get('price').textContent,'20.00 / 30 天');
    await p.get('add').listeners.click();
    assert.equal(calls.at(-1)[1],'/cart');
  });
  await test('U06: unsupported discounts and uncertain add replies prevent blind repeat',async () => {
    const lines=reply({options:[{tag:'NONE',tag_name:'普通',line_name:'普通',available_count:999,cidrs:[]}],default_tag:'NONE'});
    const p=page('order',{get:async()=>lines,post:async () => reply({price:'20.00',price_total:'18.00'})}); await flush(); assert.equal(p.get('add').disabled,true);
    let writes=0; const q=page('order',{get:async()=>lines,post:async url => { if(url==='/cart') { writes++; throw new Error('lost reply'); } return reply({price:'20.00',price_total:20}); }});
    await flush(); await q.get('add').listeners.click(); await q.get('add').listeners.click(); assert.equal(writes,1); assert.equal(q.get('add').disabled,true);
  });
  await test('U07: manual review reason and sandbox exception are displayed as plain text',async () => {
    const p=page('delivery',{get:async () => reply({host_id:9,state:'manual_review',credentials_available:false,review_message:'自动续费状态待核实'})});
    await flush(); assert.match(p.get('status').textContent,/等待人工核实/); assert.match(p.get('notice').textContent,/自动续费/); assert.equal(p.get('reveal').disabled,true);
    const q=page('delivery',{get:async () => reply({...delivered,notice:'<b>未知</b>',product_name:'<img onerror=alert(1)>'})});
    await flush(); assert.equal(q.get('notice').textContent,'<b>未知</b>'); assert.equal(q.get('product').textContent,'<img onerror=alert(1)>');
    assert.match(q.get('status').textContent,/已开通/);
  });
  await test('U09: inline reset confirmation refreshes status, reveals only new credentials and prevents double submit',async () => {
    const calls=[]; let reset=true;
    const p=page('delivery',{get:async url => { calls.push(['GET',url]); return reply({...delivered,credentials_reset_available:reset}); },
      post:async (url,body) => {
        calls.push(['POST',url,body]);
        if(url.endsWith('/credentials/reset')) { reset=false; return reply({...delivered,credentials_reset_available:true,reset:true}); }
        return reply({...delivered,credentials_reset_available:true,credentials:{username:'ResetUser9',password:'ResetPass9'}});
      }});
    await flush(); assert.equal(p.get('reset').disabled,false);
    p.get('reset').listeners.click();
    assert.equal(calls.length,1); assert.equal(p.get('reset-confirm').hidden,false);
    const first=p.get('reset-confirm-submit').listeners.click(); const second=p.get('reset-confirm-submit').listeners.click();
    await Promise.all([first,second]);
    assert.equal(calls.filter(call => call[1].endsWith('/credentials/reset')).length,1);
    assert.equal(calls.filter(call => call[1].endsWith('/credentials')).length,1);
    assert.equal(calls.filter(call => call[0]==='GET').length,2);
    assert.equal(p.get('user').value,'ResetUser9'); assert.equal(p.get('password').value,'ResetPass9');
    assert.equal(p.get('secret').hidden,false); assert.match(p.get('status').textContent,/已重置并同步/);
    assert.equal(p.get('reset-confirm').hidden,true);
  });
  console.log('UI RESULT passed='+passed+' failed=0; mocked DOM/API, no network, not full Web acceptance.');
})().catch(error => { console.error(error); process.exitCode=1; });
