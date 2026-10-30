<?php
// One authorized sandbox credential rotation. No order, payment, renewal or production access.
if (PHP_SAPI!=='cli' || getenv('IPIPD_SANDBOX_CREDENTIAL_RESET_TEST')!=='1') { exit(2); }
ini_set('display_errors','0');
$site='D:/ipipd-local-validation-runtime/web-test-20260908';
$hostId=24; $stage='bootstrap'; $checks=[];
function resetCheck($label,$ok) { global $stage,$checks; $stage=$label; if (!$ok) { throw new RuntimeException('Check failed'); } $checks[]=$label; }
function resetHttp($method,$path,$data=[],$jwt='')
{
    global $stage; $stage=$method.' '.$path;
    $allowed=['POST'=>'#^/console/v1/(login|ipipd/host/24/credentials(?:/reset)?)$#D',
        'GET'=>'#^/console/v1/ipipd/host/24/delivery$#D'];
    if (!isset($allowed[$method]) || !preg_match($allowed[$method],$path)) { throw new RuntimeException('Out of scope'); }
    $ch=curl_init('http://127.0.0.1:18731'.$path); $headers=['Accept: application/json'];
    if ($jwt!=='') { $headers[]='Authorization: Bearer '.$jwt; }
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>45,CURLOPT_CUSTOMREQUEST=>$method];
    if ($method!=='GET') { $headers[]='Content-Type: application/json'; $options[CURLOPT_POSTFIELDS]=json_encode($data); }
    $options[CURLOPT_HTTPHEADER]=$headers; curl_setopt_array($ch,$options);
    try {
        $raw=curl_exec($ch);
        if ($raw===false) { throw new RuntimeException('Local HTTP failed; inspect durable records before retry'); }
        $size=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
        return ['http'=>curl_getinfo($ch,CURLINFO_HTTP_CODE),'headers'=>substr($raw,0,$size),
            'json'=>json_decode(substr($raw,$size),true)];
    } finally { curl_close($ch); }
}
function resetLogin($email)
{
    $encoded=openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172');
    $response=resetHttp('POST','/console/v1/login',['type'=>'password','account'=>$email,'password'=>$encoded,'remember_password'=>0]);
    resetCheck('native customer login',($response['json']['status']??0)===200 && !empty($response['json']['data']['jwt']));
    return $response['json']['data']['jwt'];
}
try {
    require $site.'/config.php';
    resetCheck('exact isolated sandbox database',DATABASE_HOSTNAME==='127.0.0.1' && (int)DATABASE_PORT===33571 &&
        DATABASE_NAME==='ipipd_validation_20260908_185256_194914' && !APP_DEBUG);
    define('IDCSMART_ROOT',$site.'/'); define('WEB_ROOT',$site.'/public/'); define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['HTTP_HOST']='127.0.0.1:18731'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php'; $app=new \think\App($site.'/'); $app->debug(false); $app->initialize();
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',
        DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $row=$pdo->query('SELECT h.client_id,h.status,o.state,d.server_id,d.proxy_id,d.expires_at,d.credentials,
        s.url,s.username,s.password AS app_secret FROM idcsmart_host h
        JOIN idcsmart_module_ipipd_operation o ON o.host_id=h.id
        JOIN idcsmart_module_ipipd_delivery d ON d.host_id=h.id
        JOIN idcsmart_server s ON s.id=d.server_id WHERE h.id=24')->fetch(PDO::FETCH_ASSOC);
    resetCheck('host 24 is the fixed delivered sandbox fixture',$row && (int)$row['client_id']===2 && $row['status']==='Active' &&
        $row['state']==='delivered' && (int)$row['server_id']===7 && $row['url']==='https://api-sandbox.ipipd.com' &&
        (int)$row['expires_at']>time() && strpos($row['credentials'],'g1.')===0);

    $other=resetLogin('ipipd-other@example.invalid');
    $denied=resetHttp('POST','/console/v1/ipipd/host/24/credentials/reset',[],$other);
    resetCheck('different customer cannot reset host 24',($denied['json']['status']??0)===403 || $denied['http']===403);

    $jwt=resetLogin('ipipd-local@example.invalid');
    $status=resetHttp('GET','/console/v1/ipipd/host/24/delivery',[],$jwt);
    resetCheck('owner status enables explicit reset only under the reset gate',($status['json']['status']??0)===200 &&
        ($status['json']['data']['credentials_reset_available']??false)===true &&
        !isset($status['json']['data']['credentials']));
    $before=resetHttp('POST','/console/v1/ipipd/host/24/credentials',[],$jwt);
    $old=$before['json']['data']['credentials']??null;
    $auditBefore=(int)$pdo->query("SELECT COUNT(*) FROM idcsmart_module_ipipd_recovery
        WHERE host_id=24 AND previous_code='CREDENTIAL_RESET'")->fetchColumn();
    resetCheck('owner can read the old credentials before reset',is_array($old) && isset($old['username'],$old['password']) &&
        stripos($before['headers'],'no-store')!==false);

    $response=resetHttp('POST','/console/v1/ipipd/host/24/credentials/reset',[],$jwt);
    resetCheck('single reset request succeeds with no-store response',($response['json']['status']??0)===200 &&
        ($response['json']['data']['reset']??false)===true && stripos($response['headers'],'no-store')!==false &&
        !isset($response['json']['data']['credentials']));
    $after=resetHttp('POST','/console/v1/ipipd/host/24/credentials',[],$jwt);
    $new=$after['json']['data']['credentials']??null;
    resetCheck('new local credentials are available and differ from the old values',is_array($new) &&
        isset($new['username'],$new['password']) && $new['password']!==$old['password'] &&
        $new['username']!==$old['username']);

    $cipher=$pdo->query('SELECT credentials FROM idcsmart_module_ipipd_delivery WHERE host_id=24')->fetchColumn();
    resetCheck('local delivery ciphertext was replaced and contains no plaintext password',is_string($cipher) &&
        strpos($cipher,'g1.')===0 && strpos($cipher,$new['password'])===false && $cipher!==$row['credentials']);
    resetCheck('reset created no duplicate delivery or operation rows',(int)$pdo->query(
        'SELECT COUNT(*) FROM idcsmart_module_ipipd_delivery WHERE host_id=24')->fetchColumn()===1 &&
        (int)$pdo->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_operation WHERE host_id=24')->fetchColumn()===1);
    $auditAfter=(int)$pdo->query("SELECT COUNT(*) FROM idcsmart_module_ipipd_recovery
        WHERE host_id=24 AND previous_code='CREDENTIAL_RESET' AND outcome='delivered'")->fetchColumn();
    resetCheck('reset audit and customer-visible reset time were recorded',$auditAfter===$auditBefore+1);
    $statusAfter=resetHttp('GET','/console/v1/ipipd/host/24/delivery',[],$jwt);
    resetCheck('status exposes the latest reset time without credentials',($statusAfter['json']['status']??0)===200 &&
        !empty($statusAfter['json']['data']['credentials_reset_at']) && !isset($statusAfter['json']['data']['credentials']));

    $api=new \server\ipipd\lib\CredentialResetApi($row['url'],$row['username'],aes_password_decode($row['app_secret']));
    $upstream=$api->currentCredentials($row['proxy_id']);
    resetCheck('upstream instance now returns the same encrypted local credentials',
        hash_equals($new['username'],$upstream['username']) && hash_equals($new['password'],$upstream['password']));

    echo 'LIVE RESET RESULT passed='.count($checks).' failed=0; host=24; one sandbox reset; credentials redacted.'."\n";
    foreach ($checks as $check) { echo 'PASS '.$check."\n"; }
} catch (Throwable $e) {
    fwrite(STDERR,'LIVE RESET FAILED at '.$stage."; credentials redacted.\n");
    exit(1);
}
