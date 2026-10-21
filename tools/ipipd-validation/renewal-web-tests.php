<?php
// Fixed local HTTP + read-only evidence. Create route tested ONLY with renewal write gate closed.
if(PHP_SAPI!=='cli' || getenv('IPIPD_RENEWAL_WEB_TEST')!=='1')exit(2);
ini_set('display_errors','0');$passed=0;
function renewWebCheck($label,$ok){global $passed;if(!$ok)throw new RuntimeException($label);$passed++;echo 'PASS '.$label.PHP_EOL;}
function renewWebHttp($method,$path,$jwt='',$data=[]){
    if(!preg_match('#^/(console/v1/(login|ipipd/host/19/renewals(/quote)?)|gkctlrjs/v1/(login|ipipd/renewals))$#D',$path))throw new RuntimeException('local route scope');
    $ch=curl_init('http://127.0.0.1:18731'.$path);$headers=['Content-Type: application/json'];if($jwt!=='')$headers[]='Authorization: Bearer '.$jwt;
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>20,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers]);
    if($method==='POST')curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data));
    try{$raw=curl_exec($ch);if($raw===false)throw new RuntimeException('local HTTP');$size=curl_getinfo($ch,CURLINFO_HEADER_SIZE);return [json_decode(substr($raw,$size),true),substr($raw,0,$size)];}finally{curl_close($ch);}
}
try {
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('database scope');
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME,DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    // Module operation/delivery use host_id rather than id as their key.
    $state=function()use($pdo){$s=[];foreach(['host','order','order_item','transaction','module_ipipd_operation','module_ipipd_delivery','module_ipipd_renewal'] as $t)$s[$t]=hash('sha256',json_encode($pdo->query('SELECT * FROM idcsmart_'.$t.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC)));return $s;};
    $before=$state();$route='/console/v1/ipipd/host/19/renewals';
    list($r)=renewWebHttp('GET',$route);renewWebCheck('YW01 anonymous renewal history denied',in_array($r['status']??0,[401,403],true));
    list($r)=renewWebHttp('GET','/gkctlrjs/v1/ipipd/renewals');renewWebCheck('YW02 anonymous admin renewal records denied',in_array($r['status']??0,[401,403],true));
    foreach(['ipipd-purchase@example.invalid','ipipd-other@example.invalid'] as $email){
        list($r)=renewWebHttp('POST','/console/v1/login','',['type'=>'password','account'=>$email,'password'=>openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172'),'remember_password'=>0]);
        $jwt=$r['data']['jwt']??'';renewWebCheck('YW03 native customer login',$jwt!=='');$owner=$email==='ipipd-purchase@example.invalid';
        list($r,$headers)=renewWebHttp('GET',$route,$jwt);renewWebCheck('YW04 ownership and no-store',stripos($headers,'no-store')!==false && ($owner?($r['status']===200&&$r['data']['enabled']===true&&$r['data']['can_bill']===false):$r['status']===400));
        if($owner){
            foreach([30=>'20.00',60=>'38.00',90=>'54.00'] as $days=>$price){list($q)=renewWebHttp('POST',$route.'/quote',$jwt,['days'=>$days]);renewWebCheck('YW05 quote '.$days.' days',($q['status']??0)===200&&$q['data']['days']===$days&&$q['data']['price']===$price);}
            list($r)=renewWebHttp('POST',$route,$jwt,['days'=>30,'request_key'=>'12345678-1234-4123-8123-123456789abc','expected_price'=>'20.00']);renewWebCheck('YW06 closed gate refuses collection before creating bill',($r['status']??0)===400);
            list($r)=renewWebHttp('POST',$route.'/quote',$jwt,['days'=>30,'proxy_id'=>'forged']);renewWebCheck('YW07 unknown/forged fields rejected',($r['status']??0)===400);
        }else{list($r)=renewWebHttp('POST',$route.'/quote',$jwt,['days'=>30]);renewWebCheck('YW08 another customer cannot quote host',($r['status']??0)===400);}
    }
    list($r)=renewWebHttp('POST','/gkctlrjs/v1/login','',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);$jwt=$r['data']['jwt']??'';renewWebCheck('YW09 native admin login',$jwt!=='');
    list($r)=renewWebHttp('GET','/gkctlrjs/v1/ipipd/renewals',$jwt);renewWebCheck('YW10 admin can view closed-gate records',($r['status']??0)===200&&$r['data']['can_bill']===false&&is_array($r['data']['items'])&&count($r['data']['items'])===(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_renewal')->fetchColumn());
    renewWebCheck('YW11 hosts bills transactions procurement delivery renewal unchanged',$state()===$before);
    echo 'RENEWAL WEB RESULT passed='.$passed.' failed=0; no upstream renewal or payment'.PHP_EOL;
}catch(Throwable $e){echo 'FAIL renewal local web check: '.($e instanceof RuntimeException?$e->getMessage():get_class($e)).PHP_EOL;exit(1);}
