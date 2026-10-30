<?php
// One authorized, durable sandbox purchase only. No production origin, renewals or global cron.
if (PHP_SAPI!=='cli' || getenv('IPIPD_SANDBOX_PURCHASE_TEST')!=='1') { exit(2); }
ini_set('display_errors','0');
$stage='bootstrap'; $report=['scope'=>'one instance, 30 days, sandbox balance only','checks'=>[]];
function liveCheck($label,$ok) { global $stage,$report; $stage=$label; if (!$ok) { throw new RuntimeException('Check failed'); } $report['checks'][]=$label; }
function liveHttp($method,$path,$data=[],$jwt='') {
    global $stage; $stage=$method.' '.$path;
    $allowed=['POST'=>'#^/(gkctlrjs/v1/(login|client)|console/v1/(login|cart|cart/settle|pay|ipipd/host/[1-9][0-9]*/credentials))$#D',
        'GET'=>'#^/console/v1/ipipd/host/[1-9][0-9]*/delivery$#D','DELETE'=>'#^/console/v1/cart$#D'];
    if (!isset($allowed[$method]) || !preg_match($allowed[$method],$path)) { throw new RuntimeException('Out of scope'); }
    $ch=curl_init('http://127.0.0.1:18733'.$path); $headers=['Accept: application/json'];
    if ($jwt!=='') { $headers[]='Authorization: Bearer '.$jwt; }
    $opt=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>45,CURLOPT_CUSTOMREQUEST=>$method];
    if ($method!=='GET') { $headers[]='Content-Type: application/json'; $opt[CURLOPT_POSTFIELDS]=json_encode($data); }
    $opt[CURLOPT_HTTPHEADER]=$headers; curl_setopt_array($ch,$opt);
    try { $raw=curl_exec($ch); if ($raw===false) { throw new RuntimeException('HTTP failed; inspect durable records before retry'); }
        $size=curl_getinfo($ch,CURLINFO_HEADER_SIZE); return ['http'=>curl_getinfo($ch,CURLINFO_HTTP_CODE),'headers'=>substr($raw,0,$size),'json'=>json_decode(substr($raw,$size),true)];
    } finally { curl_close($ch); }
}
function liveLogin($email) {
    $encoded=openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172');
    $r=liveHttp('POST','/console/v1/login',['type'=>'password','account'=>$email,'password'=>$encoded,'remember_password'=>0]);
    liveCheck('native customer login',($r['json']['status']??0)===200 && !empty($r['json']['data']['jwt'])); return $r['json']['data']['jwt'];
}
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908'; require $site.'/config.php';
    liveCheck('exact installed local site',DATABASE_HOSTNAME==='127.0.0.1' && (int)DATABASE_PORT===33571 && DATABASE_NAME==='ipipd_validation_20260908_185256_194914' && !APP_DEBUG);
    define('IDCSMART_ROOT',$site.'/'); define('WEB_ROOT',$site.'/public/'); define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['HTTP_HOST']='127.0.0.1:18733'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php'; $app=new \think\App($site.'/'); $app->debug(false); $app->initialize();
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $server=$pdo->query('SELECT * FROM idcsmart_server WHERE id=7')->fetch(PDO::FETCH_ASSOC);
    liveCheck('fixed sandbox source only',$server && $server['module']==='ipipd' && $server['url']==='https://api-sandbox.ipipd.com' && $server['name']==='IPIPD SANDBOX READONLY VALIDATION' && (int)$server['status']===1);
    $product=$pdo->query('SELECT * FROM idcsmart_product WHERE id=7')->fetch(PDO::FETCH_ASSOC);
    liveCheck('fixed sandbox product only',$product && $product['type']==='server' && (int)$product['rel_id']===7 && (int)$product['auto_setup']===0);
    $mode=$argv[1]??'Inspect';
    if ($mode==='Prepare') {
        // Real account/inventory check before accepting even the fixture's local balance payment.
        $mapping=$pdo->query('SELECT resource FROM idcsmart_module_ipipd_product WHERE product_id=7')->fetchColumn();
        $api=new \server\ipipd\lib\PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),false);
        $api->preflight(['currency'=>configuration('currency_code'),'resource'=>json_decode($mapping,true)]);
        liveCheck('real sandbox account currency and inventory preflight',true);
        $r=liveHttp('POST','/gkctlrjs/v1/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
        liveCheck('native admin login',($r['json']['status']??0)===200); $adminJwt=$r['json']['data']['jwt'];
        $customer=(int)$pdo->query("SELECT id FROM idcsmart_client WHERE email='ipipd-purchase@example.invalid'")->fetchColumn();
        if (!$customer) {
            $r=liveHttp('POST','/gkctlrjs/v1/client',['username'=>'IPIPD Purchase Test','email'=>'ipipd-purchase@example.invalid','password'=>'LocalClient-Test-2026!','repassword'=>'LocalClient-Test-2026!'],$adminJwt);
            liveCheck('isolated purchase customer created',($r['json']['status']??0)===200); $customer=(int)$r['json']['data']['id'];
        }
        $jwt=liveLogin('ipipd-purchase@example.invalid');
        $hosts=$pdo->query('SELECT id,order_id FROM idcsmart_host WHERE client_id='.$customer)->fetchAll(PDO::FETCH_ASSOC);
        liveCheck('at most one durable test host exists',count($hosts)<=1);
        if (!$hosts) {
            liveCheck('fresh fixture has no other order',(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_order WHERE client_id='.$customer)->fetchColumn()===0);
            $pdo->exec("UPDATE idcsmart_client SET credit='20.00',notice_open=0,receive_sms=0,receive_email=0 WHERE id=".$customer);
            try {
                $pdo->exec('UPDATE idcsmart_product SET hidden=0,qty=1 WHERE id=7');
                $r=liveHttp('DELETE','/console/v1/cart',[],$jwt); liveCheck('fresh fixture cart cleared',($r['json']['status']??0)===200);
                $r=liveHttp('POST','/console/v1/cart',['product_id'=>7,'qty'=>1,'config_options'=>['days'=>30]],$jwt); liveCheck('real cart add 1 instance 30 days',($r['json']['status']??0)===200);
                $r=liveHttp('POST','/console/v1/cart/settle',['positions'=>[0]],$jwt); liveCheck('native settlement at test retail 20 CNY',($r['json']['status']??0)===200 && ($r['json']['data']['amount']??'')==='20.00');
                $host=(int)$r['json']['data']['host_ids'][0]; $order=(int)$r['json']['data']['order_id'];
            } finally { $pdo->exec('UPDATE idcsmart_product SET hidden=1,qty=0 WHERE id=7'); }
        } else { $host=(int)$hosts[0]['id']; $order=(int)$hosts[0]['order_id']; }
        $snapshot=$pdo->query('SELECT payload FROM idcsmart_module_ipipd_snapshot WHERE host_id='.$host)->fetchColumn();
        liveCheck('durable 30-day pre-payment snapshot',(json_decode($snapshot,true)['days']??0)===30);
        if ($pdo->query('SELECT status FROM idcsmart_order WHERE id='.$order)->fetchColumn()==='Unpaid') {
            $r=liveHttp('POST','/console/v1/pay',['id'=>$order,'gateway'=>'credit'],$jwt);
            liveCheck('native credit payment succeeds',($r['json']['status']??0)===200 && ($r['json']['code']??'')==='Paid');
        }
        liveCheck('test balance actually deducted',$pdo->query('SELECT credit FROM idcsmart_client WHERE id='.$customer)->fetchColumn()==='0.00');
    }
    $diagnoseHost=(int)(getenv('IPIPD_DIAGNOSE_HOST_ID') ?: 0);
    $row=$diagnoseHost>0
        ? $pdo->query('SELECT id,order_id,status,product_id FROM idcsmart_host WHERE id='.$diagnoseHost)->fetchAll(PDO::FETCH_ASSOC)
        : $pdo->query("SELECT h.id,h.order_id,h.status,h.product_id FROM idcsmart_host h JOIN idcsmart_client c ON c.id=h.client_id WHERE c.email='ipipd-purchase@example.invalid'")->fetchAll(PDO::FETCH_ASSOC);
    liveCheck('one targeted durable host',count($row)===1 && (int)$row[0]['product_id']===7); $host=(int)$row[0]['id']; $order=(int)$row[0]['order_id'];
    $report['host_id']=$host; $report['order_id']=$order;
    $op=$pdo->query('SELECT * FROM idcsmart_module_ipipd_operation WHERE host_id='.$host)->fetch(PDO::FETCH_ASSOC);
    liveCheck('payment hook created durable procurement operation',(bool)$op);
    $report['upstream_order_no']=$op['upstream_no'];
    if ($mode==='Recover') {
        liveCheck('fixed existing order recovery only',$host===19 && $order===19 && $op['upstream_no']==='SO2026090909530000005' && (int)$op['attempts']===1 && getenv('IPIPD_PURCHASE_WRITES_ENABLED')!=='1');
        \server\ipipd\logic\PurchaseSchema::install();
        $transport=function ($url,$headers,$body) {
            if (!in_array($url,['https://api-sandbox.ipipd.com/openapi/v2/static/orders','https://api-sandbox.ipipd.com/openapi/v2/static/instances'],true)) { throw new RuntimeException('Recovery is existing order search only'); }
            return \server\ipipd\lib\PurchaseApi::curlPost($url,$headers,$body);
        };
        $api=new \server\ipipd\lib\PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),false,$transport);
        $service=new \server\ipipd\logic\PurchaseService(function ($id) use ($api) { if ($id!==7) { throw new RuntimeException('Wrong source'); } return $api; },new \server\ipipd\lib\CredentialVault(getenv('IPIPD_CREDENTIAL_KEY')));
        $state=$service->recoverExisting($host,'local-cli:user-authorized','User authorized sandbox testing and completion of existing order on 2026-09-10; missing autoRenew remains unknown; no production exception.',true);
        liveCheck('existing sandbox order delivered without create',$state==='delivered');
    }
    if ($mode==='Diagnose') {
        $stage='read-only diagnosis of existing upstream order';
        $transport=function ($url,$headers,$body) use (&$report) {
            if (!in_array($url,['https://api-sandbox.ipipd.com/openapi/v2/static/orders','https://api-sandbox.ipipd.com/openapi/v2/static/instances'],true)) { throw new RuntimeException('Diagnosis is search only'); }
            $reply=\server\ipipd\lib\PurchaseApi::curlPost($url,$headers,$body); $j=json_decode($reply['body'],true);
            $d=$j['data']??[]; $safe=['path'=>parse_url($url,PHP_URL_PATH),'http'=>$reply['status'],'success'=>$j['success']??null,'data_keys'=>is_array($d)?array_keys($d):gettype($d)];
            foreach (['current','size','total'] as $key) { $safe[$key]=$d[$key]??null; }
            foreach ($d['records']??[] as $record) {
                $s=['field_types'=>array_map('gettype',$record)];
                foreach (['type','status','quantity','days','currency','autoRenew','countryCode','cityCode','ispType','activatedAt','expiresAt'] as $key) { if (array_key_exists($key,$record)) { $s[$key]=$record[$key]; } }
                $s['instance_count']=isset($record['instances'])?count($record['instances']):null;
                foreach ($record['instances']??[] as $embedded) {
                    $es=['field_types'=>array_map('gettype',$embedded)];
                    foreach (['status','autoRenew','countryCode','cityCode','ispType','activatedAt','expiresAt'] as $key) { if (array_key_exists($key,$embedded)) { $es[$key]=$embedded[$key]; } }
                    $s['embedded_instances'][]=$es;
                }
                $safe['records'][]=$s;
            }
            $report['diagnostic'][]=$safe; return $reply;
        };
        $api=new \server\ipipd\lib\PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),false,$transport);
        $s=json_decode($pdo->query('SELECT payload FROM idcsmart_module_ipipd_snapshot WHERE host_id='.$host)->fetchColumn(),true);
        try {
            $looked=$api->lookup($s,$op['external_no'],$op['upstream_no']); $report['lookup_parser_passed']=true;
            if ($looked && $looked['instance']) {
                $method=new ReflectionMethod(\server\ipipd\logic\PurchaseService::class,'validateDelivery'); $method->setAccessible(true);
                $snapshotRow=$pdo->query('SELECT * FROM idcsmart_module_ipipd_snapshot WHERE host_id='.$host)->fetch(PDO::FETCH_ASSOC); $snapshotRow['data']=$s;
                try { $method->invoke(\server\ipipd\logic\PurchaseRuntime::service(),$snapshotRow,$looked['order'],$looked['instance']); $report['delivery_validation']='passed_without_committing'; }
                catch (Throwable $e) {
                    $report['delivery_validation']=$e->getMessage()==='unverified_auto_renew'?'AUTORENEW_UNVERIFIED':'OTHER_VALIDATION_CONFLICT';
                    // Module validation messages are fixed constants and contain no upstream payload.
                    $report['delivery_validation_detail']=$e->getMessage();
                }
            }
        }
        catch (Throwable $e) { $report['lookup_parser_passed']=false; }
    }
    if ($mode==='VerifyHeld') {
        $jwt=liveLogin('ipipd-purchase@example.invalid');
        $r=liveHttp('GET','/console/v1/ipipd/host/'.$host.'/delivery',[],$jwt);
        liveCheck('held owner sees manual review without credentials',($r['json']['status']??0)===200 && ($r['json']['data']['state']??'')==='manual_review' && ($r['json']['data']['credentials_available']??true)===false && !isset($r['json']['data']['credentials']));
        $r=liveHttp('POST','/console/v1/ipipd/host/'.$host.'/credentials',[],$jwt);
        liveCheck('held explicit reveal does not leak credentials',!isset($r['json']['data']['credentials']) && stripos($r['headers'],'no-store')!==false);
        $other=liveLogin('ipipd-other@example.invalid');
        $r=liveHttp('POST','/console/v1/ipipd/host/'.$host.'/credentials',[],$other); liveCheck('other customer denied held credentials',($r['json']['status']??0)===403);
        $r=liveHttp('POST','/console/v1/pay',['id'=>$order,'gateway'=>'credit'],$jwt); liveCheck('repeat payment of paid order rejected',($r['json']['status']??0)===400);
        \server\ipipd\logic\PurchaseRuntime::paid($order); \server\ipipd\logic\PurchaseRuntime::service()->step($host);
        liveCheck('held replay never creates delivery',(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_delivery WHERE host_id='.$host)->fetchColumn()===0);
        $report['delivery_completed']=false;
    }
    if ($mode==='Step') { $stage='single targeted real worker step'; \server\ipipd\logic\PurchaseRuntime::service()->step($host); }
    if ($mode==='Verify') {
        $jwt=liveLogin('ipipd-purchase@example.invalid');
        $r=liveHttp('GET','/console/v1/ipipd/host/'.$host.'/delivery',[],$jwt);
        liveCheck('customer sees delivered state',($r['json']['status']??0)===200 && ($r['json']['data']['state']??'')==='delivered' && ($r['json']['data']['credentials_available']??false)===true && !isset($r['json']['data']['credentials']));
        $r=liveHttp('POST','/console/v1/ipipd/host/'.$host.'/credentials',[],$jwt);
        liveCheck('owner explicit reveal decrypts real credentials',($r['json']['status']??0)===200 && !empty($r['json']['data']['credentials']['password']) && stripos($r['headers'],'no-store')!==false);
        $cipher=$pdo->query('SELECT credentials FROM idcsmart_module_ipipd_delivery WHERE host_id='.$host)->fetchColumn();
        liveCheck('delivery credentials stored encrypted',strpos($cipher,'g1.')===0 && strpos($cipher,$r['json']['data']['credentials']['password'])===false);
        unset($r);
        $other=liveLogin('ipipd-other@example.invalid');
        $r=liveHttp('POST','/console/v1/ipipd/host/'.$host.'/credentials',[],$other); liveCheck('other customer denied delivered credentials',($r['json']['status']??0)===403);
        $r=liveHttp('POST','/console/v1/pay',['id'=>$order,'gateway'=>'credit'],$jwt); liveCheck('repeated payment rejected',($r['json']['status']??0)===400);
        \server\ipipd\logic\PurchaseRuntime::paid($order); \server\ipipd\logic\PurchaseRuntime::service()->step($host);
        liveCheck('replayed paid hook does not create a second delivery',(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_delivery WHERE host_id='.$host)->fetchColumn()===1);
    }
    $op=$pdo->query('SELECT state,attempts,polls,next_at,last_code FROM idcsmart_module_ipipd_operation WHERE host_id='.$host)->fetch(PDO::FETCH_ASSOC);
    $report['operation']=$op;
    $report['host_status']=$pdo->query('SELECT status FROM idcsmart_host WHERE id='.$host)->fetchColumn();
    $report['next_wait_seconds']=max(0,(int)$op['next_at']-time());
    liveCheck('at most one submit attempt',(int)$op['attempts']<=1);
    if ($mode==='Verify') { liveCheck('exactly one successful procurement',(int)$op['attempts']===1 && $op['state']==='delivered' && $report['host_status']==='Active'); }
    $report['passed']=true;
} catch (Throwable $e) { $report['passed']=false; $report['failed_stage']=$stage; $report['exception_class']=get_class($e); }
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($report['passed']?0:1);
