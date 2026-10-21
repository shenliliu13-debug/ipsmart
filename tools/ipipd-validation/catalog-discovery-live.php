<?php
// Fixed sandbox, GET-only. Prints geographic metadata only; never credentials or signatures.
if (PHP_SAPI!=='cli' || getenv('IPIPD_CATALOG_DISCOVERY_CHECK')!=='1') exit(2);
ini_set('display_errors','0');
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';require $site.'/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('scope');
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1:18731';$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->debug(false);$app->initialize();
    spl_autoload_register(function($c){$prefix='server\\ipipd\\';if(strpos($c,$prefix)===0){$f=dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($c,strlen($prefix))).'.php';if(is_file($f))require $f;}},true,true);
    $s=\think\facade\Db::name('server')->where('id',7)->find();
    if(!$s||$s['url']!=='https://api-sandbox.ipipd.com'||$s['module']!=='ipipd')throw new RuntimeException('source');
    $api=\server\ipipd\logic\ServerProvider::client(7);
    $locations=\server\ipipd\lib\CatalogDirectory::locations($api->locations());
    $types=$api->businessTypes();$tags=$api->tags();
    $result=['country_count'=>count($locations['countries']),'city_count'=>count($locations['cities']),'business_types'=>$types,'tags'=>$tags,
        'usa_examples'=>array_values(array_filter($locations['cities'],function($c){return in_array($c['code'],['USANYSNYC','USACALLAX'],true);}))];
    foreach(['whatsapp','tiktok'] as $business) {
        $q=['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE','businessType'=>$business];
        $rows=$api->available($q);$result['samples'][$business]=\server\ipipd\lib\CatalogRules::rows(7,$q,$rows);
    }
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
} catch(Throwable $e) { echo 'Read-only directory check failed: '.get_class($e).PHP_EOL;exit(1); }
