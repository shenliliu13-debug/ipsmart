'use strict';
const fs=require('node:fs');
const path=require('node:path');
const assert=require('node:assert/strict');
const root=path.join(__dirname,'../../public/plugins');
const html=fs.readFileSync(path.join(root,'addon/ipipd_manager/template/admin/index.html'),'utf8');
const css=fs.readFileSync(path.join(root,'addon/ipipd_manager/template/admin/manager.css'),'utf8');
const controller=fs.readFileSync(path.join(root,'server/ipipd/controller/admin/UpdateController.php'),'utf8');
const routes=fs.readFileSync(path.join(root,'server/ipipd/route.php'),'utf8');
const updater=fs.readFileSync(path.join(root,'server/ipipd/logic/UpdateService.php'),'utf8');
let passed=0;
const test=(name,fn)=>{fn();passed++;console.log('PASS '+name);};
test('U01 manual install section is below the existing module updater',()=>{
  assert.ok(html.indexOf('手动安装与更新')>html.indexOf('模块升级'));
  assert.match(html,/id="ipipd-update-package"/);
  assert.match(html,/type="file"/);
  assert.match(html,/accept="\.zip/);
  assert.match(html,/id="ipipd-update-upload"/);
});
test('U02 browser uploads multipart ZIP without a JSON content type',()=>{
  assert.match(html,/new FormData\(\)/);
  assert.match(html,/body\.append\('package',file\)/);
  assert.match(html,/update\/upload/);
  assert.match(html,/52428800/);
});
test('U03 upload feedback updates the installed version and reports errors',()=>{
  assert.match(html,/setVersion\(r\.data\.version\)/);
  assert.match(html,/同版本修复/);
  assert.match(html,/安装失败，当前版本未切换/);
  assert.match(html,/class="[^"]*manual-update-status/);
});
test('U04 server route is POST-only behind the administrator controller',()=>{
  assert.match(routes,/Route::post\('update\/upload'/);
  assert.match(routes,/UpdateController@upload/);
  assert.match(controller,/request\(\)->file\('package'\)/);
  assert.match(controller,/installUploadedPackage/);
  assert.match(controller,/get_admin_id\(\)!==1/);
});
test('U05 responsive file picker and status styles are shipped',()=>{
  assert.match(css,/\.ipipd-manual-update-controls/);
  assert.match(css,/\.ipipd-manual-update-status\.is-ready/);
  assert.match(css,/\.ipipd-manual-update-status\.is-error/);
  assert.match(css,/grid-template-columns: 1fr/);
});
test('U06 update check always exits its busy state and times out with a message',()=>{
  assert.match(html,/AbortController/);
  assert.match(html,/update\/check',undefined,40000/);
  assert.match(html,/check\.textContent='检查中…'/);
  assert.match(html,/正在检查 GitHub Release，最长等待 40 秒/);
  assert.match(html,/检查更新超时/);
  assert.match(html,/check\.removeAttribute\('aria-busy'\)/);
  assert.match(updater,/CURLE_OPERATION_TIMEDOUT/);
  assert.match(updater,/连接 GitHub 超时/);
});
test('U07 public GitHub releases update without an administrator token',()=>{
  assert.match(html,/公开仓库无需 Token/);
  assert.doesNotMatch(html,/GitHub 私有仓库只读 Token/);
  assert.doesNotMatch(html,/update\/token/);
  assert.match(updater,/self::requestOnce\(\$url,\$accept,null\)/);
  assert.match(updater,/\$token=self::token\(\)/);
  assert.match(updater,/if \(\$token!==null\) \$headers\[\]='Authorization: Bearer '/);
  assert.match(updater,/in_array\(\$anonymous\['code'\],\[401,403,404,429\],true\)/);
  assert.match(updater,/self::requestOnce\(\$url,\$accept,\$token\)/);
});
test('U08 completed installs verify that the database version was synchronized',()=>{
  assert.match(html,/function verifyVersion\(expected,onSuccess,onFailure\)/);
  assert.match(html,/call\('GET','version',undefined,15000\)/);
  assert.match(html,/正在核对数据库版本/);
  assert.match(html,/数据库版本已同步/);
  assert.match(html,/数据库版本核验失败/);
  assert.match(controller,/function check\(\).*PluginVersionSync::repairOnce\(\).*UpdateService::check\(\)/s);
});
console.log('MANUAL UPDATE UI RESULT passed='+passed+' failed=0');
