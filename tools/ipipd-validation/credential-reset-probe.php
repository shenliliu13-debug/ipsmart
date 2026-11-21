<?php
// Read-only preflight probe for a delivered fixture host. The upstream POST is
// intercepted before transmission; no credentials or response bodies are printed.
if (PHP_SAPI!=='cli' || getenv('IPIPD_CREDENTIAL_RESET_PROBE')!=='1') { exit(2); }
ini_set('display_errors','0');
$site='D:/ipipd-local-validation-runtime/web-test-20260908';
$hostId=isset($argv[1]) ? (int)$argv[1] : 0;
$clientId=isset($argv[2]) ? (int)$argv[2] : 0;
if ($hostId<1 || $clientId<1) { exit(2); }

$stage='bootstrap';
$writeReached=false;
try {
    require $site.'/config.php';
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

    $stage='configuration';
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',
        DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $row=$pdo->query('SELECT id,url,username,password FROM idcsmart_server WHERE id=7')->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new RuntimeException('接口记录不存在'); }
    $key=getenv('IPIPD_CREDENTIAL_KEY');
    if (!is_string($key) || $key==='') { throw new RuntimeException('缺少测试凭证密钥'); }

    $stage='service';
    $service=new \server\ipipd\logic\PurchaseService(
        function ($serverId) use ($row,&$writeReached) {
            if ((int)$serverId!==(int)$row['id']) { throw new RuntimeException('接口编号不匹配'); }
            return new \server\ipipd\lib\CredentialResetApi(
                $row['url'],
                $row['username'],
                aes_password_decode($row['password']),
                function () use (&$writeReached) {
                    $writeReached=true;
                    throw new \DomainException('PROBE_UPSTREAM_WRITE_INTERCEPTED');
                }
            );
        },
        new \server\ipipd\lib\CredentialVault($key)
    );
    $message='';
    try {
        $service->resetCredentials($hostId,$clientId);
        $message='unexpected_success';
    } catch (\Throwable $e) {
        $message=$e instanceof \DomainException ? $e->getMessage() : get_class($e);
    }
    echo json_encode([
        'host_id'=>$hostId,
        'client_id'=>$clientId,
        'local_preflight_passed'=>$writeReached,
        'result'=>$message,
        'credentials_printed'=>false,
    ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
} catch (\Throwable $e) {
    echo json_encode([
        'host_id'=>$hostId,
        'stage'=>$stage,
        'local_preflight_passed'=>$writeReached,
        'error'=>'preflight failed',
        'credentials_printed'=>false,
    ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
    exit(1);
}
