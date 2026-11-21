'use strict';
// Dependency-free DOM/event fixtures: execute shipped JS, no network or browser storage.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const base = path.resolve(__dirname, '../../public/plugins/server/ipipd/template/client');
function deferred() { let resolve; const promise = new Promise(r => { resolve = r; }); return {promise, resolve}; }
function page(type, api) {
  const nodes = {}, events = {}, timers = new Map(), clipboard = []; let nextTimer = 0;
  const ids = type === 'delivery' ? ['','product','notice','status','ip','port','created','expiry','user','password','secret','copy-status','copy-all','refresh','reset','reset-confirm','reset-random','reset-custom','reset-username','reset-password','reset-username-error','reset-password-error','reset-error','reset-confirm-submit','reset-cancel'] : ['','options','options-status','region','isp-type','line','cidr','price','add'];
  for (const suffix of ids) {
    const id = 'ipipd-' + type + (suffix ? '-' + suffix : '');
    nodes[id] = {dataset:{hostId:'9',productId:'5'}, value:suffix === 'days' ? '30' : '', textContent:'', checked:suffix === 'reset-random', hidden:['secret','reset-confirm','reset-custom','reset-error'].includes(suffix), disabled:['add','reset','copy-all'].includes(suffix), listeners:{}, className:'', setAttribute(name,value){this[name]=value;},
      classList:{add(name){this.className=name;},remove(name){if(this.className===name)this.className='';},toggle(name,on){if(on)this.className=name;else if(this.className===name)this.className='';}},
      addEventListener(name, fn) { this.listeners[name] = fn; }};
  }
  const doc = {hidden:false,getElementById:id => nodes[id],addEventListener:(name,fn) => { events[name] = fn; },
    createElement:() => ({style:{},value:'',setAttribute(){},select(){}}),body:{appendChild(){},removeChild(){}},
    execCommand:() => false};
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
  const window = {Axios:api,navigator:{clipboard:{writeText:async value => { clipboard.push(value); }}},confirm:() => true,addEventListener:(name,fn) => { events[name] = fn; },setTimeout:fn => { timers.set(++nextTimer,fn); return nextTimer; },clearTimeout:id => timers.delete(id)};
  vm.runInNewContext(fs.readFileSync(path.join(base,type+'.js'),'utf8'),{document:doc,window,Number,Date,Error});
  return {nodes,events,timers,doc,clipboard,get:suffix => nodes['ipipd-'+type+'-'+suffix]};
}
const reply = data => ({data:{status:200,data}});
const delivered = {host_id:9,state:'delivered',credentials_available:true,ip:'192.0.2.10',port:1080,created_at:1700000000,expires_at:2000000000};
const flush = () => new Promise(resolve => setImmediate(resolve));
let passed = 0;
async function test(name, fn) { await fn(); passed++; console.log('PASS '+name); }
(async function () {
  await test('U01: status then automatically loads credentials; values are displayed safely without a hide timer',async () => {
    const calls=[];
    const p=page('delivery',{get:async url => { calls.push(['GET',url]); return reply(delivered); },post:async url => { calls.push(['POST',url]); return reply({...delivered,credentials:{username:'<img onerror=alert(1)>',password:'fixture-pass'}}); }});
    await flush(); await flush(); assert.equal(calls.length,2); assert.equal(calls[1][0],'POST'); assert.match(calls[1][1],/\/credentials$/);
    assert.equal(p.get('user').value,'<img onerror=alert(1)>'); assert.equal(p.get('secret').hidden,false);
    assert.equal(p.timers.size,0); assert.equal(p.get('password').value,'fixture-pass'); assert.equal(p.get('secret').hidden,false);
    assert.notEqual(p.get('created').textContent,'—'); assert.notEqual(p.get('expiry').textContent,'—');
  });
  await test('U02: direct credentials and compact action labels are shipped',async () => {
    const p=page('delivery',{get:async () => reply(delivered),post:async () => reply({...delivered,credentials:{username:'fixture-user',password:'fixture-secret'}})}); await flush(); await flush();
    assert.equal(p.get('user').value,'fixture-user'); assert.equal(p.get('password').value,'fixture-secret');
    assert.equal(p.get('secret').hidden,false);
    const html=fs.readFileSync(path.join(base,'delivery.html'),'utf8');
    const css=fs.readFileSync(path.join(base,'delivery.css'),'utf8');
    assert.doesNotMatch(html,/一键复制连接信息|重新读取连接信息|仅当前账号可见|隐藏凭证|自动隐藏|60 秒|刷新信息|登录凭证|IPIPD 连接面板|账号密码上次重置|点击 IP、端口、账号或密码即可快速取用|仅重新读取本页状态和账号密码/);
    assert.doesNotMatch(html,/id="ipipd-renewal"|template\/client\/renewal\.html/);
    assert.match(html,/<h2 id="ipipd-delivery-title">实例信息<\/h2>/);
    assert.match(html,/<button[^>]*id="ipipd-delivery-copy-all"[^>]*>复制<\/button>/);
    assert.match(html,/<button[^>]*id="ipipd-delivery-refresh"[^>]*>刷新<\/button>/);
    assert.match(html,/id="ipipd-delivery-reset-random"[^>]*checked/);
    assert.match(html,/随机生成账号密码/);
    assert.match(html,/id="ipipd-delivery-reset-username"/);
    assert.match(html,/id="ipipd-delivery-reset-password"/);
    assert.match(css,/#ipipd-delivery \.ipipd-delivery-secret-row input \{[^}]*border: 0;[^}]*font-size: 14px;[^}]*font-weight: 600;/s);
    assert.doesNotMatch(css,/#ipipd-delivery \.ipipd-delivery-secret-row input \{[^}]*border-bottom:/s);
    assert.match(css,/#ipipd-delivery \.ipipd-delivery-connection \{[^}]*display: flex;[^}]*flex-direction: column;/s);
    assert.match(css,/#ipipd-delivery \.ipipd-delivery-connection-field \{[^}]*display: grid;[^}]*grid-template-columns: 118px minmax\(0, 1fr\);/s);
    assert.match(css,/#ipipd-delivery \.ipipd-delivery-connection-field \{[^}]*min-height: 48px;[^}]*padding: 9px 15px;/s);
    assert.match(css,/#ipipd-delivery #ipipd-delivery-created,[\s\S]*#ipipd-delivery #ipipd-delivery-expiry \{[^}]*white-space: nowrap;/s);
    const order=['IP 地址','端口','账号','密码','订购时间','到期时间'].map(label => html.indexOf('>'+label+'<'));
    assert.equal(order.every(index => index >= 0),true);
    assert.deepEqual(order,[...order].sort((a,b) => a-b));
  });
  await test('U03: refresh invalidates pending credential load and non-active delivery stays masked',async () => {
    const late=deferred(); let latest=delivered;
    const p=page('delivery',{get:async () => reply(latest),post:() => late.promise}); await flush();
    latest={...delivered,credentials_available:false}; await p.get('refresh').listeners.click();
    late.resolve(reply({...delivered,credentials:{username:'u',password:'p'}})); await flush(); await flush();
    assert.equal(p.get('secret').hidden,true);
  });
  await test('U04: response for another host fails closed',async () => {
    const p=page('delivery',{get:async () => reply({...delivered,host_id:10})}); await flush();
    assert.equal(p.get('secret').hidden,true); assert.equal(p.get('ip').textContent,'—');
  });
  await test('U05: native pricing owns the display; add-cart payload contains no browser cycle, price or upstream identity',async () => {
    const html=fs.readFileSync(path.join(base,'order.html'),'utf8');
    assert.doesNotMatch(html,/不会预留库存|售价采用|未配置价格的周期不可购买|加入购物车不会扣费/);
    assert.doesNotMatch(html,/购买代理实例|加入 IDCsmart 购物车|id="ipipd-order-isp"/);
    assert.match(html,/>加入购物车</);
    assert.match(html,/class="ipipd-order-button" href="\/cart\/shoppingCar\.htm">结账</);
    assert.match(fs.readFileSync(path.join(base,'order.css'),'utf8'),/#ipipd-order \.ipipd-order-button\{[^}]*background:#1458d9;[^}]*color:#fff;/s);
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
    await flush(); assert.match(p.get('status').textContent,/等待人工核实/); assert.match(p.get('notice').textContent,/自动续费/); assert.equal(p.get('secret').hidden,true);
    const q=page('delivery',{
      get:async () => reply({...delivered,notice:'<b>未知</b>',product_name:'<img onerror=alert(1)>'}),
      post:async () => reply({...delivered,credentials:{username:'fixture-user',password:'fixture-pass'}})
    });
    await flush(); await flush(); assert.equal(q.get('notice').textContent,'<b>未知</b>'); assert.equal(q.get('product').textContent,'<img onerror=alert(1)>');
    assert.equal(q.get('status').textContent,'已开通');
  });
  await test('U09: inline reset confirmation refreshes status, reveals only new credentials and prevents double submit',async () => {
    const calls=[]; let reset=true;
    const p=page('delivery',{get:async url => { calls.push(['GET',url]); return reply({...delivered,credentials_reset_available:reset}); },
      post:async (url,body) => {
        calls.push(['POST',url,body]);
        if(url.endsWith('/credentials/reset')) { reset=false; return reply({...delivered,credentials_reset_available:true,reset:true}); }
        return reply({...delivered,credentials_reset_available:true,credentials:{username:'ResetUser9',password:'ResetPass9'}});
      }});
    await flush(); await flush(); assert.equal(p.get('reset').disabled,false);
    p.get('reset').listeners.click();
    assert.equal(calls.length,2); assert.equal(p.get('reset-confirm').hidden,false);
    assert.equal(p.get('reset-random').checked,true); assert.equal(p.get('reset-custom').hidden,true);
    assert.match(p.get('status').textContent,/请选择账号密码修改方式/);
    const first=p.get('reset-confirm-submit').listeners.click(); const second=p.get('reset-confirm-submit').listeners.click();
    await Promise.all([first,second]);
    const resetCalls=calls.filter(call => call[1].endsWith('/credentials/reset'));
    assert.equal(resetCalls.length,1);
    assert.equal(JSON.stringify(resetCalls[0][2]),JSON.stringify({random:true}));
    assert.equal(calls.filter(call => call[1].endsWith('/credentials')).length,2);
    assert.equal(calls.filter(call => call[0]==='GET').length,2);
    assert.equal(p.get('user').value,'ResetUser9'); assert.equal(p.get('password').value,'ResetPass9');
    assert.equal(p.get('secret').hidden,false); assert.match(p.get('status').textContent,/已修改并同步/);
    assert.equal(p.get('reset-confirm').hidden,true);
  });
  await test('U09B: custom reset fields validate locally and submit the exact username and password',async () => {
    const calls=[];
    const p=page('delivery',{get:async () => reply({...delivered,credentials_reset_available:true}),
      post:async (url,body) => {
        calls.push({url,body});
        if(url.endsWith('/credentials/reset')) return reply({...delivered,credentials_reset_available:true,reset:true});
        return reply({...delivered,credentials_reset_available:true,
          credentials:{username:'CustomUser9',password:'CustomPass9'}});
      }});
    await flush(); await flush();
    p.get('reset').listeners.click();
    p.get('reset-random').checked=false;
    p.get('reset-random').listeners.change();
    assert.equal(p.get('reset-custom').hidden,false);
    p.get('reset-username').value='short'; p.get('reset-password').value='short';
    await p.get('reset-confirm-submit').listeners.click();
    assert.equal(calls.filter(call => call.url.endsWith('/credentials/reset')).length,0);
    assert.match(p.get('reset-username-error').textContent,/8–32/);
    assert.match(p.get('reset-password-error').textContent,/8–32/);
    assert.equal(p.get('reset-confirm').hidden,false);
    p.get('reset-username').value='CustomUser9'; p.get('reset-password').value='CustomPass9';
    await p.get('reset-confirm-submit').listeners.click();
    const resetCall=calls.find(call => call.url.endsWith('/credentials/reset'));
    assert.equal(JSON.stringify(resetCall.body),
      JSON.stringify({random:false,username:'CustomUser9',password:'CustomPass9'}));
    assert.equal(p.get('user').value,'CustomUser9'); assert.equal(p.get('password').value,'CustomPass9');
    assert.match(p.get('status').textContent,/已修改并同步/);
  });
  await test('U09A: failed reset keeps stable instance fields and displays only the safe server message',async () => {
    const p=page('delivery',{get:async () => reply({...delivered,credentials_reset_available:true}),
      post:async (url) => {
        if(url.endsWith('/credentials/reset')) {
          const error=new Error('request failed');
          error.response={data:{status:409,msg:'账号密码未修改，请稍后重试；如持续失败请联系管理员'}};
          throw error;
        }
        return reply({...delivered,credentials_reset_available:true,credentials:{username:'fixture-user',password:'fixture-pass'}});
      }});
    await flush(); await flush();
    p.get('reset').listeners.click();
    await p.get('reset-confirm-submit').listeners.click();
    assert.equal(p.get('status').textContent,'账号密码未修改，请稍后重试；如持续失败请联系管理员');
    assert.equal(p.get('reset-confirm').hidden,true);
    assert.equal(p.get('ip').textContent,'192.0.2.10');
    assert.equal(p.get('port').textContent,'1080');
    assert.notEqual(p.get('created').textContent,'—');
    assert.notEqual(p.get('expiry').textContent,'—');
  });
  await test('U09C: uncertain reset hides only credentials and re-read reconciles without a second write',async () => {
    const calls=[]; let pending=false;
    const p=page('delivery',{get:async () => reply({...delivered,credentials_reset_available:!pending,
        credentials_reconcile_required:pending}),
      post:async (url) => {
        calls.push(url);
        if(url.endsWith('/credentials/reset')) {
          pending=true;
          const error=new Error('request failed');
          error.response={data:{status:409,msg:'修改结果暂未确认，请稍后点击“刷新”完成核对',
            data:{reconcile_required:true}}};
          throw error;
        }
        if(url.endsWith('/credentials/reconcile')) {
          pending=false;
          return reply({host_id:9,changed:false});
        }
        return reply({...delivered,credentials_reset_available:true,credentials:{username:'fixture-user',password:'fixture-pass'}});
      }});
    await flush(); await flush();
    p.get('reset').listeners.click();
    await p.get('reset-confirm-submit').listeners.click();
    assert.match(p.get('status').textContent,/修改结果暂未确认/);
    assert.doesNotMatch(p.get('status').textContent,/上游连接失败|IPIPD 连接超时/);
    assert.equal(p.get('ip').textContent,'192.0.2.10');
    assert.equal(p.get('port').textContent,'1080');
    assert.equal(p.get('secret').hidden,true);
    assert.equal(p.get('reset').disabled,true);
    assert.equal(p.get('copy-all').disabled,true);
    await p.get('refresh').listeners.click();
    await flush(); await flush();
    assert.equal(calls.filter(url => url.endsWith('/credentials/reset')).length,1);
    assert.equal(calls.filter(url => url.endsWith('/credentials/reconcile')).length,1);
    assert.equal(p.get('user').value,'fixture-user');
    assert.equal(p.get('password').value,'fixture-pass');
    assert.equal(p.get('secret').hidden,false);
    assert.match(p.get('status').textContent,/连接信息已确认/);
  });
  await test('U10: clicking IP, port, account or password each uses the clicked value',async () => {
    const p=page('delivery',{get:async () => reply(delivered),post:async () => reply({...delivered,credentials:{username:'copy-user',password:'copy-password'}})});
    await flush(); await flush();
    p.get('ip').listeners.click(); p.get('port').listeners.click(); p.get('user').listeners.click(); p.get('password').listeners.click(); await flush();
    assert.deepEqual(p.clipboard,['192.0.2.10','1080','copy-user','copy-password']);
    assert.equal(p.get('copy-status').textContent,'已复制');
    assert.equal(p.get('secret').hidden,false); assert.equal(p.get('user').value,'copy-user');
  });
  await test('U10A: one-click copy uses IP:port:username:password in that order',async () => {
    const p=page('delivery',{get:async () => reply(delivered),post:async () => reply({...delivered,credentials:{username:'copy-user',password:'copy-password'}})});
    await flush(); await flush();
    assert.equal(p.get('copy-all').disabled,false);
    p.get('copy-all').listeners.click(); await flush();
    assert.equal(p.clipboard.at(-1),'192.0.2.10:1080:copy-user:copy-password');
    assert.equal(p.get('copy-status').textContent,'连接信息已复制');
  });
  console.log('UI RESULT passed='+passed+' failed=0; mocked DOM/API, no network, not full Web acceptance.');
})().catch(error => { console.error(error); process.exitCode=1; });
