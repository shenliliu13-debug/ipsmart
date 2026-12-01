'use strict';
const fs=require('node:fs');
const path=require('node:path');
const assert=require('node:assert/strict');
const root=path.join(__dirname,'../../public/plugins');
const html=fs.readFileSync(path.join(root,'addon/ipipd_manager/template/admin/index.html'),'utf8');
const css=fs.readFileSync(path.join(root,'addon/ipipd_manager/template/admin/manager.css'),'utf8');
const catalog=fs.readFileSync(path.join(root,'server/ipipd/template/admin/catalog.html'),'utf8');
const expiry=fs.readFileSync(path.join(root,'server/ipipd/template/admin/expiry.html'),'utf8');
let passed=0;
const test=(name,fn)=>{fn();passed++;console.log('PASS '+name);};
const position=(needle)=>html.indexOf(needle);

test('L01 management cards are stacked without the legacy two-column wrapper',()=>{
  assert.equal(html.includes('ipipd-top-grid'),false);
  assert.equal(css.includes('ipipd-top-grid'),false);
});

test('L02 quick start is first and leads directly into the sync note',()=>{
  const guide=position('aria-label="快速开始"');
  const steps=position('class="ipipd-steps"');
  const sync=position('class="ipipd-sync-note"');
  assert.ok(guide>=0&&guide<steps&&steps<sync);
});

test('L03 resource, operations and upgrade areas render in independent order',()=>{
  const guide=position('aria-label="快速开始"');
  const catalog=position('catalog.html');
  const expiry=position('expiry.html');
  const stock=position('id="ipipd-stock-sync"');
  const updater=position('id="ipipd-updater"');
  assert.ok(guide<catalog&&catalog<expiry&&expiry<stock&&stock<updater);
});

test('L04 quick-start steps are horizontal on desktop',()=>{
  assert.match(css,/#ipipd-manager \.ipipd-steps\s*\{[\s\S]*?grid-template-columns:\s*repeat\(4,\s*minmax\(0,\s*1fr\)\)/);
});

test('L05 quick-start steps wrap to two then one column responsively',()=>{
  assert.match(css,/@media \(max-width: 900px\)\s*\{[\s\S]*?\.ipipd-steps\s*\{\s*grid-template-columns:\s*repeat\(2,\s*minmax\(0,\s*1fr\)\)/);
  assert.match(css,/@media \(max-width: 700px\)\s*\{[\s\S]*?\.ipipd-steps\s*\{\s*grid-template-columns:\s*1fr/);
});

test('L06 redundant helper labels requested for removal stay absent',()=>{
  assert.equal(html.includes('四步完成资源上架'),false);
  assert.equal(html.includes('IPIPD 资源控制台'),false);
  assert.equal(html.includes('统一配置上游接口、同步有库存地区、导入商品并维护已售资源。'),false);
  assert.equal(html.includes('无需预先创建商品。导入过程不会向上游采购或预留库存。'),false);
  assert.equal(html.includes('<span class="ipipd-card-kicker">系统维护</span>'),false);
  assert.equal(html.includes('<span class="ipipd-card-tag">安全更新</span>'),false);
  assert.equal(html.includes('<span class="ipipd-card-kicker">离线安装</span>'),false);
  assert.equal(html.includes('<span class="ipipd-card-tag">ZIP 上传</span>'),false);
  assert.equal(html.includes('直接上传 <code>ipipd-X.Y.Z.zip</code>。'),false);
  assert.equal(catalog.includes('<span class="ipipd-section-kicker">资源中心</span>'),false);
  assert.equal(catalog.includes('选择接口和地区，预览真实库存与上游价格，再导入为 IDCsmart 原生商品。'),false);
  assert.equal(expiry.includes('<span class="ipipd-section-kicker">运维检查</span>'),false);
  assert.equal(expiry.includes('<span class="ipipd-section-chip">只读检测</span>'),false);
});

test('L07 weekly line task card exposes status, counters, copyable command and Baota steps',()=>{
  assert.match(html,/id="ipipd-route-sync"/);
  assert.match(html,/id="ipipd-route-sync-state"/);
  assert.match(html,/id="ipipd-route-sync-command"/);
  assert.match(html,/id="ipipd-route-sync-next"/);
  assert.match(html,/宝塔计划任务怎么设置/);
  assert.match(html,/route-sync\/status/);
  assert.match(html,/每 7 天执行一次/);
  assert.equal(html.includes('cd /www/wwwroot/你的站点目录'),false);
  assert.match(css,/#ipipd-manager \.ipipd-route-sync-metrics/);
});

test('L08 stock sync card exposes native-cron status and administrator actions',()=>{
  assert.match(html,/id="ipipd-stock-sync"/);
  assert.match(html,/id="ipipd-stock-sync-state"/);
  assert.match(html,/id="ipipd-stock-sync-run"/);
  assert.match(html,/id="ipipd-stock-sync-command"/);
  assert.match(html,/stock-sync\/status/);
  assert.match(html,/stock-sync\/run/);
  assert.match(html,/建议每 15 分钟执行一次/);
  assert.match(css,/#ipipd-manager > #ipipd-stock-sync/);
});

console.log('MANAGER LAYOUT RESULT passed='+passed+' failed=0');
