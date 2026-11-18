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
    $before=$pdo->query("SELECT * FROM idcsmart_menu WHERE type='home' AND name<>'IPIPD 代理' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $hostBefore=$pdo->query('SELECT * FROM idcsmart_host WHERE id=19')->fetch(PDO::FETCH_ASSOC);
    $opBefore=$pdo->query('SELECT * FROM idcsmart_module_ipipd_operation WHERE host_id=19')->fetch(PDO::FETCH_ASSOC);
    $productBefore=$pdo->query('SELECT * FROM idcsmart_product WHERE id IN (7,8) ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $r=menuHttp('POST','/gkctlrjs/v1/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
    $jwt=$r['data']['jwt'] ?? ''; menuCheck('N01 native admin login',(bool)$jwt);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/client_menu',['name'=>'IPIPD 代理'],$jwt); $id=(int)($r['data']['id'] ?? 0); menuCheck('N02 dedicated native cross-module menu created/reused',$id>0);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/client_menu',['name'=>'IPIPD 代理'],$jwt); menuCheck('N03 repeat creation keeps same menu ID',($r['data']['id'] ?? 0)===$id && $r['data']['created']===false);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>[7,8]],$jwt); menuCheck('N04 existing real products linked without repurchase',($r['status'] ?? 0)===200);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>2404,'product_ids'=>[7]],$jwt); menuCheck('N05 ordinary DCIM menu rejected',($r['status'] ?? 0)===400);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>[4]],$jwt); menuCheck('N06 unrelated product rejected',($r['status'] ?? 0)===400);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>[7]]); menuCheck('N07 anonymous binding denied',in_array($r['status'] ?? 0,[401,403],true));
    $maps=$pdo->query('SELECT * FROM idcsmart_module_ipipd_product WHERE product_id IN (7,8)')->fetchAll(PDO::FETCH_ASSOC); $rows=[]; $selected=[];
    foreach ($maps as $m) { $rows[]=['key'=>$m['resource_key'],'resource'=>json_decode($m['resource'],true),'available_count'=>999,'upstream_price'=>'35.00','currency'=>'CNY']; $selected[]=['key'=>$m['resource_key'],'preserve'=>true]; }
    $token=menuPreview(7,$rows); $input=['preview_token'=>$token,'product_group_id'=>2,'selected'=>$selected,'client_menu_id'=>$id];
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt); menuCheck('N08 import binds menu and preserves existing products',($r['status'] ?? 0)===200 && count($r['data']['items'])===2 && $r['data']['client_menu']['menu_id']===$id);
    $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt); menuCheck('N09 identical import replay safe',($r['status'] ?? 0)===200);
    $input['client_menu_id']=2404; $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt); menuCheck('N10 consumed preview cannot switch menu',($r['status'] ?? 0)===400);
    unset($input['client_menu_id']); $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt); menuCheck('N11 import requires explicit customer menu',($r['status'] ?? 0)===400);
    require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/CatalogRules.php';
    require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/CatalogDirectory.php';
    $fixtureServerId=10;
    $fixtureServer=$pdo->query('SELECT id FROM idcsmart_server WHERE id='.$fixtureServerId." AND module='ipipd' AND status=1 AND upstream_use=0")->fetchColumn();
    menuCheck('N11A enabled isolated import fixture server available',(int)$fixtureServer===$fixtureServerId);
    $synthetic=\server\ipipd\lib\CatalogRules::rows($fixtureServerId,['cityCode'=>'LOCAL-MENU-TEST','ispType'=>1,'tag'=>'LOCAL'],[['countryCode'=>'US','cityCode'=>'LOCAL-MENU-TEST','businessType'=>'LOCAL','availableCount'=>1]]);
    $synthetic[0]['upstream_price']='35.00'; $synthetic[0]['currency']='CNY';
    $rejectedCity='LOCAL-ROLLBACK-'.bin2hex(random_bytes(6));
    $rejectedRows=\server\ipipd\lib\CatalogRules::rows(6,['cityCode'=>$rejectedCity,'ispType'=>1,'tag'=>'LOCAL'],[['countryCode'=>'US','cityCode'=>$rejectedCity,'businessType'=>'LOCAL','availableCount'=>1]]);
    $rejectedRows[0]['upstream_price']='35.00'; $rejectedRows[0]['currency']='CNY';
    $input=['preview_token'=>menuPreview($fixtureServerId,$rejectedRows),'product_group_id'=>2,'client_menu_id'=>2404,'selected'=>[['key'=>$rejectedRows[0]['key'],'name'=>'IPIPD LOCAL NAVIGATION TEST - NOT FOR SALE']]];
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
        $r=menuHttp('POST','/gkctlrjs/v1/ipipd/server/7/client_menu',['client_menu_id'=>$id,'product_ids'=>[7]],$client); menuCheck('N19 customer token cannot change menu',in_array($r['status'] ?? 0,[401,403],true));
    }
    menuCheck('N20 existing navigation preserved byte-for-byte',$before===$pdo->query("SELECT * FROM idcsmart_menu WHERE type='home' AND name<>'IPIPD 代理' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
    menuCheck('N21 original product fields and purchase state unchanged',$productBefore===$pdo->query('SELECT * FROM idcsmart_product WHERE id IN (7,8) ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) && $hostBefore===$pdo->query('SELECT * FROM idcsmart_host WHERE id=19')->fetch(PDO::FETCH_ASSOC) && $opBefore===$pdo->query('SELECT * FROM idcsmart_module_ipipd_operation WHERE host_id=19')->fetch(PDO::FETCH_ASSOC));
    echo 'MENU_URL http://127.0.0.1:18731/crossModule.htm?m='.$id.PHP_EOL;
    echo 'RESULT passed='.$passed.' failed=0; synthetic import fixture #'.$fixture.' retained; no upstream requests'.PHP_EOL;
} catch (Throwable $e) { echo 'FAIL '.get_class($e).' '.($e instanceof RuntimeException ? $e->getMessage() : 'sanitized framework failure').PHP_EOL; exit(1); }
