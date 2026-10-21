<?php
// Explicit local backfill authorized for Host 19 only; no HTTP, purchase or upstream calls.
if (PHP_SAPI!=='cli' || getenv('IPIPD_SYNC_LOCAL_IDENTIFIER')!=='1') { exit(2); }
ini_set('display_errors','0');
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908'; require $site.'/config.php';
    if (DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 || DATABASE_NAME!=='ipipd_validation_20260908_185256_194914') { throw new RuntimeException('Wrong local database'); }
    define('IDCSMART_ROOT',$site.'/'); define('WEB_ROOT',$site.'/public/'); define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['HTTP_HOST']='127.0.0.1:18731'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php'; $app=new \think\App($site.'/'); $app->debug(false); $app->initialize();
    $result=\think\facade\Db::transaction(function () {
        $before=\think\facade\Db::name('host')->where('id',19)->lock(true)->find();
        $op=\think\facade\Db::name('module_ipipd_operation')->where('host_id',19)->find();
        if (!$before || (int)$before['client_id']!==4 || (int)$before['server_id']!==7 || (int)$before['order_id']!==19 ||
            !$op || $op['upstream_no']!=='SO2026090909530000005' || $op['state']!=='delivered' || (int)$op['attempts']!==1) { throw new RuntimeException('Existing linkage changed'); }
        $changed=\server\ipipd\logic\UpstreamIdentifier::sync(19,'ser778281852469');
        $after=\think\facade\Db::name('host')->where('id',19)->find();
        $expected=$before; $expected['name']=$op['upstream_no'];
        if ($after!==$expected || \think\facade\Db::name('module_ipipd_operation')->where('host_id',19)->find()!==$op) { throw new RuntimeException('Unexpected other state change'); }
        if ($changed) { active_log('IPIPD 模块同步上游订单号至原生标识：'.$before['name'].' → '.$after['name'].'；不重新采购。','host',19); }
        return ['host_id'=>19,'previous_name'=>$before['name'],'name'=>$after['name'],'changed'=>$changed,'other_host_fields_unchanged'=>true,'operation_unchanged'=>true];
    });
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $e) { echo 'Identifier sync failed safely: '.get_class($e).PHP_EOL; exit(1); }
