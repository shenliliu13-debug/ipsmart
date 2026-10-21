<?php
// Fixed local Host 19. Read-only upstream calls; transport allowlist cannot submit renewal.
if(PHP_SAPI!=='cli' || getenv('IPIPD_RENEWAL_LOCAL_CHECK')!=='1')exit(2);
ini_set('display_errors','0');
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';require $site.'/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 || DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('scope');
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1:18731';$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->debug(false);$app->initialize();
    // Load WORKSPACE extension only; permits checking before deployment.
    spl_autoload_register(function($c){$prefix='server\\ipipd\\';if(strpos($c,$prefix)===0){$f=dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($c,strlen($prefix))).'.php';if(is_file($f))require $f;}},true,true);
    $evidence=['host_id'=>19,'upstream_write_calls'=>0];
    $s=\think\facade\Db::name('server')->where('id',7)->find();
    if(!$s || $s['url']!=='https://api-sandbox.ipipd.com' || $s['module']!=='ipipd')throw new RuntimeException('source scope');
    $transport=function($url,$headers,$body)use(&$evidence){
        if($url!=='https://api-sandbox.ipipd.com/openapi/v2/static/instances')throw new RuntimeException('not read-only');
        $reply=\server\ipipd\lib\PurchaseApi::curlPost($url,$headers,$body);
        $json=json_decode($reply['body'],true);$rows=$json['data']['records']??[];
        $evidence['instance_count']=count($rows);
        if(count($rows)===1){$r=$rows[0];$evidence['autoRenew_present']=array_key_exists('autoRenew',$r);$evidence['autoRenew_explicit_false']=($r['autoRenew']??null)===false;
            $evidence['instance_status']=$r['status']??null;$evidence['expiresAt']=$r['expiresAt']??null;
            $evidence['resource_fields_present']=array_map(function($k)use($r){return array_key_exists($k,$r);},['countryCode','cityCode','ispType']);}
        return $reply;
    };
    $api=new \server\ipipd\lib\RenewalApi($s['url'],$s['username'],aes_password_decode($s['password']),false,$transport);
    $service=new \server\ipipd\logic\RenewalService(function()use($api){return $api;});
    $q=$service->quote(19,4,30);$evidence['local_expiry']=$q['before_expiry'];$evidence['quote_price']=$q['price'];$evidence['currency']=$q['currency'];
    try{$api->preflight($q);$evidence['eligible']=true;}catch(\UnexpectedValueException $e){$evidence['eligible']=false;$evidence['reason']=$e->getMessage();}
    echo json_encode($evidence,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){echo 'Read-only preflight failed safely: '.get_class($e).PHP_EOL;exit(1);}
