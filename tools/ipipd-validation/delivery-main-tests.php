<?php
// Current 18731 customer site only. No upstream requests, no purchase/payment/renew routes.
if (PHP_SAPI!=='cli') { exit(2); }
ini_set('display_errors','0');
$passed=0;
function mainCheck($label,$ok) { global $passed; if (!$ok) { throw new RuntimeException($label); } $passed++; echo 'PASS '.$label.PHP_EOL; }
function mainHttp($method,$path,$jwt='',$data=[]) {
    $allowed=$method==='GET' ? '#^/console/v1/(menu|home/host\?m=[1-9][0-9]*|host/19|host/19/view|ipipd/host/19/delivery)$#D' : '#^/console/v1/(login|ipipd/host/19/credentials)$#D';
    if (!preg_match($allowed,$path)) { throw new RuntimeException('Not a permitted local read'); }
    $ch=curl_init('http://127.0.0.1:18731'.$path); $headers=['Accept: application/json'];
    if ($jwt!=='') { $headers[]='Authorization: Bearer '.$jwt; }
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>20,CURLOPT_CUSTOMREQUEST=>$method];
    if ($method==='POST') { $headers[]='Content-Type: application/json'; $options[CURLOPT_POSTFIELDS]=json_encode($data); }
    $options[CURLOPT_HTTPHEADER]=$headers; curl_setopt_array($ch,$options);
    try {
        $raw=curl_exec($ch); if ($raw===false) { throw new RuntimeException('Local HTTP unavailable'); }
        $size=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
        return ['http'=>curl_getinfo($ch,CURLINFO_HTTP_CODE),'headers'=>substr($raw,0,$size),'body'=>json_decode(substr($raw,$size),true)];
    } finally { curl_close($ch); }
}
try {
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    mainCheck('fixed local database',DATABASE_HOSTNAME==='127.0.0.1' && (int)DATABASE_PORT===33571 && DATABASE_NAME==='ipipd_validation_20260908_185256_194914');
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME,DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $before=$pdo->query('SELECT * FROM idcsmart_module_ipipd_operation WHERE host_id=19')->fetch(PDO::FETCH_ASSOC);
    $r=mainHttp('GET','/console/v1/ipipd/host/19/delivery'); mainCheck('anonymous delivery denied',in_array($r['body']['status']??0,[401,403],true));
    $r=mainHttp('POST','/console/v1/ipipd/host/19/credentials'); mainCheck('anonymous credentials denied',in_array($r['body']['status']??0,[401,403],true));
    foreach (['ipipd-purchase@example.invalid','ipipd-other@example.invalid'] as $email) {
        $r=mainHttp('POST','/console/v1/login','',['type'=>'password','account'=>$email,'password'=>openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172'),'remember_password'=>0]);
        $jwt=$r['body']['data']['jwt']??''; mainCheck('native customer login '.($email==='ipipd-purchase@example.invalid'?'owner':'other'),$jwt!=='');
        $owner=$email==='ipipd-purchase@example.invalid';
        $r=mainHttp('GET','/console/v1/menu',$jwt);
        $find=function ($rows) use (&$find) { foreach($rows as $row) { if (($row['name']??'')==='IPIPD 代理') { return $row; } $child=$find($row['child']??[]); if($child) return $child; } return null; };
        $menu=$find($r['body']['data']['menu']??[]);
        mainCheck('native customer navigation exists',isset($menu['id']) && ($menu['url']??'')==='crossModule.htm?m='.$menu['id']);
        $r=mainHttp('GET','/console/v1/home/host?m='.(int)$menu['id'],$jwt);
        $host=null; foreach($r['body']['data']['list']??[] as $row) { if((int)$row['id']===19) $host=$row; }
        mainCheck('menu list uses Active state and owner filter',($r['body']['status']??0)===200 && ($owner ? ($host['status']??'')==='Active' : $host===null));
        $r=mainHttp('GET','/console/v1/ipipd/host/19/delivery',$jwt); $d=$r['body']['data']??[];
        mainCheck('delivery read authorization without plaintext credentials',$owner ? ($d['state']??'')==='delivered' && ($d['credentials_available']??false)===true && isset($d['ip'],$d['port'],$d['notice']) && !isset($d['credentials']) : ($r['body']['status']??0)===403);
        $r=mainHttp('POST','/console/v1/ipipd/host/19/credentials',$jwt); $d=$r['body']['data']??[];
        mainCheck('explicit reveal authorization and no-store header',stripos($r['headers'],'no-store')!==false && ($owner ? !empty($d['credentials']['username']) && !empty($d['credentials']['password']) : ($r['body']['status']??0)===403 && !isset($d['credentials'])));
        unset($d,$r);
        if ($owner) {
            $r=mainHttp('GET','/console/v1/host/19',$jwt); mainCheck('native product detail Active',($r['body']['data']['host']['status']??'')==='Active');
            $r=mainHttp('GET','/console/v1/host/19/view',$jwt); mainCheck('native module renders delivery template',strpos(json_encode($r['body']['data']??[]),'ipipd-delivery')!==false);
        }
    }
    $after=$pdo->query('SELECT * FROM idcsmart_module_ipipd_operation WHERE host_id=19')->fetch(PDO::FETCH_ASSOC);
    mainCheck('viewing does not change procurement task',$before===$after && (int)$after['attempts']===1 && $after['state']==='delivered');
    mainCheck('exactly one encrypted delivery',(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_delivery WHERE host_id=19')->fetchColumn()===1 && strpos($pdo->query('SELECT credentials FROM idcsmart_module_ipipd_delivery WHERE host_id=19')->fetchColumn(),'g1.')===0);
    echo 'MAIN DELIVERY RESULT passed='.$passed.' failed=0; no upstream requests, no secrets printed'.PHP_EOL;
} catch (Throwable $e) { echo 'FAIL local delivery check: '.($e instanceof RuntimeException ? $e->getMessage() : get_class($e)).PHP_EOL; exit(1); }
