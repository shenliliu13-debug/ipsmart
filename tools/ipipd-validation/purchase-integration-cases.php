<?php
// Included by the dedicated fixture runner only. No HTTP and no task worker is executed.
foreach (['isp_only','both'] as $evidence) {
    $test('H01-'.$evidence.': missing search fields require same-instance authoritative order evidence',function () use ($service,$gateway,$clock,$evidence) {
        list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
        $gateway->mutate=function ($r) use ($evidence) {
            $r['order']['instances'][0]=$r['instance']; unset($r['instance']['ispType']);
            if ($evidence==='both') { unset($r['instance']['autoRenew']); } return $r;
        };
        pollsP($service,$clock,$h); eqP(stateP($h),'delivered');
    });
}
foreach (['missing','null','conflicting_isp','conflicting_autorenew','wrong_proxy'] as $kind) {
    $test('H02-'.$kind.': unknown or contradictory upstream evidence cannot deliver',function () use ($service,$gateway,$clock,$kind) {
        list($o,$h)=fixtureP($service); legacySnapshotP($h); payP($service,$o,$h); $service->step($h);
        $gateway->mutate=function ($r) use ($kind) {
            $r['order']['instances'][0]=$r['instance'];
            if ($kind==='missing') { unset($r['instance']['autoRenew'],$r['order']['instances'][0]['autoRenew']); }
            if ($kind==='null') { $r['instance']['autoRenew']=null; $r['order']['instances'][0]['autoRenew']=null; }
            if ($kind==='conflicting_isp') { $r['order']['instances'][0]['ispType']=1; }
            if ($kind==='conflicting_autorenew') { $r['order']['instances'][0]['autoRenew']=true; }
            if ($kind==='wrong_proxy') { $r['order']['instances'][0]['proxyId']='OTHER'; unset($r['instance']['ispType']); }
            return $r;
        };
        pollsP($service,$clock,$h); eqP(stateP($h),'manual_review');
        eqP(\think\facade\Db::name('host')->where('id',$h)->value('status'),'Pending');
        eqP((int)\think\facade\Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),0);
        eqP((int)\think\facade\Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),1);
        if (in_array($kind,['missing','null'],true)) { eqP(\think\facade\Db::name('module_ipipd_operation')->where('host_id',$h)->value('last_code'),'AUTORENEW_UNVERIFIED'); }
    });
}
$test('F23: native cart quote uses the retained route stock for whole-batch availability checks',function () {
    $module=new \server\ipipd\Ipipd();
    $params=['product'=>['id'=>5,'rel_id'=>999],'custom'=>['days'=>60,'price'=>'0.01','cityCode'=>'FORGED'],'qty'=>1,'scene'=>'buy'];
    putenv('IPIPD_FULFILLMENT_ENABLED'); putenv('IPIPD_CREDENTIAL_KEY');
    $original=\think\facade\Db::name('product')->where('id',5)->find();
    $mapping=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->find();
    \think\facade\Db::name('product')->where('id',5)->update(['hidden'=>0,'stock_control'=>1,'qty'=>10]);
    try {
        $r=$module->cartCalculatePrice($params); eqP($r['status'],200); eqP($r['data']['price'],'38.00'); eqP($r['data']['duration'],5184000); eqP($r['data']['preview'],[]);
        foreach ([30=>'20.00',60=>'38.00',90=>'56.00'] as $days=>$price) {
            $p=$params; $p['custom']['days']=$days; eqP($module->cartCalculatePrice($p)['data']['price'],$price);
        }
        $p=$params; $p['scene']='cal_price'; eqP($module->cartCalculatePrice($p)['status'],200);
        foreach ([2,21,100] as $quantity) { $p=$params; $p['qty']=$quantity; eqP($module->cartCalculatePrice($p)['status'],200); }
        $p=$params; $p['qty']=101; $r=$module->cartCalculatePrice($p); eqP($r['status'],400); eqP(strpos($r['msg'],'仅剩 100 个')!==false,true);
        foreach ([1.0,0,-1,2147483648,'2.5',true] as $quantity) {
            $p=$params; $p['qty']=$quantity; $r=$module->cartCalculatePrice($p); eqP($r['status'],400); eqP(strpos($r['msg'],'正整数')!==false,true);
        }
        $p=$params; $p['scene']='renew'; eqP($module->cartCalculatePrice($p)['status'],400);
        foreach ([0,31,'30.0',[],true] as $days) { $p=$params; $p['custom']['days']=$days; eqP($module->cartCalculatePrice($p)['status'],400); }
        \think\facade\Db::name('product')->where('id',5)->update(['hidden'=>1]); eqP($module->cartCalculatePrice($params)['status'],400);
        \think\facade\Db::name('product')->where('id',5)->update(['hidden'=>0,'qty'=>0]);
        eqP($module->cartCalculatePrice($params)['status'],200);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>1]);
        $p=$params; $p['qty']=2; $r=$module->cartCalculatePrice($p); eqP($r['status'],400); eqP(strpos($r['msg'],'仅剩 1 个')!==false,true);
        $p=$params; $p['scene']='renew'; eqP($module->cartCalculatePrice($p)['status'],400);
        \think\facade\Db::name('product')->where('id',5)->update(['qty'=>10]);
    } finally {
        \think\facade\Db::name('product')->where('id',5)->update(['hidden'=>$original['hidden'],'stock_control'=>$original['stock_control'],'qty'=>$original['qty']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>$mapping['available_count']]);
        putenv('IPIPD_FULFILLMENT_ENABLED'); putenv('IPIPD_CREDENTIAL_KEY');
    }
});
$test('F24: native TaskWaitModel rejects unsupported IPIPD tasks before queue insertion',function () use ($service) {
    list($o,$h)=fixtureP($service); putenv('IPIPD_FULFILLMENT_ENABLED=1');
    try {
        $before=(int)\think\facade\Db::name('task_wait')->count();
        $native=new \app\common\model\TaskWaitModel();
        foreach (['host_create','host_unsuspend'] as $type) {
            $r=$native->createTaskWait(['type'=>$type,'rel_id'=>$h,'task_data'=>['host_id'=>$h],'description'=>'fixture only']); eqP($r['status'],400);
        }
        eqP((int)\think\facade\Db::name('task_wait')->count(),$before);
    } finally { putenv('IPIPD_FULFILLMENT_ENABLED'); }
});
class FixtureNativeNotice extends \server\ipipd\logic\NativeNoticeQueue {
    // Only platform notice/template configuration is substituted; queue models and user preferences are real.
    public function getNoticeSetting($params) { return ['email_enable'=>1,'email_name'=>'fixture-no-sender','email_template'=>1,'sms_enable'=>1]; }
}
$test('F25: real native email/SMS queue receipts and client opt-out; never run sender',function () use ($service,$clock) {
    seedP('client',['id'=>7,'notice_open'=>1,'notice_method'=>'all']);
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h); pollsP($service,$clock,$h);
    $notice=new FixtureNativeNotice(['name'=>'host_active','email_description'=>'fixture','sms_description'=>'fixture',
        'task_data'=>['host_id'=>(int)$h,'client_id'=>7]]);
    eqP($notice->enqueue(),'queued');
    $rows=\think\facade\Db::name('task_wait')->where('rel_id',$h)->select()->toArray(); eqP(count($rows),2);
    foreach ($rows as $row) {
        eqP($row['status'],'Wait'); $data=json_decode($row['task_data'],true); eqP($data['client_id'],7); eqP($data['host_id'],(int)$h);
        eqP(isset($data['password']),false); eqP(strpos($row['task_data'],'fixture-only-proxy-password'),false);
    }
    \think\facade\Db::name('client')->where('id',7)->update(['notice_open'=>0]);
    eqP($notice->enqueue(),'skipped'); eqP((int)\think\facade\Db::name('task_wait')->where('rel_id',$h)->count(),2);
    \think\facade\Db::name('client')->where('id',7)->update(['notice_open'=>1]);
});
$test('F26: native multi-channel queue failure rolls back both task and wait rows',function () use ($service,$pdo) {
    list($o,$h)=fixtureP($service);
    $before=(int)\think\facade\Db::name('task')->count();
    $pdo->exec("CREATE TRIGGER fixture_notice_fail BEFORE INSERT ON fixture_task_wait FOR EACH ROW BEGIN IF NEW.type='sms' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'; END IF; END");
    try {
        $notice=new FixtureNativeNotice(['name'=>'host_active','email_description'=>'fixture','sms_description'=>'fixture','task_data'=>['host_id'=>(int)$h,'client_id'=>7]]);
        rejectP(function () use ($notice) { $notice->enqueue(); });
        eqP((int)\think\facade\Db::name('task')->count(),$before);
        eqP((int)\think\facade\Db::name('task_wait')->where('rel_id',$h)->count(),0);
    } finally { $pdo->exec('DROP TRIGGER fixture_notice_fail'); }
});
$test('F27: unverified independent notification queue fails closed',function () {
    $GLOBALS['ipipd_native_config']['notice_independent_task_enabled']=1;
    try { rejectP(function () { \server\ipipd\logic\NativeNoticeQueue::send(['host_id'=>1,'client_id'=>7]); }); }
    finally { $GLOBALS['ipipd_native_config']['notice_independent_task_enabled']=0; }
});
