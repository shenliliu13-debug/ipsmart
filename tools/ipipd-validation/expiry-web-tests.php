<?php
// Fixed local site; authenticated HTTP monitoring only. No purchase/renew/payment endpoints.
if(PHP_SAPI!=='cli'||getenv('IPIPD_TEST_MANAGER')!=='1')exit(2);
ini_set('display_errors','0');$passed=0;$stage='bootstrap';
function expiryAssert($label,$ok){global $passed,$stage;$stage=$label;if(!$ok)throw new RuntimeException('assert');$passed++;echo 'PASS '.$label.PHP_EOL;}
function expiryHttp($path,$jwt='',$login=false){
    if(!preg_match('#^/gkctlrjs/(v1/(login|ipipd/expiry/(hosts(\?after=[0-9]+&until=[0-9]+)?|host/[0-9]+))|plugin/ipipd_manager/index\.htm)$#D',$path))throw new RuntimeException('scope');
    $ch=curl_init('http://127.0.0.1:18731'.$path);$headers=['Accept: application/json'];if($jwt!=='')$headers[]='Authorization: Bearer '.$jwt;
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>30,CURLOPT_HEADER=>true];
    if($login){if($path!=='/gkctlrjs/v1/login')throw new RuntimeException('write scope');$headers[]='Content-Type: application/json';$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=json_encode(['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);}
    $opts[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($ch,$opts);
    try{$raw=curl_exec($ch);if(!is_string($raw))throw new RuntimeException('http');$n=curl_getinfo($ch,CURLINFO_HEADER_SIZE);$body=substr($raw,$n);$decoded=json_decode($body,true);return ['headers'=>substr($raw,0,$n),'body'=>is_string($decoded)?$decoded:$body,'json'=>$decoded];}finally{curl_close($ch);}
}
function expiryHashes($pdo){$out=[];foreach(['host','order','order_item','transaction','client','product','server','menu','module_ipipd_snapshot','module_ipipd_operation','module_ipipd_delivery','module_ipipd_renewal','module_ipipd_recovery'] as $t){$rows=$pdo->query('SELECT * FROM idcsmart_'.$t.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);$out[$t]=hash('sha256',json_encode($rows));}return $out;}
try{
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    expiryAssert('EW01 fixed local database',DATABASE_HOSTNAME==='127.0.0.1'&&(int)DATABASE_PORT===33571&&DATABASE_NAME==='ipipd_validation_20260908_185256_194914');
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $source=$pdo->query('SELECT module,url FROM idcsmart_server WHERE id=7')->fetch(PDO::FETCH_ASSOC);
    expiryAssert('EW02 upstream restricted to configured sandbox',$source['module']==='ipipd'&&$source['url']==='https://api-sandbox.ipipd.com');
    $before=expiryHashes($pdo);
    $login=expiryHttp('/gkctlrjs/v1/login','',true);$jwt=$login['json']['data']['jwt']??'';expiryAssert('EW03 native administrator login',$jwt!=='');
    $page=expiryHttp('/gkctlrjs/plugin/ipipd_manager/index.htm',$jwt);
    expiryAssert('EW04 native addon renders new monitor and removes old renewal block',strpos($page['body'],'上下游到期时间异常检测')!==false&&strpos($page['body'],'id="ipipd-expiry-start"')!==false&&strpos($page['body'],'ipipd-admin-renewals')===false);
    $inventory=expiryHttp('/gkctlrjs/v1/ipipd/expiry/hosts',$jwt);$data=$inventory['json']['data']??[];
    expiryAssert('EW05 real route lists known sandbox products',($inventory['json']['status']??0)===200&&($data['host_ids']??[])===[19,21,22]&&$data['next_after']===0);
    $results=[];
    foreach($data['host_ids'] as $id){
        $r=expiryHttp('/gkctlrjs/v1/ipipd/expiry/host/'.$id,$jwt);$v=$r['json']['data']??[];
        expiryAssert('EW06 host '.$id.' fresh real instance evidence',($r['json']['status']??0)===200&&$v['host_id']===$id&&$v['upstream_expiry']>0&&$v['upstream_ip']!==null);
        expiryAssert('EW07 host '.$id.' response no-store and no credential fields',stripos($r['headers'],'no-store')!==false&&strpos($r['body'],'password')===false&&strpos($r['body'],'credentials')===false&&strpos($r['body'],'external_no')===false);
        $again=expiryHttp('/gkctlrjs/v1/ipipd/expiry/host/'.$id,$jwt);
        expiryAssert('EW08 host '.$id.' repeated scan reuses observation',($again['json']['data']['cached']??false)===true&&$again['json']['data']['checked_at']===$v['checked_at']);
        $results[]=['host_id'=>$id,'normal'=>$v['normal'],'local_expiry'=>$v['local_expiry'],'upstream_expiry'=>$v['upstream_expiry'],'reasons'=>array_column($v['reasons'],'code')];
    }
    $missing=expiryHttp('/gkctlrjs/v1/ipipd/expiry/host/999999',$jwt);expiryAssert('EW09 unknown host rejected',($missing['json']['status']??0)===400);
    $bad=expiryHttp('/gkctlrjs/v1/ipipd/expiry/hosts?after=2147483648&until=0',$jwt);expiryAssert('EW10 invalid cursor rejected',($bad['json']['status']??0)===400);
    $anon=expiryHttp('/gkctlrjs/v1/ipipd/expiry/host/19');expiryAssert('EW11 anonymous monitoring denied',in_array($anon['json']['status']??0,[401,403],true));
    expiryAssert('EW12 all thirteen business tables unchanged',expiryHashes($pdo)===$before);
    echo json_encode(['results'=>$results],JSON_UNESCAPED_UNICODE).PHP_EOL;
    echo 'EXPIRY WEB RESULT passed='.$passed.' failed=0; readonly sandbox instances; HTTP rendered page, not visual acceptance'.PHP_EOL;
}catch(Throwable $e){echo 'FAIL '.$stage.'; no exception payload printed'.PHP_EOL;exit(1);}
