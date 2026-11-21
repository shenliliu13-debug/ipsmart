'use strict';
// Local visual/interaction fixture. Serves ONLY allowlisted module UI assets; no IDCsmart bootstrap.
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const directory = path.resolve(__dirname, '../../public/plugins/server/ipipd/template/admin');
const clientDirectory = path.resolve(directory, '../client');
const fakeApi = `
const Axios = async config => {
  const rows = [{key:'a'.repeat(64),name:'IPIPD USA SFO RESIDENTIAL',city_name:'旧金山',resource:{countryCode:'USA',cityCode:'SFO',businessType:'RESIDENTIAL',ispType:2,tag:'NONE'},available_count:20,existing_product_id:null,upstream_price:'35.00',currency:'CNY'},
    {key:'b'.repeat(64),name:'IPIPD USA NYC RESIDENTIAL',city_name:'纽约',resource:{countryCode:'USA',cityCode:'NYC',businessType:'RESIDENTIAL',ispType:2,tag:'NONE'},available_count:8,existing_product_id:88,existing_product_name:'我的纽约专线'}];
  let data;
  if(config.url.endsWith('/options')) data={servers:[{id:5,name:'模拟 IPIPD 接口',url:'https://api-sandbox.ipipd.com'}],groups:[{id:2,name:'代理产品',parent_id:1}],client_menus:[{id:2402,name:'IPIPD 代理'}],mapped_products:[],currency_code:'CNY'};
  else if(config.url.includes('/directory?')) data={source:'available_locations_summary',countries:[{code:'USA',name:'美国'}],cities:[{code:'SFO',name:'旧金山',country_code:'USA',country_name:'美国'},{code:'NYC',name:'纽约',country_code:'USA',country_name:'美国'}],tags:[{code:'NONE',name:'普通'}]};
  else if(config.url.endsWith('/dictionaries')) data={tags:[{code:'NONE',name:'无标签'}],business_types:[{code:'RESIDENTIAL',name:'住宅代理'}]};
  else if(config.url.endsWith('/preview')) data={rows,preview_token:'c'.repeat(64),expires_at:9999999999};
  else if(config.url.endsWith('/import')) {
    if(config.data.selected.some(x=>!x.preserve && !x.sale_price)) throw {data:{msg:'必须设置销售价格'}};
    data={items:config.data.selected.map((x,i)=>({product_id:100+i,action:x.key===rows[1].key?'preserved':'created_published',price:x.sale_price||'35.00',upstream_price:'35.00',currency:'CNY'}))};
  } else if(config.url.endsWith('/initialize')) data={installed:true};
  else throw new Error('Unknown mock endpoint');
  return {data:{status:200,data}};
};`;
const server = http.createServer((req, res) => {
  if (req.method !== 'GET') { res.writeHead(405); res.end(); return; }
  const url = new URL(req.url, 'http://localhost');
  if (url.pathname === '/delivery' || url.pathname === '/order') {
    const type=url.pathname.slice(1);
    const fragment=fs.readFileSync(path.join(clientDirectory,type+'.html'),'utf8').replace('{$ipipd_host_id}','9').replace('{$ipipd_product_id}','5');
    const mock=`window.Axios={get:async()=>({data:{status:200,data:{host_id:9,state:'delivered',credentials_available:true,ip:'192.0.2.10',port:1080,expires_at:2000000000}}}),post:async(url,body)=>({data:{status:200,data:url.endsWith('/credentials')?{host_id:9,state:'delivered',credentials_available:true,credentials:{username:'fixture-user',password:'fixture-only-password'}}:{price:body.config_options?.days===60?'38.00':'20.00',price_total:body.config_options?.days===60?'38.00':'20.00'}}})};`;
    res.writeHead(200,{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'});
    res.end('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPIPD 本地模拟 '+type+'</title></head><body><p>仅本地模拟数据 · 不连接 IDCsmart 或 IPIPD</p><script>'+mock+'</script>'+fragment+'</body></html>'); return;
  }
  if (url.pathname === '/') {
    const fragment = fs.readFileSync(path.join(directory,'catalog.html'),'utf8').replace('{$ipipd_server_id}','5');
    res.writeHead(200, {'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'});
    res.end('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>IPIPD 模拟导入测试</title></head><body><script>'+fakeApi+'</script>'+fragment+'</body></html>');
    return;
  }
  const asset = url.pathname === '/plugins/server/ipipd/template/admin/catalog.css' ? 'catalog.css' :
    url.pathname === '/plugins/server/ipipd/template/admin/catalog.js' ? 'catalog.js' : null;
  const clientAsset=['delivery.css','delivery.js','renewal.css','renewal.js','order.css','order.js'].find(name=>url.pathname==='/plugins/server/ipipd/template/client/'+name);
  if (clientAsset) {
    res.writeHead(200,{'Content-Type':clientAsset.endsWith('.js')?'text/javascript; charset=utf-8':'text/css; charset=utf-8','Cache-Control':'no-store'});
    res.end(fs.readFileSync(path.join(clientDirectory,clientAsset))); return;
  }
  if (!asset) { res.writeHead(404); res.end(); return; }
  res.writeHead(200, {'Content-Type':asset.endsWith('.js')?'text/javascript; charset=utf-8':'text/css; charset=utf-8','Cache-Control':'no-store'});
  res.end(fs.readFileSync(path.join(directory,asset)));
});
server.listen(0,'127.0.0.1',()=>console.log('Mock UI: http://127.0.0.1:'+server.address().port+'/'));
