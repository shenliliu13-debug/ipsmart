<?php
// Read-only fixed sandbox diagnostic; no order/create/pay calls, no body/credentials printed.
if(PHP_SAPI!=='cli'||getenv('IPIPD_ACCOUNT_DIAG')!=='1')exit(2);
ini_set('display_errors','0');
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';require $site.'/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('scope');
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1:18731';$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->debug(false);$app->initialize();
    spl_autoload_register(function($class)use($site){$p='server\\ipipd\\';if(strpos($class,$p)===0){$f=$site.'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($p))).'.php';if(is_file($f))require $f;}},true,true);
    $s=\think\facade\Db::name('server')->where('id',7)->find();
    if(!$s||$s['url']!=='https://api-sandbox.ipipd.com'||$s['module']!=='ipipd')throw new RuntimeException('source');
    $secret=aes_password_decode($s['password']);$report=['checked_at'=>gmdate('c'),'base_url'=>$s['url'],'results'=>[]];
    foreach(['default','direct'] as $mode){
        $transport=function($url,$headers)use($mode,$secret,&$report){
            $body='';$responseHeaders=[];$h=[];
            foreach($headers as $header){$parts=explode(': ',$header,2);$h[$parts[0]]=$parts[1]??'';}
            $path=parse_url($url,PHP_URL_PATH);
            $signatureOk=hash_equals(hash_hmac('sha256','GET'.$path.$h['X-API-Timestamp'].$h['X-API-Nonce'],$secret),$h['X-API-Signature']);
            $c=curl_init($url);
            $opts=[CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,
                CURLOPT_WRITEFUNCTION=>function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>2097152)return 0;$body.=$chunk;return strlen($chunk);},
                CURLOPT_HEADERFUNCTION=>function($ch,$line)use(&$responseHeaders){$parts=explode(':',trim($line),2);if(count($parts)===2&&in_array(strtolower($parts[0]),['server','date','content-type','retry-after'],true))$responseHeaders[strtolower($parts[0])]=trim($parts[1]);return strlen($line);}];
            if($mode==='direct')$opts[CURLOPT_PROXY]='';curl_setopt_array($c,$opts);$ok=curl_exec($c);$info=curl_getinfo($c);$errno=curl_errno($c);curl_close($c);
            $json=json_decode($body,true);$code=$json['code']??null;
            $safe=['mode'=>$mode,'path'=>$path,'http'=>$info['http_code'],'effective_url'=>$info['url'],'peer_ip'=>$info['primary_ip'],'curl_errno'=>$errno,'tls_verify'=>$info['ssl_verify_result'],'headers'=>$responseHeaders,'bytes'=>strlen($body),'json'=>is_array($json),'business_code'=>is_string($code)&&preg_match('/^[A-Z0-9_]{1,64}$/D',$code)?$code:null,'signature_matches_documented_formula'=>$signatureOk,'timestamp_delta_seconds'=>time()-(int)$h['X-API-Timestamp']];
            if(is_array($json)&&($json['success']??null)===true){if($path==='/openapi/v2/account'){$safe['account']=array_intersect_key($json['data']??[],array_flip(['status','currency']));}else{$safe['resource_rows']=count($json['data']??[]);}}
            $report['results'][]=$safe;
            if($ok===false)throw new RuntimeException('transport');return ['status'=>(int)$info['http_code'],'body'=>$body];
        };
        $api=new \server\ipipd\lib\ApiClient($s['url'],$s['username'],$secret,$transport);
        try{$api->account();}catch(Throwable $e){}
        try{$api->available(['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE']);}catch(Throwable $e){}
    }
    echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){echo 'Read-only diagnosis failed: '.get_class($e).PHP_EOL;exit(1);}
