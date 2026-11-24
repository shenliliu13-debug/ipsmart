<?php
namespace think;

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}

$root=dirname(__DIR__,5);
if (!is_file($root.'/config.php')) {
    fwrite(STDERR,"IPIPD 定时任务失败：未找到 IDCsmart config.php\n");
    exit(1);
}

require $root.'/config.php';
require $root.'/vendor/autoload.php';
define('IDCSMART_ROOT',rtrim(str_replace('\\','/',$root),'/').'/');
define('WEB_ROOT',IDCSMART_ROOT.'public/');
define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');

$app=new App();
$app->setRuntimePath(IDCSMART_ROOT.'runtime_cli/');
$app->initialize();

$lockPath=IDCSMART_ROOT.'runtime_cli/ipipd-route-sync.lock';
$lockDir=dirname($lockPath);
if (!is_dir($lockDir) && !mkdir($lockDir,0750,true)) {
    fwrite(STDERR,"IPIPD 定时任务失败：无法创建运行时目录\n");
    exit(1);
}
$lock=fopen($lockPath,'c');
if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
    fwrite(STDERR,"IPIPD 定时任务未启动：已有任务正在执行\n");
    exit(2);
}

try {
    \server\ipipd\logic\RouteSyncSchema::install();
    $clock=function () { return time(); };
    $runner=new \server\ipipd\logic\RouteSyncRunner(
        new \server\ipipd\logic\ThinkRouteSyncRepository(),
        function ($serverId) {
            return \server\ipipd\logic\ServerProvider::client($serverId);
        },
        function ($serverId,$client) use ($clock) {
            return new \server\ipipd\lib\CatalogService(
                $client,
                new \server\ipipd\logic\ThinkCatalogRepository(),
                $serverId,
                1,
                $clock
            );
        },
        $clock
    );
    $result=$runner->run();
    echo json_encode([
        'ok'=>in_array($result['state'],['success','no_change'],true),
        'state'=>$result['state'],
        'added_count'=>$result['added_count'],
        'pending_count'=>$result['pending_count'],
        'scanned_product_count'=>$result['scanned_product_count'],
        'request_count'=>$result['request_count'],
        'message'=>$result['message'],
    ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(in_array($result['state'],['success','no_change'],true) ? 0 : 1);
} catch (\Throwable $e) {
    fwrite(STDERR,"IPIPD 定时任务失败；请查看模块任务状态和服务器日志\n");
    exit(1);
} finally {
    flock($lock,LOCK_UN);
    fclose($lock);
}
