<?php
// One isolated sandbox credential rotation for an existing delivered host.
// The caller supplies the fixture only, and credentials are never printed.
if (PHP_SAPI!=='cli' || getenv('IPIPD_CREDENTIAL_RESET_LIVE_HOST')!=='1') { exit(2); }
ini_set('display_errors','0');
$site='D:/ipipd-local-validation-runtime/web-test-20260908';
$hostId=isset($argv[1]) ? (int)$argv[1] : 0;
$clientId=isset($argv[2]) ? (int)$argv[2] : 0;
if ($hostId<1 || $clientId<1) { exit(2); }

$stage='bootstrap';
try {
    require $site.'/config.php';
    if (DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 ||
        DATABASE_NAME!=='ipipd_validation_20260908_185256_194914' || APP_DEBUG) {
        throw new RuntimeException('Wrong fixture');
    }
    define('IDCSMART_ROOT',$site.'/');
    define('WEB_ROOT',$site.'/public/');
    define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';
    $_SERVER['HTTP_HOST']='127.0.0.1:18731';
    $_SERVER['REQUEST_URI']='/';
    $_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';
    $app=new \think\App($site.'/');
    $app->debug(false);
    $app->initialize();
    $key=getenv('IPIPD_CREDENTIAL_KEY');
    if (!is_string($key) || $key==='') { throw new RuntimeException('Missing fixture key'); }

    $stage='reset';
    $service=new \server\ipipd\logic\PurchaseService(
        function ($serverId) {
            $save=\think\facade\Db::name('server')->where('id',$serverId)->find();
            if (!$save || $save['module']!=='ipipd' || (int)$save['status']!==1 ||
                (int)$save['upstream_use']!==0) {
                throw new \DomainException('上游接口未启用');
            }
            return new \server\ipipd\lib\CredentialResetApi(
                $save['url'],
                $save['username'],
                aes_password_decode($save['password'])
            );
        },
        new \server\ipipd\lib\CredentialVault($key)
    );
    $result=$service->resetCredentials($hostId,$clientId);
    echo json_encode([
        'host_id'=>$result['host_id'],
        'reset'=>$result['reset'],
        'credentials_printed'=>false,
    ],JSON_UNESCAPED_SLASHES)."\n";
} catch (\Throwable $e) {
    $message=$e instanceof \DomainException ? $e->getMessage() : 'server failure';
    echo json_encode([
        'host_id'=>$hostId,
        'stage'=>$stage,
        'reset'=>false,
        'error'=>$message,
        'credentials_printed'=>false,
    ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
    exit(1);
}
