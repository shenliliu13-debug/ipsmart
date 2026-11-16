<?php
// Install this one local addon through the ORIGINAL plugin API and verify only local reads.
if (PHP_SAPI!=='cli' || getenv('IPIPD_TEST_MANAGER')!=='1') { exit(2); }
ini_set('display_errors','0'); $stage='bootstrap'; $passed=0;
function managerCheck($name,$ok) { global $stage,$passed; $stage=$name; if(!$ok) throw new RuntimeException('check'); $passed++; echo 'PASS '.$name.PHP_EOL; }
function managerHttp($method,$path,$data=[],$jwt='') {
    $allowed=['GET'=>['/gkctlrjs/v1/menu','/gkctlrjs/v1/ipipd/options','/gkctlrjs/v1/ipipd/version','/gkctlrjs/v1/ipipd/update/token','/gkctlrjs/plugin/ipipd_manager/index.htm'],
        'POST'=>['/gkctlrjs/v1/login','/gkctlrjs/v1/plugin/addon/IpipdManager','/gkctlrjs/v1/ipipd/update/token','/gkctlrjs/v1/ipipd/update/token/clear']];
    if (getenv('IPIPD_TEST_MANAGER_IMPORT')==='1') {
        $allowed['POST'][]='/gkctlrjs/v1/ipipd/server/7/preview';
        $allowed['POST'][]='/gkctlrjs/v1/ipipd/server/7/import';
    }
    if(!in_array($path,$allowed[$method]??[],true)) throw new RuntimeException('scope');
    $curl=curl_init('http://127.0.0.1:18731'.$path); $headers=['Accept: application/json'];
    if($jwt!=='') $headers[]='Authorization: Bearer '.$jwt;
    $opt=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>45,CURLOPT_CUSTOMREQUEST=>$method];
    if($method==='POST') { $headers[]='Content-Type: application/json'; $opt[CURLOPT_POSTFIELDS]=json_encode($data); }
    $opt[CURLOPT_HTTPHEADER]=$headers; curl_setopt_array($curl,$opt);
    try { $raw=curl_exec($curl); $decoded=json_decode($raw,true); return ['http'=>curl_getinfo($curl,CURLINFO_HTTP_CODE),'json'=>is_array($decoded)?$decoded:null,'text'=>is_string($decoded)?$decoded:$raw]; }
    finally { curl_close($curl); }
}
try {
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    managerCheck('fixed installed local database',DATABASE_HOSTNAME==='127.0.0.1' && (int)DATABASE_PORT===33571 && DATABASE_NAME==='ipipd_validation_20260908_185256_194914');
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $before=[]; foreach(['menu','product','host','module_ipipd_operation','module_ipipd_delivery','server'] as $table) $before[$table]=$pdo->query('SELECT * FROM idcsmart_'.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
    $navBefore=$pdo->query("SELECT * FROM idcsmart_nav WHERE plugin<>'IpipdManager' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $r=managerHttp('POST','/gkctlrjs/v1/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
    $jwt=$r['json']['data']['jwt']??''; managerCheck('native administrator login',$jwt!=='');
    if(!$pdo->query("SELECT id FROM idcsmart_plugin WHERE name='IpipdManager' AND module='addon'")->fetchColumn()) {
        $r=managerHttp('POST','/gkctlrjs/v1/plugin/addon/IpipdManager',[],$jwt); managerCheck('native addon installation',($r['json']['status']??0)===200);
    } else { managerCheck('existing addon reused without duplicate install',true); }
    managerCheck('one enabled manager addon',(int)$pdo->query("SELECT COUNT(*) FROM idcsmart_plugin WHERE name='IpipdManager' AND module='addon' AND status=1")->fetchColumn()===1);
    $r=managerHttp('GET','/gkctlrjs/v1/menu',[],$jwt);
    $find=function ($rows) use (&$find) { foreach($rows as $row) { if(($row['url']??'')==='plugin/ipipd_manager/index.htm') return $row; $child=$find($row['child']??[]); if($child) return $child; } return null; };
    $entry=$find($r['json']['data']['menu']??[]); managerCheck('native left navigation has named direct entry',($entry['name']??'')==='IPIPD 上游管理');
    $r=managerHttp('GET','/gkctlrjs/plugin/ipipd_manager/index.htm',[],$jwt);
    managerCheck('native addon view renders shared catalog without product context',$r['http']===200 && strpos($r['text'],'id="ipipd-catalog"')!==false && strpos($r['text'],'data-server-id="0"')!==false);
    managerCheck('native configuration and product links are present',strpos($r['text'],'/gkctlrjs/server.htm')!==false && strpos($r['text'],'/gkctlrjs/product.htm')!==false);
    managerCheck('module version badge is rendered beside the manager title',strpos($r['text'],'id="ipipd-module-version"')!==false);
    $r=managerHttp('GET','/gkctlrjs/v1/ipipd/version',[],$jwt);
    $currentVersion=(string)($r['json']['data']['version']??'');
    managerCheck('authenticated module version endpoint returns a semantic version',($r['json']['status']??0)===200 && preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?$/D',$currentVersion)===1);
    $r=managerHttp('GET','/gkctlrjs/v1/ipipd/update/token',[],$jwt);
    managerCheck('github token status never returns a secret or repository name',($r['json']['status']??0)===200 && !isset($r['json']['data']['token']) && !isset($r['json']['data']['repo']) && isset($r['json']['data']['configured']));
    $fakeToken='github_pat_'.str_repeat('A',64);
    $r=managerHttp('POST','/gkctlrjs/v1/ipipd/update/token',['token'=>$fakeToken],$jwt);
    managerCheck('github token can be saved from the admin page',($r['json']['status']??0)===200 && ($r['json']['data']['configured']??false)===true && ($r['json']['data']['source']??'')==='admin');
    $tokenFile='D:/ipipd-local-validation-runtime/web-test-20260908/runtime/ipipd-update/github-token.v1';
    managerCheck('saved github token is encrypted at rest',is_file($tokenFile) && strpos((string)file_get_contents($tokenFile),$fakeToken)===false);
    $r=managerHttp('POST','/gkctlrjs/v1/ipipd/update/token/clear',[],$jwt);
    clearstatcache(true,$tokenFile);
    managerCheck('saved github token can be cleared',($r['json']['status']??0)===200 && !is_file($tokenFile));
    $r=managerHttp('GET','/gkctlrjs/v1/ipipd/options',[],$jwt);
    managerCheck('manager options contain source groups and customer menus',($r['json']['status']??0)===200 && !empty($r['json']['data']['servers']) && !empty($r['json']['data']['groups']) && !empty($r['json']['data']['client_menus']));
    $options=$r['json']['data'];
    foreach($options['servers']??[] as $s) managerCheck('source options do not expose app credentials',!isset($s['username']) && !isset($s['password']) && !isset($s['secret']));
    if (getenv('IPIPD_TEST_MANAGER_IMPORT')==='1') {
        $source=$pdo->query('SELECT module,url FROM idcsmart_server WHERE id=7')->fetch(PDO::FETCH_ASSOC);
        managerCheck('import limited to configured sandbox source',$source && $source['module']==='ipipd' && $source['url']==='https://api-sandbox.ipipd.com');
        $product=$pdo->query('SELECT * FROM idcsmart_product WHERE id=7')->fetch(PDO::FETCH_ASSOC);
        managerCheck('existing product belongs to sandbox source',$product && (int)$product['rel_id']===7);
        $menus=array_values(array_filter($options['client_menus'],function($m){ return $m['name']==='IPIPD 代理'; }));
        managerCheck('unambiguous current customer menu',count($menus)===1);
        $r=managerHttp('POST','/gkctlrjs/v1/ipipd/server/7/preview',['cityCode'=>'USACALLAX','ispType'=>2,'tag'=>'NONE','businessType'=>'tiktok'],$jwt);
        managerCheck('real sandbox directory query succeeded',($r['json']['status']??0)===200 && !empty($r['json']['data']['preview_token']));
        $preview=$r['json']['data'];
        $rows=array_values(array_filter($preview['rows'],function($row){return (int)($row['existing_product_id']??0)===7;}));
        managerCheck('preview matches existing product only',count($rows)===1);
        $input=['preview_token'=>$preview['preview_token'],'product_group_id'=>(int)$product['product_group_id'],
            'client_menu_id'=>(int)$menus[0]['id'],'selected'=>[['key'=>$rows[0]['key'],'preserve'=>true]]];
        $r=managerHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt);
        $import=$r['json']['data']??[];
        managerCheck('actual import preserves existing product',($r['json']['status']??0)===200 && count($import['items']??[])===1 && (int)$import['items'][0]['product_id']===7 && $import['items'][0]['action']==='preserved');
        $r=managerHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$jwt);
        managerCheck('same import token replay is idempotent',($r['json']['status']??0)===200 && ($r['json']['data']??null)===$import);
    }
    $r=managerHttp('GET','/gkctlrjs/v1/ipipd/options'); managerCheck('anonymous catalog API denied',in_array($r['json']['status']??0,[401,403],true));
    $r=managerHttp('GET','/gkctlrjs/v1/ipipd/version'); managerCheck('anonymous module version API denied',in_array($r['json']['status']??0,[401,403],true));
    $r=managerHttp('GET','/gkctlrjs/v1/ipipd/update/token'); managerCheck('anonymous github token configuration denied',in_array($r['json']['status']??0,[401,403],true));
    foreach($before as $table=>$rows) {
        $after=$pdo->query('SELECT * FROM idcsmart_'.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
        if($table==='menu') { $ids=array_column($rows,'id'); $after=array_values(array_filter($after,function($r)use($ids){return in_array($r['id'],$ids,true);})); }
        managerCheck('original '.$table.' rows unchanged',$rows===$after);
    }
    $navAfter=$pdo->query("SELECT * FROM idcsmart_nav WHERE plugin<>'IpipdManager' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach($navBefore as &$row) { if($row['name']==='nav_plugin') unset($row['order']); } unset($row);
    foreach($navAfter as &$row) { if($row['name']==='nav_plugin') unset($row['order']); } unset($row);
    managerCheck('existing nav preserved except native installer app-order adjustment',$navBefore===$navAfter);
    managerCheck('one registered addon nav',(int)$pdo->query("SELECT COUNT(*) FROM idcsmart_nav WHERE plugin='IpipdManager' AND type='admin'")->fetchColumn()===1);
    $latest=$pdo->query('SELECT result FROM idcsmart_module_ipipd_preview ORDER BY create_time DESC LIMIT 1')->fetchColumn();
    echo json_encode(['latest_preview_consumed'=>$latest!==false && $latest!==null && $latest!=='']).PHP_EOL;
    echo 'MANAGER RESULT passed='.$passed.' failed=0; '.(getenv('IPIPD_TEST_MANAGER_IMPORT')==='1'?'sandbox directory GET and existing local product import only; no procurement':'native local plugin lifecycle, no IPIPD requests').PHP_EOL;
} catch(Throwable $e) { echo 'FAIL stage='.$stage.' class='.get_class($e).PHP_EOL; exit(1); }
