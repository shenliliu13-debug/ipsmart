<?php
if(PHP_SAPI!=='cli'||getenv('IPIPD_CRON_FIXTURE')!=='1')exit(2);
ini_set('display_errors','0');
try{
    $site='D:/ipipd-local-validation-runtime/cron-test-20260916';require_once $site.'/config.php';
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    require_once $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->setRuntimePath($site.'/runtime_cli/');$app->initialize();
    $db=\think\facade\Db::class;$key='20260916-0019-4030-9000-000000000002';
    $row=$db::name('module_ipipd_renewal')->where('request_key',$key)->find();
    if(($argv[1]??'')==='IsolateSuppliers'){
        // Remove unrelated copied supplier fixtures ONLY in our disposable clone.
        if(DATABASE_NAME!=='ipipd_validation_20260916_130000_c0a001'||(int)$db::table('ipipd_cron_fake_orders')->count()!==0)throw new RuntimeException('Scope');
        foreach(['upstream_host','upstream_product','supplier'] as $t)$db::name($t)->where('id','>',0)->delete();
    }
    if(in_array($argv[1]??'',['ResetSchedule','IsolateSuppliers'],true)){
        if(!$row||$row['state']!=='unpaid'||(int)$db::table('ipipd_cron_fake_orders')->count()!==0)throw new RuntimeException('Cannot reset after submit');
        foreach(['cron_lock'=>0,'cron_lock_last_time'=>1,'cron_lock_five_minute_last_time'=>1] as $k=>$v)$db::name('configuration')->where('setting',$k)->update(['value'=>(string)$v]);
    }
    if(($argv[1]??'Inspect')==='Prepare' && !$row){
        $s=\server\ipipd\logic\RenewalRuntime::service();$r=$s->create(19,4,30,$key,'20.00');
        // Fixture-only payment state, deliberately omit order_paid to verify automatic repair.
        $db::name('order')->where('id',$r['order_id'])->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        $row=$db::name('module_ipipd_renewal')->where('id',$r['id'])->find();
    }
    $result=['record'=>$row?array_intersect_key($row,array_flip(['id','host_id','order_id','state','attempts','polls','last_code','lease_until','next_at'])):null,
        'fake_upstream_calls'=>(int)$db::table('ipipd_cron_fake_orders')->sum('calls'),
        'host_due'=>(int)$db::name('host')->where('id',19)->value('due_time'),
        'native_last'=>$db::name('configuration')->where('setting','cron_lock_last_time')->value('value'),
        'native_five_minute_last'=>$db::name('configuration')->where('setting','cron_lock_five_minute_last_time')->value('value')];
    if($row){$snap=json_decode($row['payload'],true);$result['expected_due']=$snap['expected_expiry'];}
    echo json_encode($result,JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){echo 'Cron fixture state failed: '.get_class($e).PHP_EOL;exit(1);}
