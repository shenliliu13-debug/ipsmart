<?php
// Explicit sandbox-only GET diagnostic. No DB writes, preview tokens or procurement.
if (PHP_SAPI !== 'cli' || getenv('IPIPD_SUMMARY_CHECK') !== '1') exit(2);
ini_set('display_errors','0');
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';
    require $site.'/config.php';
    if (DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914') throw new RuntimeException('scope');
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1:18731';$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->debug(false);$app->initialize();
    spl_autoload_register(function($c){$prefix='server\\ipipd\\';if(strpos($c,$prefix)===0){$f=dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($c,strlen($prefix))).'.php';if(is_file($f))require $f;}},true,true);
    $s=\think\facade\Db::name('server')->where('id',7)->find();
    if(!$s||$s['url']!=='https://api-sandbox.ipipd.com'||$s['module']!=='ipipd')throw new RuntimeException('source');
    $transport=function($url,$headers){
        if(parse_url($url,PHP_URL_HOST)!=='api-sandbox.ipipd.com'||parse_url($url,PHP_URL_PATH)!=='/openapi/v2/static/lines/locations/available')throw new RuntimeException('route');
        $r=\server\ipipd\lib\ApiClient::curlGet($url,$headers);
        $body=json_decode($r['body'],true);
        echo json_encode(['http_status'=>$r['status'],'code'=>isset($body['code'])&&preg_match('/^[A-Z_]+$/D',$body['code'])?$body['code']:null],JSON_UNESCAPED_UNICODE).PHP_EOL;
        return $r;
    };
    $api=new \server\ipipd\lib\ApiClient($s['url'],$s['username'],aes_password_decode($s['password']),$transport);
    $rows=$api->availableLocations(['ispType'=>2,'tag'=>'NONE']);
    $safe=[];foreach($rows as $row)$safe[]=array_intersect_key($row,array_flip(['code','name','type','parentCode','active','availableCount']));
    echo json_encode(['query'=>['ispType'=>2,'tag'=>'NONE'],'request_count'=>1,'rows'=>$safe],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){echo 'Summary diagnostic failed: '.get_class($e).PHP_EOL;exit(1);}
