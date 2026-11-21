<?php
// Explicit local-only navigation repair and regression. No upstream, payment, or host creation.
if (PHP_SAPI!=='cli' || getenv('IPIPD_TEST_CLIENT_MENU')!=='1') { exit(2); }
ini_set('display_errors','0');
$site='D:/ipipd-local-validation-runtime/web-test-20260908'; require $site.'/config.php';
if (DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 || DATABASE_NAME!=='ipipd_validation_20260908_185256_194914') { exit(2); }
$pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$passed=0;
function menuCheck($label,$ok) { global $passed; if (!$ok) { throw new RuntimeException($label); } echo 'PASS '.$label.PHP_EOL; $passed++; }
function menuHttp($method,$path,$data=[],$jwt='') {
    $allowed=$method==='GET' ? '#^/(gkctlrjs/v1/ipipd/options|console/v1/(menu|home/host\?m=[0-9]+|host/19))$#D' : '#^/(gkctlrjs/v1/(login|ipipd/client_menu|ipipd/server/[0-9]+/(client_menu|import))|console/v1/login)$#D';
    if (!in_array($method,['GET','POST'],true) || !preg_match($allowed,$path)) { throw new RuntimeException('Out of scope request'); }
    $c=curl_init('http://127.0.0.1:18731'.$path); $headers=['Accept: application/json'];
    if ($jwt) { $headers[]='Authorization: Bearer '.$jwt; }
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>30]);
    if ($method==='POST') { $headers[]='Content-Type: application/json'; curl_setopt($c,CURLOPT_POST,true); curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($data)); }
    curl_setopt($c,CURLOPT_HTTPHEADER,$headers); $r=curl_exec($c); $code=curl_getinfo($c,CURLINFO_HTTP_CODE); curl_close($c);
    return json_decode($r,true) ?: ['status'=>$code];
}
function menuPreview($serverId,array $rows) {
    global $pdo; $token=bin2hex(random_bytes(32));
    $s=$pdo->query('SELECT url,username FROM idcsmart_server WHERE id='.(int)$serverId)->fetch(PDO::FETCH_ASSOC);
    $p=['server_id'=>$serverId,'admin_id'=>1,'fingerprint'=>hash('sha256',rtrim($s['url'],'/')."\n".$s['username']),'rows'=>$rows];
    $pdo->prepare('INSERT INTO idcsmart_module_ipipd_preview(token_hash,payload,result,expires_at,create_time) VALUES(?,?,NULL,?,?)')->execute([hash('sha256',$token),json_encode($p),time()+600,time()]); return $token;
}
try {
    $before=$pdo->query("SELECT * FROM idcsmart_menu WHERE type='home' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $menuBefore=$pdo->query("SELECT * FROM idcsmart_menu WHERE id=2427 AND type='home' AND name='静态IP'")->fetch(PDO::FETCH_ASSOC);
    $hostBefore=$pdo->query('SELECT * FROM idcsmart_host WHERE id=19')->fetch(PDO::FETCH_ASSOC);
    $opBefore=$pdo->query('SELECT * FROM idcsmart_module_ipipd_operation WHERE host_id=19')->fetch(PDO::FETCH_ASSOC);
    $r=menuHttp('POST','/gkctlrjs/v1/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
    $jwt=$r['data']['jwt'] ?? ''; menuCheck('N01 native admin login',(bool)$jwt);
    $id=(int)($menuBefore['id'] ?? 0); menuCheck('N02 existing native customer product menu available',$id===2427);
    $r=menuHttp('GET','/gkctlrjs/v1/ipipd/options',[],$jwt); $optionIds=array_map('intval',array_column($r['data']['client_menus'] ?? [],'id'));
    menuCheck('N03 all native product-list menus are selectable',in_array(2427,$optionIds,true)&&in_array(2428,$optionIds,true)&&in_array(2429,$optionIds,true)&&in_array(2430,$optionIds,true));
    $productIds=array_map('intval',$pdo->query("SELECT m.product_id FROM idcsmart_module_ipipd_product m JOIN idcsmart_product p ON p.id=m.product_id WHERE m.server_id=7 AND p.type='server' AND p.rel_id=7 ORDER BY m.product_id")->fetchAll(PDO::FETCH_COLUMN));
    menuCheck('N03A mapped IPIPD product available for navigation test',count($productIds)>=1);
    $productBefore=$pdo->prepare('SELECT * FROM idcsmart_product WHERE id IN ('.implode(',',array_fill(0,count($productIds),'?')).') ORDER BY id'); $productBefore->execute($productIds); $productBefore=$productBefore->fetchAll(PDO::FETCH_ASSOC);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>$productIds],$jwt); menuCheck('N04 existing real products linked without repurchase',($r['status'] ?? 0)===200);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/client_menu',['name'=>'IPIPD 多栏目关联测试'],$jwt); $overlapMenu=(int)($r['data']['id'] ?? 0); menuCheck('N04A second native customer menu created for overlap check',$overlapMenu>0);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$overlapMenu,'product_ids'=>[$productIds[0]]],$jwt);
    $overlapTarget=json_decode((string)$pdo->query('SELECT product_id FROM idcsmart_menu WHERE id='.$overlapMenu)->fetchColumn(),true);
    $overlapFirst=json_decode((string)$pdo->query('SELECT product_id FROM idcsmart_menu WHERE id='.$id)->fetchColumn(),true);
    menuCheck('N04B same product may belong to multiple native menus',($r['status'] ?? 0)===200&&in_array($productIds[0],$overlapTarget,true)&&in_array($productIds[0],$overlapFirst,true));
    $pdo->prepare("DELETE FROM idcsmart_menu WHERE id=? AND name='IPIPD 多栏目关联测试'")->execute([$overlapMenu]);
    $dcimBefore=$pdo->query("SELECT * FROM idcsmart_menu WHERE id=2429 AND type='home'")->fetch(PDO::FETCH_ASSOC);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>2429,'product_ids'=>[$productIds[0]]],$jwt);
    $dcimAfter=$pdo->query("SELECT * FROM idcsmart_menu WHERE id=2429")->fetch(PDO::FETCH_ASSOC);
    $dcimProducts=json_decode((string)($dcimAfter['product_id'] ?? ''),true);
    menuCheck('N05 native DCIM menu accepts IPIPD and becomes cross-module',($r['status'] ?? 0)===200 && (int)$dcimAfter['is_cross_module']===1 && in_array('ipipd',explode(',',(string)$dcimAfter['module']),true) && in_array($productIds[0],array_map('intval',$dcimProducts),true));
    if ($dcimBefore) {
        $restore=$pdo->prepare('UPDATE idcsmart_menu SET module=?,res_module=?,product_id=?,is_cross_module=?,select_field=? WHERE id=2429');
        $restore->execute([$dcimBefore['module'],$dcimBefore['res_module'],$dcimBefore['product_id'],$dcimBefore['is_cross_module'],$dcimBefore['select_field']]);
    }
    $unrelated=(int)$pdo->query("SELECT p.id FROM idcsmart_product p LEFT JOIN idcsmart_module_ipipd_product m ON m.product_id=p.id WHERE m.product_id IS NULL ORDER BY p.id LIMIT 1")->fetchColumn();
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>[$unrelated]],$jwt); menuCheck('N06 unrelated product rejected',($r['status'] ?? 0)===400);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>[$productIds[0]]]); menuCheck('N07 anonymous binding denied',in_array($r['status'] ?? 0,[401,403],true));
    $idList=implode(',',array_fill(0,count($productIds),'?')); $mapQuery=$pdo->prepare('SELECT * FROM idcsmart_module_ipipd_product WHERE product_id IN ('.$idList.')'); $mapQuery->execute($productIds); $maps=$mapQuery->fetchAll(PDO::FETCH_ASSOC); $rows=[]; $selected=[];
    foreach ($maps as $m) { $rows[]=['key'=>$m['resource_key'],'resource'=>json_decode($m['resource'],true),'available_count'=>999,'upstream_price'=>'35.00','currency'=>'CNY']; $selected[]=['key'=>$m['resource_key'],'preserve'=>true]; }
    $token=menuPreview(7,$rows); $input=['preview_token'=>$token,'product_group_id'=>2,'selected'=>$selected,'client_menu_id'=>$id];
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt); menuCheck('N08 import binds menu and preserves existing products',($r['status'] ?? 0)===200 && count($r['data']['items'])===count($maps) && $r['data']['client_menu']['menu_id']===$id);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt); menuCheck('N09 identical import replay safe',($r['status'] ?? 0)===200);
    $input['client_menu_id']=999999; $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt); menuCheck('N10 consumed preview cannot switch menu',($r['status'] ?? 0)===400);
    unset($input['client_menu_id']); $input['preview_token']=menuPreview(7,$rows); $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt);
    menuCheck('N11 import can create product without forcing a customer menu',($r['status'] ?? 0)===200 && !isset($r['data']['client_menu']));
    require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/CatalogRules.php';
    require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/CatalogDirectory.php';
    require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/ProductGroup.php';
    $fixtureServerId=(int)$pdo->query("SELECT id FROM idcsmart_server WHERE module='ipipd' AND status=1 AND upstream_use=0 AND id<>7 ORDER BY id LIMIT 1")->fetchColumn();
    menuCheck('N11A enabled isolated import fixture server available',$fixtureServerId>0);
    $synthetic=\server\ipipd\lib\CatalogRules::rows($fixtureServerId,['cityCode'=>'LOCAL-MENU-TEST','ispType'=>1,'tag'=>'LOCAL'],[['countryCode'=>'US','cityCode'=>'LOCAL-MENU-TEST','businessType'=>'LOCAL','availableCount'=>1]]);
    $synthetic[0]['upstream_price']='35.00'; $synthetic[0]['currency']='CNY';
    $rejectedCity='LOCAL-ROLLBACK-'.bin2hex(random_bytes(6));
    $rejectedRows=\server\ipipd\lib\CatalogRules::rows($fixtureServerId,['cityCode'=>$rejectedCity,'ispType'=>1,'tag'=>'LOCAL'],[['countryCode'=>'US','cityCode'=>$rejectedCity,'businessType'=>'LOCAL','availableCount'=>1]]);
    $rejectedRows[0]['upstream_price']='35.00'; $rejectedRows[0]['currency']='CNY';
    $input=['preview_token'=>menuPreview($fixtureServerId,$rejectedRows),'product_group_id'=>2,'client_menu_id'=>999999,'selected'=>[['key'=>$rejectedRows[0]['key'],'name'=>'IPIPD LOCAL NAVIGATION TEST - NOT FOR SALE']]];
    $count=(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_product')->fetchColumn();
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/'.$fixtureServerId.'/import',$input,$jwt);
    menuCheck('N12 invalid menu rolls back native product creation',($r['status'] ?? 0)===400 && (int)$pdo->query('SELECT COUNT(*) FROM idcsmart_product')->fetchColumn()===$count);
    $input['client_menu_id']=$id; $input['preview_token']=menuPreview($fixtureServerId,$synthetic); $input['selected'][0]['key']=$synthetic[0]['key'];
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/'.$fixtureServerId.'/import',$input,$jwt);
    $fixture=(int)($r['data']['items'][0]['product_id'] ?? 0);
    menuCheck('N13 new published native product and menu commit together'.(($r['status'] ?? 0)===200 ? '' : ' ['.($r['msg'] ?? 'unknown').']'),($r['status'] ?? 0)===200 && $fixture>0);
    $p=$pdo->query('SELECT hidden,qty,auto_setup FROM idcsmart_product WHERE id='.$fixture)->fetch(PDO::FETCH_ASSOC);
    menuCheck('N14 imported fixture is published with stock snapshot and no automatic setup',(int)$p['hidden']===0 && (int)$p['qty']===1 && (int)$p['auto_setup']===0);
    $encoded=openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172');
    foreach (['ipipd-purchase@example.invalid','ipipd-other@example.invalid'] as $email) {
        $r=menuHttp('POST','/console/v1/login',['type'=>'password','account'=>$email,'password'=>$encoded,'remember_password'=>0]); $client=$r['data']['jwt'] ?? ''; menuCheck('N15 native customer login '.$email,(bool)$client);
        $r=menuHttp('GET','/console/v1/menu',[],$client);
        $find=function($menus) use (&$find,$id) { foreach ($menus as $m) { if ((int)($m['id'] ?? 0)===$id) { return $m; } $child=$find($m['child'] ?? []); if ($child) return $child; } return null; };
        $menu=$find($r['data']['menu'] ?? []); menuCheck('N16 real left menu points to native cross-module list',($menu['url'] ?? '')==='crossModule.htm?m='.$id);
        $r=menuHttp('GET','/console/v1/home/host?m='.$id,[],$client); $ids=array_map('intval',array_column($r['data']['list'] ?? [],'id'));
        menuCheck('N17 menu-filtered list enforces customer ownership',($r['status'] ?? 0)===200 && ($email==='ipipd-purchase@example.invalid' ? in_array(19,$ids,true) : !in_array(19,$ids,true)));
        if ($email==='ipipd-purchase@example.invalid') {
            $r=menuHttp('GET','/console/v1/home/host?m=2404',[],$client); menuCheck('N18 unrelated DCIM group does not acquire IPIPD host',($r['status'] ?? 0)===200 && !in_array(19,array_map('intval',array_column($r['data']['list'] ?? [],'id')),true));
        }
        $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>[$productIds[0]]],$client); menuCheck('N19 customer token cannot change menu',in_array($r['status'] ?? 0,[401,403],true));
    }
    if($menuBefore){$restore=$pdo->prepare('UPDATE idcsmart_menu SET module=?,res_module=?,product_id=?,is_cross_module=?,select_field=? WHERE id=2427');$restore->execute([$menuBefore['module'],$menuBefore['res_module'],$menuBefore['product_id'],$menuBefore['is_cross_module'],$menuBefore['select_field']]);}
    menuCheck('N20 existing navigation preserved byte-for-byte',$before===$pdo->query("SELECT * FROM idcsmart_menu WHERE type='home' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
    $productAfter=$pdo->prepare('SELECT * FROM idcsmart_product WHERE id IN ('.$idList.') ORDER BY id'); $productAfter->execute($productIds);
    menuCheck('N21 original product fields and purchase state unchanged',$productBefore===$productAfter->fetchAll(PDO::FETCH_ASSOC) && $hostBefore===$pdo->query('SELECT * FROM idcsmart_host WHERE id=19')->fetch(PDO::FETCH_ASSOC) && $opBefore===$pdo->query('SELECT * FROM idcsmart_module_ipipd_operation WHERE host_id=19')->fetch(PDO::FETCH_ASSOC));
    echo 'MENU_URL http://127.0.0.1:18731/crossModule.htm?m='.$id.PHP_EOL;
    echo 'RESULT passed='.$passed.' failed=0; synthetic import fixture #'.$fixture.' retained; no upstream requests'.PHP_EOL;
} catch (Throwable $e) {
    if(isset($menuBefore)&&$menuBefore){$restore=$pdo->prepare('UPDATE idcsmart_menu SET module=?,res_module=?,product_id=?,is_cross_module=?,select_field=? WHERE id=2427');$restore->execute([$menuBefore['module'],$menuBefore['res_module'],$menuBefore['product_id'],$menuBefore['is_cross_module'],$menuBefore['select_field']]);}
    if(isset($dcimBefore)&&$dcimBefore){$restore=$pdo->prepare('UPDATE idcsmart_menu SET module=?,res_module=?,product_id=?,is_cross_module=?,select_field=? WHERE id=2429');$restore->execute([$dcimBefore['module'],$dcimBefore['res_module'],$dcimBefore['product_id'],$dcimBefore['is_cross_module'],$dcimBefore['select_field']]);}
    echo 'FAIL '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine().' '.($e instanceof RuntimeException ? $e->getMessage() : 'sanitized framework failure').PHP_EOL; exit(1);
}
