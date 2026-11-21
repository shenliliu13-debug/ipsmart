<?php
// Read-only local/upstream credential consistency check. Never prints credentials.
if (PHP_SAPI!=='cli' || getenv('IPIPD_CREDENTIAL_RESET_STATE_TEST')!=='1') { exit(2); }
ini_set('display_errors','0');
$site='D:/ipipd-local-validation-runtime/web-test-20260908';
$hostId=isset($argv[1]) && preg_match('/^[1-9][0-9]{0,9}$/D',(string)$argv[1])
    ? (int)$argv[1] : 24;
$stage='bootstrap';
try {
    $stage='configuration';
    require $site.'/config.php';
    if (DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 ||
        DATABASE_NAME!=='ipipd_validation_20260908_185256_194914' || APP_DEBUG) {
        throw new RuntimeException('Wrong fixture');
    }
    define('IDCSMART_ROOT',$site.'/'); define('WEB_ROOT',$site.'/public/'); define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['HTTP_HOST']='127.0.0.1:18731'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
    $stage='application bootstrap';
    require $site.'/vendor/autoload.php'; $app=new \think\App($site.'/'); $app->debug(false); $app->initialize();
    $stage='database read';
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',
        DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $query=$pdo->prepare('SELECT d.server_id,d.proxy_id,d.credentials,s.url,s.username,s.password AS app_secret
        FROM idcsmart_module_ipipd_delivery d JOIN idcsmart_server s ON s.id=d.server_id WHERE d.host_id=?');
    $query->execute([$hostId]);
    $row=$query->fetch(PDO::FETCH_ASSOC);
    if (!$row) { throw new RuntimeException('Delivery missing'); }
    $stage='credential key';
    $key=getenv('IPIPD_CREDENTIAL_KEY');
    if (!is_string($key) || $key==='') {
        throw new RuntimeException('Run this command with IPIPD_CREDENTIAL_KEY set from the protected fixture key');
    }
    $stage='local decrypt';
    $vault=new \server\ipipd\lib\CredentialVault($key);
    $local=$vault->open($row['credentials'],'ipipd:'.$hostId.':'.$row['server_id'].':'.$row['proxy_id']);
    $stage='upstream read';
    $api=new \server\ipipd\lib\CredentialResetApi($row['url'],$row['username'],aes_password_decode($row['app_secret']));
    $upstream=$api->currentCredentials($row['proxy_id']);
    echo json_encode([
        'host_id'=>$hostId,
        'local_username_matches_upstream'=>hash_equals($local['username'],$upstream['username']),
        'local_password_matches_upstream'=>hash_equals($local['password'],$upstream['password']),
        'local_cipher_sha256'=>hash('sha256',$row['credentials']),
        'credentials_printed'=>false,
    ],JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $e) {
    $message=$e instanceof \DomainException ? $e->getMessage() : 'internal failure';
    fwrite(STDERR,json_encode([
        'host_id'=>$hostId,
        'stage'=>$stage,
        'error'=>$message,
        'credentials_printed'=>false,
    ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n");
    exit(1);
}
