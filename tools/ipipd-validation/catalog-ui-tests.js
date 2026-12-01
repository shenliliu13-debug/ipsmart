'use strict';
// Execute the shared shipped UI in a minimal DOM fixture; no network or browser state.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public/plugins/server/ipipd/template/admin/catalog.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));
function page(readyState, confirm = true, failQuery = 0) {
  function node() { return {value:'',dataset:{},children:[],listeners:{},textContent:'',disabled:false,
    addEventListener(n,f) { this.listeners[n]=f; }, appendChild(n) { this.children.push(n); },
    replaceChildren() { this.children=[]; }, setAttribute() {},
    scrollIntoView() { this.scrolledIntoView=true; }}; }
  const fields={}, calls=[], events={}, behavior={}, confirmations=[];
  const timers=new Map(); let timerId=0;
  const root=node(); root.dataset.serverId='0';
  root.querySelector = selector => selector==='#ipipd-business'?null:(fields[selector] || (fields[selector]=node()));
  const document={readyState, getElementById:()=>root, createElement:node,
    addEventListener:(name,fn,options)=>{ events[name]={fn,options}; }};
  const reply=data=>{
    if (data.rows) data.rows.forEach(row => { row.existing_product_name=behavior.missingName?null:(behavior.localName || '我的洛杉矶专线'); });
    if (behavior.rowCount && data.rows && data.rows.length) {
      const base=data.rows[0];
      data.rows=Array.from({length:behavior.rowCount},(_,i)=>({...base,key:'resource-'+i,
        variants:base.variants.map(v=>Object.assign({},v,{key:'resource-'+i+'-variant'}))}));
    }
    return {data:{status:200,data}};
  };
  let queryCount=0;
  const context=vm.createContext({
    document,
    setTimeout:(fn)=>{const id=++timerId;timers.set(id,fn);return id;},
    clearTimeout:(id)=>{timers.delete(id);},
    window:{confirm:message=>{confirmations.push(message);return confirm;},prompt:(message,value)=>{behavior.promptMessage=message;behavior.promptDefault=value;return behavior.promptValue===undefined?value:behavior.promptValue;},location:{pathname:'/test_admin/plugin/ipipd_manager/index.htm'}},
    Axios:async req=>{
    calls.push(req);
    if(req.url.endsWith('/options')) return reply({currency_code:'CNY',servers:[{id:7,name:'sandbox',url:'https://api-sandbox.ipipd.com'}],groups:[],client_menus:[],mapped_products:[]});
    if(req.url.includes('/directory?')) {
      if(behavior.summaryFail)throw new Error('summary unavailable');
      const tags=behavior.tags || [{code:'NONE',name:'普通'}];
      const data=reply({source:'available_locations_summary',countries:[{code:'USA',name:'美国'},{code:'CAN',name:'加拿大'}],cities:[{code:'USACALLAX',name:'洛杉矶',country_code:'USA',country_name:'美国'},{code:'CANTOR',name:'多伦多',country_code:'CAN',country_name:'加拿大'}],tags});
      if(behavior.usaOnly){data.data.data.countries=data.data.data.countries.slice(0,1);data.data.data.cities=data.data.data.cities.slice(0,1);}
      if(behavior.directoryResolvers) return new Promise(resolve=>behavior.directoryResolvers.push({resolve,data}));
      return data;
    }
    if(req.url.endsWith('/preview')) {
      queryCount++; if(behavior.responseFailure)throw {data:behavior.responseFailure};
      if(queryCount===failQuery||behavior.fail)throw new Error('simulated network failure');
      if(behavior.onQuery)behavior.onQuery();
      const city=req.data.countryCode==='CAN'?'CANTOR':'USACALLAX';
      const groupKey=behavior.key||'group-'+city;
      const existing=behavior.newResource || (behavior.existingOnlyOnTag && req.data.tag!==behavior.existingOnlyOnTag)?null:7;
      const primary={key:groupKey+'-'+req.data.ispType+'-'+(req.data.tag||'ALL'),businessType:req.data.businessType||'upstream-selected',ispType:Number(req.data.ispType),tag:req.data.tag,available_count:behavior.zero?0:999,upstream_price:behavior.mixedCosts?'10.00':'35.00',currency:'CNY'};
      const variants=behavior.mixedCosts?[primary,{key:groupKey+'-recommended',businessType:'twitter',ispType:2,tag:'RECOMMENDED',available_count:1595,upstream_price:'8.00',currency:'CNY'}]:
        behavior.unpricedVariant?[primary,{key:groupKey+'-unpriced',businessType:'stsy',ispType:2,tag:'RECOMMENDED',available_count:1595,upstream_price:null,currency:null}]:[primary];
      const newVariants=existing&&behavior.newRoute?Array.from({length:behavior.newRouteCount||1},(_,index)=>({
        key:groupKey+'-new'+(index?'-'+index:''),businessType:'new-route',ispType:2,tag:'RECOMMENDED',
        available_count:77,upstream_price:'42.00',currency:'CNY'
      })):[];
      return reply({preview_token:'token-'+queryCount,expires_at:Math.floor(Date.now()/1000)+(behavior.expired?-1:600),rows:behavior.empty||(behavior.usaOnly&&req.data.countryCode==='CAN')?[]:[{key:groupKey,name:'existing',city_name:city==='CANTOR'?'多伦多':'洛杉矶',existing_product_id:existing,legacy_migration:!!(existing&&behavior.existingOnlyOnTag),legacy_source_key:existing&&behavior.existingOnlyOnTag?groupKey+'-'+req.data.ispType+'-'+req.data.tag:'',resource:{countryCode:req.data.countryCode||'USA',cityCode:city},available_count:behavior.zero?0:999,active:behavior.inactive?false:true,upstream_price:behavior.mixedCosts?'10.00':'35.00',currency:'CNY',variants,new_variants:newVariants,pricing:existing&&behavior.existingPricing?behavior.existingPricing:undefined}]});
    }
    if(req.url.endsWith('/client_menu')) return reply({id:2501,name:req.data.name,created:true});
    if(req.url.endsWith('/import')) return reply({items:[{product_id:7,action:'preserved'}]});
    if(req.url.endsWith('/append')) {
      if(behavior.appendFailure)throw {data:behavior.appendFailure};
      return reply({items:[{key:req.data.selected[0].key,product_id:7,action:'routes_appended',appended:req.data.selected[0].variants.length,variant_count:2}]});
    }
    throw new Error('unexpected route');
    }
  });
  vm.runInContext(source,context);
  return {
    calls,events,document,root,behavior,confirmations,
    get:name=>root.querySelector('#ipipd-'+name),
    repeat:()=>vm.runInContext(source,context),
    pendingTimers:()=>timers.size,
    runTimers:async()=>{const pending=Array.from(timers.values());timers.clear();pending.forEach(fn=>fn());await flush();}
  };
}
let passed=0;
async function test(name,fn) { await fn(); passed++; console.log('PASS '+name); }
async function preview(p) {
  await flush(); p.get('server').value='7'; p.get('city').value='USACALLAX';
  p.get('isp').value='2'; p.get('tag').value='NONE';
  p.get('group').value='2'; p.get('menu').value='2402';
  await p.get('preview').listeners.click();
  p.get('rows').children[0].children[0].children[0].checked=true;
}
(async()=>{
  await test('C01 native addon waits for footer Axios and initializes once',async()=>{
    const p=page('loading'); assert.equal(p.calls.length,0);
    assert.equal(p.events.DOMContentLoaded.options.once,true);
    p.document.readyState='interactive'; p.events.DOMContentLoaded.fn(); await flush();
    p.repeat(); await flush(); assert.equal(p.calls.length,1); assert.equal(p.calls[0].url,'/ipipd/options');
  });
  await test('C02 product fragment initializes immediately after DOM ready',async()=>{
    const p=page('complete'); await flush(); assert.equal(p.calls.length,1); assert.equal(p.root.dataset.initialized,'1');
  });
  await test('C03 existing import sends preserve-only payload and clears preview',async()=>{
    const p=page('complete'); await preview(p); await p.get('import').listeners.click();
    const call=p.calls.find(c=>c.url.endsWith('/import'));
    assert.equal(JSON.stringify(call.data.selected),JSON.stringify([{key:'group-USACALLAX',preserve:true}]));
    assert.equal(JSON.stringify(call.data.preview_tokens),JSON.stringify(['token-1']));
    assert.equal(call.data.product_group_id,'2'); assert.equal(call.data.client_menu_id,2402);
    assert.match(p.confirmations[0],/已经导入（商品 #7）/);
    assert.equal(p.get('import').disabled,true); assert.match(p.get('message').textContent,/保留已有商品/);
  });
  await test('C03B customer menu is optional and native navigation remains selectable',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    assert.doesNotMatch(html,/不关联栏目/);
    assert.match(html,/请选择栏目/);
    const p=page('complete'); await preview(p); p.get('menu').value='';
    await p.get('import').listeners.click();
    const call=p.calls.find(c=>c.url.endsWith('/import'));
    assert.equal(call.data.client_menu_id,0);
    assert.equal(p.calls.some(c=>c.url.endsWith('/import')),true);
  });
  await test('C03A cross-tag merge retains the one legacy product found by a later query',async()=>{
    const p=page('complete');await flush();
    p.behavior.tags=[{code:'NONE',name:'普通'},{code:'Premium',name:'精品'}];
    p.behavior.existingOnlyOnTag='Premium';p.get('server').value='7';p.get('city').value='USACALLAX';
    p.get('isp').value='2';p.get('tag').value='';p.get('group').value='2';p.get('menu').value='2402';
    await p.get('preview').listeners.click();
    const row=p.get('rows').children[0];assert.equal(row.children[1].children[0].disabled,true);
    assert.match(row.children[1].children[1].textContent,/已导入/);
    row.children[0].children[0].checked=true;row.children[0].children[0].listeners.change();
    await p.get('import').listeners.click();
    const call=p.calls.find(c=>c.url.endsWith('/import'));
    assert.equal(JSON.stringify(call.data.preview_tokens),JSON.stringify(['token-1','token-2']));
    assert.equal(JSON.stringify(call.data.selected),JSON.stringify([{key:'group-USACALLAX',preserve:true}]));
  });
  await test('C04 cancelled confirmation makes no import request and unlocks form',async()=>{
    const p=page('complete',false); await preview(p); await p.get('import').listeners.click();
    assert.equal(p.calls.some(c=>c.url.endsWith('/import')),false); assert.equal(p.get('fields').disabled,false);
  });
  await test('C05 changed query invalidates preview and blocks import',async()=>{
    const p=page('complete'); await preview(p); p.get('isp').listeners.input(); await p.get('import').listeners.click();
    assert.equal(p.calls.some(c=>c.url.endsWith('/import')),false); assert.match(p.get('message').textContent,/请先查询/);
  });
  await test('C06 selected country sends one inventory request and builds sellable filters',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();
    const calls=p.calls.filter(c=>c.url.endsWith('/preview'));
    assert.equal(calls.length,1); assert.equal(calls.every(c=>!!c.data.countryCode&&!c.data.cityCode),true);
    assert.equal(calls.some(c=>Object.hasOwn(c.data,'businessType')),false);
    assert.equal(p.get('rows').children.length,1);assert.match(p.get('message').textContent,/查询完成 1\/1/);
    assert.match(p.get('rows').children[0].children[2].children[0].textContent,/原生.*可用 999/);
  });
  await test('C07 failure marks incomplete results and prevents import',async()=>{
    const p=page('complete',true,1);await flush();p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();assert.equal(p.get('rows').children.length,0);
    assert.equal(p.get('import').disabled,true);assert.match(p.get('message').textContent,/未完成/);
    await p.get('import').listeners.click();assert.equal(p.calls.some(c=>c.url.endsWith('/import')),false);
  });
  await test('C08 changing country clears incompatible city and names remain upstream values',async()=>{
    const p=page('complete');await preview(p);p.get('city').value='USACALLAX';p.get('country').value='CAN';p.get('country').listeners.input();
    assert.equal(p.get('city').value,'');assert.equal(p.get('import').disabled,true);
    assert.equal(p.get('country').children[1].textContent,'美国');
  });
  await test('C09 empty country result never triggers extra business queries or invents stock',async()=>{
    const p=page('complete');await flush();p.behavior.empty=true;p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,1);
    assert.equal(p.get('rows').children.length,0);assert.match(p.get('message').textContent,/查询完成 1\/1/);assert.equal(p.get('import').disabled,true);
  });
  await test('C10 stop prevents following requests and disables partial imports',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
    p.behavior.onQuery=()=>p.get('stop').listeners.click();await p.get('preview').listeners.click();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,1);assert.equal(p.get('import').disabled,true);assert.equal(p.get('stop').hidden,true);assert.match(p.get('message').textContent,/已停止/);
  });
  await test('C11 new product defaults to upstream geographic names, not geographic codes',async()=>{
    const p=page('complete');p.behavior.newResource=true;await preview(p);
    assert.equal(p.get('rows').children[0].children[1].children[0].value,'美国-洛杉矶');
  });
  await test('C12 expired selected resource is freshly checked before import, not silently extended',async()=>{
    const p=page('complete');p.behavior.expired=true;p.behavior.key='key-1';await preview(p);p.behavior.expired=false;
    await p.get('import').listeners.click();assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,2);
    const imported=p.calls.find(c=>c.url.endsWith('/import'));assert.deepEqual(Array.from(imported.data.preview_tokens),['token-2']);
    const fresh=p.calls.filter(c=>c.url.endsWith('/preview'))[1];
    assert.equal(fresh.data.businessType,'upstream-selected');assert.equal(fresh.data.cityCode,'USACALLAX');
  });
  await test('C13 interface directory is loaded for choosing a query scope, without inventory calls',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';await p.get('dictionaries').listeners.click();
    assert.deepEqual(p.get('country').children.map(n=>n.value),['','USA','CAN']);
    assert.deepEqual(p.get('city').children.map(n=>n.value),['','USACALLAX','CANTOR']);
    for(const field of ['country','city']) assert.equal(p.get(field).disabled,false);
    assert.equal(p.calls.some(c=>c.url.endsWith('/preview')),false);
  });
  await test('C14 only stock-backed resources become geographic options and import rows',async()=>{
    const p=page('complete');p.behavior.usaOnly=true;await preview(p);
    assert.deepEqual(p.get('country').children.map(n=>n.value),['','USA']);
    assert.deepEqual(p.get('city').children.map(n=>n.value),['','USACALLAX']);
    assert.equal(p.get('rows').children.length,1);
    assert.doesNotMatch(p.get('rows').children[0].children[2].children[0].textContent,/波士顿|加拿大/);
    assert.match(p.get('city').children[1].textContent,/美国-洛杉矶/);
  });
  await test('C15 changing inventory scope keeps valid geography but prevents stale imports',async()=>{
    const p=page('complete');await preview(p);p.get('country').value='USA';await p.get('country').listeners.input();p.get('tag').listeners.input();
    assert.deepEqual(p.get('country').children.map(n=>n.value),['','USA','CAN']);
    assert.deepEqual(p.get('city').children.map(n=>n.value),['','USACALLAX']);
    assert.equal(p.get('country').value,'USA');assert.equal(p.get('city').value,'USACALLAX');
    assert.equal(p.get('country').disabled,false);assert.equal(p.get('import').disabled,true);
  });
  await test('C16 changing geography makes no calls and invalidates checked rows before import',async()=>{
    const p=page('complete');await preview(p);const count=p.calls.length;
    const us=p.get('rows').children[0];
    p.get('country').value='CAN';p.get('country').listeners.input();assert.equal(p.calls.length,count);
    assert.equal(p.get('rows').children.length,0);assert.equal(p.get('import').disabled,true);
    us.children[0].children[0].checked=true;
    await p.get('import').listeners.click();assert.equal(p.calls.some(c=>c.url.endsWith('/import')),false);
  });
  await test('C17 zero/disabled detail entries never become import rows; summary remains selectable',async()=>{
    for(const flag of ['zero','inactive']){
      const p=page('complete');await flush();p.behavior[flag]=true;p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
      await p.get('preview').listeners.click();assert.equal(p.get('rows').children.length,0);
      assert.equal(p.get('country').children.length,3);assert.equal(p.get('import').disabled,true);
    }
  });
  await test('C18 failed refresh removes formerly successful geographic options',async()=>{
    const p=page('complete');await preview(p);assert.equal(p.get('country').children.length,3);
    p.behavior.summaryFail=true;await p.get('dictionaries').listeners.click();
    for(const field of ['country','city']) assert.equal(p.get(field).disabled,true);
    assert.equal(p.get('rows').children.length,0);assert.equal(p.get('import').disabled,true);
  });
  await test('C19 exhausted detail stock clears rows without trapping other summary regions',async()=>{
    const p=page('complete');await preview(p);p.behavior.empty=true;await p.get('preview').listeners.click();
    assert.equal(p.get('country').children.length,3); // Summary remains usable for choosing another region.
    assert.equal(p.get('rows').children.length,0);assert.equal(p.get('import').disabled,true);
  });
  await test('C20 business selector is removed from the shipped template, not merely hidden',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    assert.doesNotMatch(html,/id=["']ipipd-business["']/);assert.doesNotMatch(source,/element\('business'\)/);
    const p=page('complete');await preview(p);assert.equal(p.get('business'),null);
  });
  await test('C20A customer navigation creation stays in native IDCsmart navigation',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    assert.doesNotMatch(html,/ipipd-create-menu|新建客户中心栏目|ipipd-menu-name|新栏目名称/);
    assert.doesNotMatch(source,/window\.prompt/);
    const p=page('complete');await flush();
    assert.equal(p.calls.some(c=>c.url.endsWith('/client_menu')&&Object.hasOwn(c.data,'name')),false);
  });
  await test('C20B database repair stays out of the normal import workflow',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    assert.doesNotMatch(html,/ipipd-initialize|初始化 \/ 补建模块表/);
    assert.doesNotMatch(source,/element\('initialize'\)/);
  });
  await test('C20C native navigation owns existing-product management',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    assert.doesNotMatch(html,/已有商品与栏目管理|ipipd-existing-products|ipipd-assign-menu/);
    assert.doesNotMatch(source,/showExistingProducts|mappedProducts|element\('assign-menu'\)/);
  });
  await test('C21 all ISP choices multiply only region and ISP, never business types',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';p.get('country').value='USA';p.get('tag').value='NONE';p.get('isp').value='';
    await p.get('preview').listeners.click();const calls=p.calls.filter(c=>c.url.endsWith('/preview'));
    assert.equal(calls.length,2);assert.equal(new Set(calls.map(c=>c.data.countryCode+':'+c.data.ispType+':'+c.data.tag)).size,2);
    assert.equal(calls.some(c=>Object.hasOwn(c.data,'businessType')),false);
  });
  await test('C21A shipped defaults are all ISP types and all channel tags',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    assert.match(html,/id="ipipd-isp"><option value="" selected>全部线路类型/);
    assert.match(html,/id="ipipd-tag"><option value="" selected>全部渠道标签/);
    const p=page('complete');await flush();
    assert.equal(p.get('isp').value,'');
    assert.equal(p.get('tag').value,'');
  });
  await test('C21B selecting a country schedules one automatic all-route query',async()=>{
    const p=page('complete');await flush();
    p.get('server').value='7';p.get('country').value='USA';p.get('country').listeners.change();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,0);
    assert.equal(p.pendingTimers(),1);
    await p.runTimers();
    const calls=p.calls.filter(c=>c.url.endsWith('/preview'));
    assert.equal(calls.length,2);
    assert.deepEqual(Array.from(new Set(calls.map(c=>c.data.ispType))).sort(),['1','2']);
    assert.equal(calls.every(c=>c.data.countryCode==='USA'&&c.data.tag==='NONE'),true);
    assert.match(p.get('message').textContent,/查询完成 2\/2/);
  });
  await test('C21C choosing a city debounces the country query and reuses all filters',async()=>{
    const p=page('complete');await flush();
    p.get('server').value='7';p.get('country').value='USA';p.get('country').listeners.change();
    p.get('city').value='USACALLAX';p.get('city').listeners.change();
    assert.equal(p.pendingTimers(),1);
    await p.runTimers();
    const calls=p.calls.filter(c=>c.url.endsWith('/preview'));
    assert.equal(calls.length,2);
    assert.equal(calls.every(c=>c.data.cityCode==='USACALLAX'&&!Object.hasOwn(c.data,'countryCode')),true);
    assert.deepEqual(Array.from(new Set(calls.map(c=>c.data.ispType))).sort(),['1','2']);
  });
  await test('C21D automatic all-route queries use at most two parallel requests',async()=>{
    const p=page('complete');await flush();
    p.behavior.tags=[{code:'NONE',name:'普通'},{code:'Premium',name:'精品'}];
    p.get('server').value='7';p.get('country').value='USA';p.get('country').listeners.change();
    await p.runTimers();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,4);
    assert.doesNotMatch(source,/setTimeout\(resolve, 200\)/);
    assert.match(source,/const concurrency = 2/);
  });
  await test('C21E country and city allow keyboard-friendly text search before selection',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    for(const name of ['country','city']) {
      assert.match(html,new RegExp('id="ipipd-'+name+'-search"[^>]+role="combobox"'));
      assert.match(html,new RegExp('id="ipipd-'+name+'-options"[^>]+role="listbox"'));
    }
    const p=page('complete');await flush();
    p.get('server').value='7';await p.get('server').listeners.change();
    const country=p.get('country-search'),countryList=p.get('country-options');
    assert.equal(country.disabled,false);
    country.listeners.focus();
    assert.deepEqual(countryList.children.map(item=>item.textContent),['请选择国家 / 地区','美国','加拿大']);
    country.value='加';country.listeners.input();
    assert.deepEqual(countryList.children.map(item=>item.textContent),['加拿大']);
    countryList.children[0].listeners.mousedown({preventDefault(){}});
    assert.equal(p.get('country').value,'CAN');
    assert.equal(country.value,'加拿大');
    p.get('country').listeners.input();
    const city=p.get('city-search'),cityList=p.get('city-options');
    city.listeners.focus();
    assert.deepEqual(cityList.children.map(item=>item.textContent),['不限城市（当前国家）','加拿大-多伦多']);
    city.value='多伦';city.listeners.input();
    assert.deepEqual(cityList.children.map(item=>item.textContent),['加拿大-多伦多']);
    cityList.children[0].listeners.mousedown({preventDefault(){}});
    assert.equal(p.get('city').value,'CANTOR');
    assert.equal(city.value,'加拿大-多伦多');
    city.value='';city.listeners.input();
    city.listeners.keydown({key:'ArrowDown',preventDefault(){}});
    city.listeners.keydown({key:'Enter',preventDefault(){}});
    assert.equal(p.get('city').value,'', 'keyboard Enter selects the highlighted city option');
    city.listeners.keydown({key:'ArrowDown',preventDefault(){}});
    city.listeners.keydown({key:'ArrowDown',preventDefault(){}});
    city.listeners.keydown({key:'Enter',preventDefault(){}});
    assert.equal(p.get('city').value,'CANTOR');
    assert.equal(city.value,'加拿大-多伦多');
    assert.doesNotMatch(source,/select\.children\.(find|filter)\(/);
    assert.doesNotMatch(source,/list\.children\.(find|filter)\(/);
    assert.match(source,/ArrowDown/);
    assert.match(source,/ArrowUp/);
    assert.match(source,/aria-activedescendant/);
  });
  await test('C22 new import sends the reviewed sale price, keeps custom name and shows upstream price',async()=>{
    const p=page('complete');p.behavior.newResource=true;await preview(p);
    const row=p.get('rows').children[0];assert.equal(row.children.length,6);
    assert.match(row.children[4].textContent,/CNY 35\.00.*30 天/);
    assert.equal(row.children[5].children[0].value,'35.00');
    row.children[1].children[0].value='我的纽约线路';
    await p.get('import').listeners.click();
    const selected=p.calls.find(c=>c.url.endsWith('/import')).data.selected[0];
    assert.equal(selected.name,'我的纽约线路');assert.equal(selected.pricing_mode,'profit_percent');assert.equal(selected.pricing_value,'0.00');assert.equal(Object.hasOwn(selected,'prices'),false);
    assert.equal(p.get('imported-products').children[0].children[0].href,'/test_admin/product_detail.htm?id=7');
  });
  await test('C22A profit percentage calculates every selected sale price and import sends it',async()=>{
    const p=page('complete');p.behavior.newResource=true;await preview(p);
    p.get('profit-mode').checked=true;p.get('fixed-mode').checked=false;p.get('profit-percent').value='20';
    await p.get('apply-pricing').listeners.click();
    assert.equal(p.get('rows').children[0].children[5].children[0].value,'42.00');
    assert.match(p.get('pricing-summary').textContent,/20\.00%.*线路/);
    await p.get('import').listeners.click();
    const selected=p.calls.find(c=>c.url.endsWith('/import')).data.selected[0];
    assert.equal(selected.pricing_mode,'profit_percent');assert.equal(selected.pricing_value,'20.00');
  });
  await test('C22D profit percentage uses each route cost and recommendation is 24 at 200 percent',async()=>{
    const p=page('complete');p.behavior.newResource=true;p.behavior.mixedCosts=true;await preview(p);
    p.get('profit-mode').checked=true;p.get('fixed-mode').checked=false;p.get('profit-percent').value='200';
    await p.get('apply-pricing').listeners.click();
    const row=p.get('rows').children[0];
    assert.equal(row.children[4].textContent,'CNY 10.00 / 30 天');
    assert.match(row.children[2].children[1].textContent,/成本 CNY 10\.00 → 售价 CNY 30\.00/);
    assert.match(row.children[2].children[3].textContent,/成本 CNY 8\.00 → 售价 CNY 24\.00/);
    assert.equal(row.children[5].children[0].value,'24.00');
    await p.get('import').listeners.click();
    const selected=p.calls.find(c=>c.url.endsWith('/import')).data.selected[0];
    assert.equal(selected.pricing_mode,'profit_percent');assert.equal(selected.pricing_value,'200.00');
  });
  await test('C22B fixed price applies to selected new products and below-upstream prices are blocked',async()=>{
    const p=page('complete');p.behavior.newResource=true;await preview(p);
    p.get('profit-mode').checked=false;p.get('fixed-mode').checked=true;p.get('fixed-price').value='50';
    await p.get('apply-pricing').listeners.click();
    assert.equal(p.get('rows').children[0].children[5].children[0].value,'50.00');
    p.get('fixed-price').value='34.99';await p.get('apply-pricing').listeners.click();
    assert.match(p.get('message').textContent,/固定价格不得低于/);
    assert.equal(p.get('rows').children[0].children[5].children[0].value,'50.00');
    p.get('fixed-price').value='50';await p.get('apply-pricing').listeners.click();
    await p.get('import').listeners.click();
    assert.equal(p.calls.find(c=>c.url.endsWith('/import')).data.selected[0].pricing_mode,'fixed');
    assert.equal(p.calls.find(c=>c.url.endsWith('/import')).data.selected[0].pricing_value,'50.00');
  });
  await test('C22C handwritten row price is used and cannot fall below upstream price',async()=>{
    const p=page('complete');p.behavior.newResource=true;await preview(p);
    const price=p.get('rows').children[0].children[5].children[0];
    price.value='48.88';price.listeners.input();
    await p.get('import').listeners.click();
    assert.equal(p.calls.find(c=>c.url.endsWith('/import')).data.selected[0].pricing_mode,'fixed');
    assert.equal(p.calls.find(c=>c.url.endsWith('/import')).data.selected[0].pricing_value,'48.88');
    const q=page('complete');q.behavior.newResource=true;await preview(q);
    const invalidPrice=q.get('rows').children[0].children[5].children[0];
    invalidPrice.value='34.99';invalidPrice.listeners.input();
    const before=q.calls.filter(c=>c.url.endsWith('/import')).length;
    await q.get('import').listeners.click();
    assert.equal(q.calls.filter(c=>c.url.endsWith('/import')).length,before);
    assert.match(q.get('message').textContent,/固定价格不得低于组内最高成本/);
  });
  await test('C23 selected city sends exactly one city-scoped query and stays selected',async()=>{
    const p=page('complete');await preview(p);
    const calls=p.calls.filter(c=>c.url.endsWith('/preview'));
    assert.equal(calls.length,1);assert.equal(calls[0].data.cityCode,'USACALLAX');
    assert.equal(Object.hasOwn(calls[0].data,'countryCode'),false);
    assert.equal(p.get('city').value,'USACALLAX');
  });
  await test('C24 success allows switching countries without a full scan or directory refresh',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();
    const count=p.calls.length;
    p.get('country').value='CAN';p.get('country').listeners.input();
    assert.equal(p.calls.length,count);assert.equal(p.get('city').value,'');
    assert.deepEqual(p.get('city').children.map(n=>n.value),['','CANTOR']);
    await p.get('preview').listeners.click();
    const calls=p.calls.filter(c=>c.url.endsWith('/preview'));
    assert.equal(calls.length,2);assert.equal(calls[1].data.countryCode,'CAN');
    assert.equal(Object.hasOwn(calls[1].data,'cityCode'),false);
    assert.match(p.get('rows').children[0].children[2].children[0].textContent,/原生.*可用 999/);
  });
  await test('C25 mismatched or removed geography blocks inventory instead of broadening scope',async()=>{
    for (const [country,city] of [['CAN','USACALLAX'],['REMOVED',''],['','REMOVED']]) {
      const p=page('complete');await flush();p.get('server').value='7';
      p.get('country').value=country;p.get('city').value=city;
      await p.get('preview').listeners.click();
      assert.equal(p.calls.some(c=>c.url.endsWith('/preview')),false);
      assert.match(p.get('message').textContent,/未请求库存/);assert.equal(p.get('import').disabled,true);
    }
  });
  await test('C26 select-all toggles every visible resource and reports selection count',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();
    assert.equal(p.get('rows').children.length,1);assert.equal(p.get('select-all').disabled,false);
    p.get('select-all').checked=true;p.get('select-all').listeners.change();
    assert.equal(p.get('rows').children.every(row=>row.children[0].children[0].checked),true);
    assert.match(p.get('selection-summary').textContent,/已选 1\/1/);
    p.get('select-all').checked=false;p.get('select-all').listeners.change();
    assert.equal(p.get('rows').children.some(row=>row.children[0].children[0].checked),false);
    assert.match(p.get('selection-summary').textContent,/已选 0\/1/);
  });
  await test('C27 individual changes set mixed state, then geography clears all selection',async()=>{
    const p=page('complete');p.behavior.rowCount=3;await preview(p);
    const first=p.get('rows').children[0].children[0].children[0];first.listeners.change();
    assert.equal(p.get('select-all').indeterminate,true);assert.equal(p.get('select-all').checked,false);
    assert.match(p.get('selection-summary').textContent,/已选 1\/3/);
    p.get('select-all').checked=true;p.get('select-all').listeners.change();
    first.checked=false;first.listeners.change();assert.equal(p.get('select-all').indeterminate,true);
    p.get('country').value='CAN';p.get('country').listeners.input();
    assert.equal(p.get('select-all').checked,false);assert.equal(p.get('select-all').indeterminate,false);
    assert.equal(p.get('select-all').disabled,true);assert.equal(p.get('selection-summary').textContent,'');
  });
  await test('C28 hidden or disabled rows are not selected by the header',async()=>{
    const p=page('complete');p.behavior.rowCount=3;await preview(p);
    const rows=p.get('rows').children;rows[1].hidden=true;rows[2].children[0].children[0].disabled=true;
    p.get('select-all').checked=true;p.get('select-all').listeners.change();
    assert.equal(rows[0].children[0].children[0].checked,true);
    assert.equal(!!rows[1].children[0].children[0].checked,false);assert.equal(!!rows[2].children[0].children[0].checked,false);
    assert.match(p.get('selection-summary').textContent,/已选 1\/1/);
  });
  await test('C29 empty or incomplete preview cannot be selected',async()=>{
    const p=page('complete',true,2);await flush();
    assert.equal(p.get('select-all').disabled,true);
    p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();assert.equal(p.get('rows').children.length,0);
    p.get('select-all').checked=true;p.get('select-all').listeners.change();
    assert.equal(p.get('select-all').disabled,true);assert.equal(p.get('select-all').checked,false);
  });
  await test('C30 selecting over 100 never imports; reducing to 100 enables import',async()=>{
    const p=page('complete');p.behavior.rowCount=101;await preview(p);
    p.get('select-all').checked=true;p.get('select-all').listeners.change();
    assert.match(p.get('selection-summary').textContent,/已选 101\/101/);assert.equal(p.get('import').disabled,true);
    await p.get('import').listeners.click();assert.equal(p.calls.some(c=>c.url.endsWith('/import')),false);
    const first=p.get('rows').children[0].children[0].children[0];first.checked=false;first.listeners.change();
    assert.equal(p.get('import').disabled,false);assert.match(p.get('selection-summary').textContent,/已选 100\/101/);
  });
  await test('C31 existing resource shows actual custom name separately from preserve note',async()=>{
    const p=page('complete');p.behavior.localName='自定义 <专线> & 名称';await preview(p);
    const cell=p.get('rows').children[0].children[1];
    assert.equal(cell.children[0].value,p.behavior.localName);assert.equal(cell.children[0].disabled,true);
    assert.equal(cell.children[1].textContent,'已导入，保留自定义名称');
    await p.get('import').listeners.click();
    assert.equal(JSON.stringify(p.calls.find(c=>c.url.endsWith('/import')).data.selected),JSON.stringify([{key:'group-USACALLAX',preserve:true}]));
  });
  await test('C32 new resources keep editable upstream names',async()=>{
    const p=page('complete');p.behavior.newResource=true;await preview(p);
    const cell=p.get('rows').children[0].children[1];
    assert.equal(cell.children[0].value,'美国-洛杉矶');assert.equal(cell.children[0].disabled,false);assert.equal(cell.children.length,1);
  });
  await test('C33 missing local name never masquerades as an upstream name',async()=>{
    const p=page('complete');p.behavior.missingName=true;await preview(p);
    const input=p.get('rows').children[0].children[1].children[0];
    assert.equal(input.value,'');assert.equal(input.placeholder,'名称未读取，请重新查询');assert.equal(input.disabled,true);
  });
  await test('C34 stale directory response cannot overwrite a newly selected interface',async()=>{
    const p=page('complete');p.behavior.directoryResolvers=[];await flush();
    p.get('server').value='7';p.get('server').listeners.change();
    p.get('server').value='9';p.get('server').listeners.change();
    assert.equal(p.behavior.directoryResolvers.length,2);
    const newer=p.behavior.directoryResolvers[1];newer.data.data.data.countries=[{code:'NEW',name:'第二接口国家'}];newer.data.data.data.cities=[];newer.resolve(newer.data);await flush();
    const older=p.behavior.directoryResolvers[0];older.data.data.data.countries=[{code:'OLD',name:'第一接口国家'}];older.data.data.data.cities=[];older.resolve(older.data);await flush();
    assert.deepEqual(p.get('country').children.map(o=>o.value),['','NEW']);
    assert.equal(p.get('country').children.some(o=>o.textContent==='第一接口国家'),false);
    p.behavior.directoryResolvers=null;p.get('isp').value='2';p.get('tag').value='NONE';
    assert.equal(p.get('country').disabled,false);
  });
  await test('C35 selected country avoids a full scan and excludes directory-only cities',async()=>{
    const p=page('complete');await flush();p.behavior.usaOnly=true;
    p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,1);
    assert.deepEqual(p.get('country').children.map(n=>n.value),['','USA']);
    assert.deepEqual(p.get('city').children.map(n=>n.value),['','USACALLAX']);
    assert.equal(p.get('fields').disabled,false);assert.equal(p.get('country').disabled,false);
    const calls=p.calls.length;p.get('country').value='USA';p.get('country').listeners.input();
    p.get('city').value='USACALLAX';p.get('city').listeners.input();assert.equal(p.calls.length,calls);
  });
  await test('C36 interface change auto-loads directory but never scans all countries',async()=>{
    const p=page('complete');p.behavior.directoryResolvers=[];await flush();
    p.get('server').value='7';p.get('server').listeners.change();
    assert.equal(p.behavior.directoryResolvers.length,1);
    const pending=p.behavior.directoryResolvers[0];pending.resolve(pending.data);await flush();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,0);
    assert.deepEqual(p.get('country').children.map(n=>n.value),['','USA','CAN']);
    assert.match(p.get('message').textContent,/选择国家或城市.*自动查询/);
  });
  await test('C37 blank scope never triggers an inventory or directory scan',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';const count=p.calls.length;
    await p.get('preview').listeners.click();assert.equal(p.calls.length,count);
    assert.match(p.get('message').textContent,/请先选择国家/);
  });
  await test('C38 summary filters follow ISP/tag and never automatically preview',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('server').listeners.change();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,0);
    assert.match(p.calls[p.calls.length-1].url,/server\/7\/directory\?ispType=2&tag=NONE$/);
    p.get('isp').value='1';await p.get('isp').listeners.input();
    assert.match(p.calls[p.calls.length-1].url,/ispType=1&tag=NONE$/);
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,0);
    assert.equal(p.get('rows').children.length,0);assert.equal(p.get('import').disabled,true);
  });
  await test('C38A changing ISP or tag preserves valid country and city selections',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('server').listeners.change();
    p.get('country').value='USA';await p.get('country').listeners.input();
    p.get('city').value='USACALLAX';await p.get('city').listeners.input();
    p.get('isp').value='';await p.get('isp').listeners.input();
    assert.equal(p.get('country').value,'USA');
    assert.equal(p.get('city').value,'USACALLAX');
    p.get('tag').value='NONE';await p.get('tag').listeners.input();
    assert.equal(p.get('country').value,'USA');
    assert.equal(p.get('city').value,'USACALLAX');
  });
  await test('C39 summary failure cannot fall back to tree or old interface locations',async()=>{
    const p=page('complete');await flush();p.get('server').value='7';await p.get('server').listeners.change();
    p.behavior.summaryFail=true;p.get('server').value='9';await p.get('server').listeners.change();
    assert.deepEqual(p.get('country').children.map(n=>n.value),['']);
    assert.equal(p.get('country').disabled,true);assert.equal(p.get('rows').children.length,0);
    assert.equal(p.calls.some(c=>c.url.endsWith('/preview')),false);assert.equal(p.get('fields').disabled,false);
  });
  await test('C40 Axios response rejection displays the server message instead of undefined',async()=>{
    const p=page('complete');await flush();p.behavior.responseFailure={status:400,msg:'上游连接超时，请重新查询'};
    p.get('server').value='7';p.get('country').value='USA';p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('preview').listeners.click();
    assert.match(p.get('message').textContent,/上游连接超时，请重新查询/);
    assert.doesNotMatch(p.get('message').textContent,/undefined/);
    assert.equal(p.get('import').disabled,true);
  });
  await test('C41 execution errors scroll the status message into view',async()=>{
    const p=page('complete');await flush();p.get('country').value='';p.get('city').value='';
    await p.get('preview').listeners.click();
    assert.match(p.get('message').textContent,/请先选择/);
    assert.equal(p.get('message').scrolledIntoView,true);
  });
  await test('C42 catalog script uses a new cache key after removing legacy controls',async()=>{
    const html=fs.readFileSync(require('node:path').join(__dirname,'../../public/plugins/server/ipipd/template/admin/catalog.html'),'utf8');
    assert.match(html,/catalog\.js\?v=20261201-searchable-locations-v2/);
    assert.doesNotMatch(html,/catalog\.js\?v=20261118-line-pricing-v1/);
  });
  await test('C43 one unpriced route is skipped without aborting priced routes',async()=>{
    const p=page('complete');p.behavior.unpricedVariant=true;await preview(p);
    assert.equal(p.get('rows').children.length,1);
    p.get('rows').children[0].children[0].children[0].listeners.change();
    assert.equal(p.get('import').disabled,false);
    assert.match(p.get('message').textContent,/已跳过 1 条缺少可信上游价格的线路/);
    assert.doesNotMatch(p.get('message').textContent,/价格格式异常/);
  });
  await test('C44 existing city exposes new routes separately and appends by stable key',async()=>{
    const p=page('complete');p.behavior.newRoute=true;await preview(p);
    assert.equal(p.get('rows').children.length,2);
    const detail=p.get('rows').children[1];
    const box=detail.children[0].children[0];
    assert.match(box.children[0].textContent,/新增线路/);
    assert.match(box.children[1].children[0].textContent,/原生.*可用 77/);
    assert.match(box.children[1].children[1].textContent,/成本 CNY 42\.00.*售价 CNY 42\.00/);
    await box.children[1].children[2].listeners.click();await flush();await flush();
    const call=p.calls.find(c=>c.url.endsWith('/append'));
    assert.equal(call.data.selected[0].key,'group-USACALLAX');
    assert.equal(call.data.selected[0].variants[0],'group-USACALLAX-new');
    assert.equal(detail.hidden,true);
    assert.match(p.get('message').textContent,/已向商品 #7 添加 1 条新线路/);
    assert.equal(p.calls.some(c=>c.url.endsWith('/import')),false);
  });
  await test('C45 append failure keeps the new route available for retry',async()=>{
    const p=page('complete');p.behavior.newRoute=true;p.behavior.appendFailure={status:400,msg:'预览已过期，请重新查询'};
    await preview(p);
    const detail=p.get('rows').children[1],button=detail.children[0].children[0].children[1].children[2];
    await button.listeners.click();await flush();
    assert.equal(detail.hidden,false);
    assert.match(p.get('message').textContent,/预览已过期/);
    assert.equal(button.disabled,false);
  });
  await test('C46 manual detection only runs on click and hides unrelated catalog rows',async()=>{
    const p=page('complete');p.behavior.newRoute=true;await flush();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,0);
    p.get('server').value='7';p.get('country').value='USA';p.get('city').value='USACALLAX';
    p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('detect-new').listeners.click();await flush();
    assert.equal(p.calls.filter(c=>c.url.endsWith('/preview')).length,1);
    assert.match(p.get('message').textContent,/检测完成.*1 个已导入商品.*1 条新增线路/);
    assert.equal(p.get('import').disabled,true);
    assert.equal(p.get('select-all').disabled,true);
  });
  await test('C47 manual detection with no new routes reports an empty result',async()=>{
    const p=page('complete');await flush();
    p.get('server').value='7';p.get('country').value='USA';p.get('city').value='USACALLAX';
    p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('detect-new').listeners.click();await flush();
    assert.equal(p.get('rows').children.length,0);
    assert.match(p.get('message').textContent,/未发现新增线路/);
  });
  await test('C48 all eligible new routes can be added in one manual action',async()=>{
    const p=page('complete');await flush();p.behavior.newRoute=true;p.behavior.newRouteCount=2;
    p.get('server').value='7';p.get('country').value='USA';p.get('city').value='USACALLAX';
    p.get('isp').value='2';p.get('tag').value='NONE';
    await p.get('detect-new').listeners.click();await flush();
    const detail=p.get('rows').children[1],box=detail.children[0].children[0];
    const actions=box.children.find(child=>child.className==='ipipd-new-routes-actions');
    assert.ok(actions);
    await actions.children[0].listeners.click();await flush();await flush();
    const call=p.calls.find(c=>c.url.endsWith('/append'));
    assert.equal(call.data.selected[0].variants.length,2);
  });
  console.log('CATALOG UI RESULT passed='+passed+' failed=0');
})().catch(e=>{console.error(e);process.exitCode=1;});
