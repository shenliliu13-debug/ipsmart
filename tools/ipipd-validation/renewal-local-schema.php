<?php
// CLI, fixed installed local database, extension-owned DDL only. No upstream/worker.
if(PHP_SAPI!=='cli' || getenv('IPIPD_RENEWAL_LOCAL_SCHEMA')!=='1')exit(2);
ini_set('display_errors','0');
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';require $site.'/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 || DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('scope');
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1:18731';$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->debug(false);$app->initialize();
    \server\ipipd\logic\RenewalSchema::install();
    echo 'Renewal extension table ready; rows='.(int)\think\facade\Db::name('module_ipipd_renewal')->count().PHP_EOL;
}catch(Throwable $e){echo 'Local renewal schema stopped safely: '.get_class($e).PHP_EOL;exit(1);}
