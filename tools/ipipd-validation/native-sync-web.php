<?php
// Fixed local site and existing sandbox Host 22 only. Never calls a payment/create/renew endpoint.
if(PHP_SAPI!=='cli'||getenv('IPIPD_TEST_NATIVE_SYNC')!=='1')exit(2);
ini_set('display_errors','0');$passed=0;
function nsAssert($label,$ok){global $passed;if(!$ok)throw new RuntimeException($label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function nsHttp($path,$jwt='',$login=false){
    if(!preg_match('#^/(gkctlrjs/v1/(login|host/22(/module/(button|sync))?)|gkctlrjs/plugin/ipipd_manager/index\.htm)$#D',$path))throw new RuntimeException('scope');
    $ch=curl_init('http://127.0.0.1:18731'.$path);$headers=['Accept: application/json'];
    if($jwt!=='')$headers[]='Authorization: Bearer '.$jwt;
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>35];
    if($login){if($path!=='/gkctlrjs/v1/login')throw new RuntimeException('scope');$headers[]='Content-Type: application/json';$opts[CURLOPT_POST]=true;
        $opts[CURLOPT_POSTFIELDS]=json_encode(['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);}
    $opts[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($ch,$opts);
    try{$raw=curl_exec($ch);if(!is_string($raw))throw new RuntimeException('HTTP connection failed');return ['json'=>json_decode($raw,true),'body'=>$raw];}finally{curl_close($ch);}
}
try{
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    nsAssert('NSW01 fixed local database',DATABASE_HOSTNAME==='127.0.0.1'&&(int)DATABASE_PORT===33571&&DATABASE_NAME==='ipipd_validation_20260908_185256_194914');
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $source=$pdo->query('SELECT s.module,s.url FROM idcsmart_host h JOIN idcsmart_server s ON s.id=h.server_id WHERE h.id=22')->fetch(PDO::FETCH_ASSOC);
    nsAssert('NSW02 existing host restricted to sandbox',$source['module']==='ipipd'&&$source['url']==='https://api-sandbox.ipipd.com');
    $hashes=function()use($pdo){$out=[];foreach(['order','order_item','transaction','client','product','module_ipipd_operation','module_ipipd_delivery','module_ipipd_renewal'] as $t){
        $out[$t]=hash('sha256',json_encode($pdo->query('SELECT * FROM idcsmart_'.$t.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC)));}return $out;};
    $before=$hashes();$hBefore=$pdo->query('SELECT name,status,due_time FROM idcsmart_host WHERE id=22')->fetch(PDO::FETCH_ASSOC);
    $r=nsHttp('/gkctlrjs/v1/host/22/module/sync');nsAssert('NSW03 anonymous native sync denied',in_array($r['json']['status']??0,[401,403],true));
    $r=nsHttp('/gkctlrjs/v1/login','',true);$jwt=$r['json']['data']['jwt']??'';nsAssert('NSW04 native admin login',$jwt!=='');
    $r=nsHttp('/gkctlrjs/v1/host/22/module/button',$jwt);
    nsAssert('NSW05 core automatically includes native sync button',in_array('sync',array_column($r['json']['data']['button']??[],'func'),true));
    $r=nsHttp('/gkctlrjs/plugin/ipipd_manager/index.htm',$jwt);
    nsAssert('NSW06 manager removes independent recovery form',strpos($r['body'],'id="ipipd-recovery"')===false&&strpos($r['body'],'ipipd-expiry')!==false);
    for($i=0;$i<2;$i++){
        $r=nsHttp('/gkctlrjs/v1/host/22/module/sync',$jwt);
        echo 'Native sync status='.(int)($r['json']['status']??0).' message='.($r['json']['msg']??'No valid JSON').PHP_EOL;
        nsAssert('NSW07 real sandbox native sync attempt '.($i+1),($r['json']['status']??0)===200);
        nsAssert('NSW08 native response excludes credentials/status/expiry writes',!isset($r['json']['data']['status'])&&!isset($r['json']['data']['due_time'])&&strpos($r['body'],'credentials')===false&&strpos($r['body'],'password')===false);
    }
    nsAssert('NSW09 financial and module business tables unchanged',$before===$hashes());
    nsAssert('NSW10 host custom identity/status/expiry preserved',$hBefore===$pdo->query('SELECT name,status,due_time FROM idcsmart_host WHERE id=22')->fetch(PDO::FETCH_ASSOC));
    $ip=$pdo->query('SELECT ip FROM idcsmart_module_ipipd_delivery WHERE host_id=22')->fetchColumn();
    $native=$pdo->query('SELECT dedicate_ip FROM idcsmart_host_ip WHERE host_id=22')->fetchColumn();
    nsAssert('NSW11 native IP table matches delivered upstream instance',$native===$ip);
    $addition=$pdo->query('SELECT username,password,port FROM idcsmart_host_addition WHERE host_id=22')->fetch(PDO::FETCH_ASSOC);
    $port=$pdo->query('SELECT port FROM idcsmart_module_ipipd_delivery WHERE host_id=22')->fetchColumn();
    nsAssert('NSW12 native account and port tables match delivered instance',
        is_array($addition) && $addition['username']!=='' && $addition['password']!=='' && (int)$addition['port']===(int)$port);
    echo 'NATIVE SYNC WEB RESULT passed='.$passed.' failed=0; real sandbox query, no procurement or renewal'.PHP_EOL;
}catch(Throwable $e){echo 'FAIL '.($e instanceof PDOException?'database check':$e->getMessage()).PHP_EOL;exit(1);}
