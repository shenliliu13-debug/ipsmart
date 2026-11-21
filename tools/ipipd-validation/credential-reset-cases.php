<?php
// Included by purchase-tests.php. Fake upstream only; no HTTP or real credentials.
use think\facade\Db;

function resetDeliveredP($service,$clock)
{
    list($order,$host)=fixtureP($service);
    payP($service,$order,$host);
    $service->step($host);
    pollsP($service,$clock,$host);
    eqP(stateP($host),'delivered');
    return [$order,$host];
}

$test('RST01: owner reset rotates once, replaces encrypted credentials and keeps delivery identity',function () use ($service,$clock,$gateway,$vault) {
    list($order,$host)=resetDeliveredP($service,$clock);
    $old=$service->customer($host,7,true)['credentials'];
    $deliveries=(int)Db::name('module_ipipd_delivery')->where('host_id',$host)->count();
    $operations=(int)Db::name('module_ipipd_operation')->where('host_id',$host)->count();
    eqP($service->customer($host,7)['credentials_reset_available'],true);
    $result=$service->resetCredentials($host,7);
    eqP($result,['host_id'=>(int)$host,'reset'=>true]);
    eqP($gateway->resetCalls,1); eqP($gateway->currentCalls,0);
    eqP($gateway->resetOptions,['random'=>true]);
    $new=$service->customer($host,7,true)['credentials'];
    eqP($new,['username'=>'ResetUser9','password'=>'ResetPass9']);
    $nativeAddition=Db::name('host_addition')->where('host_id',$host)->find();
    eqP($nativeAddition['username'],'ResetUser9');
    eqP(aes_password_decode($nativeAddition['password']),'ResetPass9');
    eqP((int)$nativeAddition['port'],1080);
    if (hash_equals($old['password'],$new['password'])) { throw new RuntimeException('Password did not rotate'); }
    $cipher=Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials');
    eqP(strpos($cipher,'g1.')===0,true);
    eqP(strpos($cipher,$new['password'])===false,true);
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$host)->count(),$deliveries);
    eqP((int)Db::name('module_ipipd_operation')->where('host_id',$host)->count(),$operations);
    eqP(Db::name('module_ipipd_operation')->where('host_id',$host)->value('state'),'delivered');
    eqP(Db::name('order')->where('id',$order)->value('status'),'Paid');
});

$test('RST01A: owner can set an exact username and password without a random reset',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $gateway->resetResult=['username'=>'CustomUser9','password'=>'CustomPass9'];
    $result=$service->resetCredentials($host,7,['random'=>false,'username'=>'CustomUser9','password'=>'CustomPass9']);
    eqP($result,['host_id'=>(int)$host,'reset'=>true]);
    eqP($gateway->resetCalls,1); eqP($gateway->currentCalls,0);
    eqP($gateway->resetOptions,['random'=>false,'username'=>'CustomUser9','password'=>'CustomPass9']);
    eqP($service->customer($host,7,true)['credentials'],['username'=>'CustomUser9','password'=>'CustomPass9']);
});

$test('RST01B: malformed custom credentials fail before any upstream request',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    foreach ([
        ['random'=>false,'username'=>'short','password'=>'CustomPass9'],
        ['random'=>false,'username'=>'CustomUser9','password'=>'short'],
        ['random'=>false,'username'=>'Custom User9','password'=>'CustomPass9'],
        ['random'=>false,'username'=>'CustomUser9','password'=>str_repeat('a',33)],
        ['random'=>'invalid','username'=>'CustomUser9','password'=>'CustomPass9'],
    ] as $options) {
        rejectP(function () use ($service,$host,$options) { $service->resetCredentials($host,7,$options); });
    }
    eqP($gateway->resetCalls,0);
});

$test('RST02: another customer or a non-delivered host cannot call upstream reset',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $before=Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials');
    rejectP(function () use ($service,$host) { $service->resetCredentials($host,8); });
    eqP($gateway->resetCalls,0);
    Db::name('host')->where('id',$host)->update(['status'=>'Suspended']);
    rejectP(function () use ($service,$host) { $service->resetCredentials($host,7); });
    eqP($gateway->resetCalls,0);
    eqP($service->customer($host,7)['credentials_available'],false);
    eqP(Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials'),$before);
});

$test('RST03: lost write response is reconciled by one read and the changed password is saved',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $gateway->resetLost=true; $gateway->resetChanged=true;
    $service->resetCredentials($host,7);
    eqP($gateway->resetCalls,1); eqP($gateway->currentCalls,1);
    eqP($service->customer($host,7,true)['credentials'],['username'=>'ResetUser9','password'=>'ResetPass9']);
});

$test('RST04: lost write response with unchanged upstream credentials fails closed without rewriting local data',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $before=Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials');
    $gateway->resetLost=true; $gateway->resetChanged=false;
    rejectP(function () use ($service,$host) { $service->resetCredentials($host,7); });
    eqP($gateway->resetCalls,1); eqP($gateway->currentCalls,1);
    eqP(Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials'),$before);
    eqP($service->customer($host,7,true)['credentials']['password'],'fixture-only-proxy-password');
});

$test('RST04A: an unchanged credential after a failed write shows a safe result without disclosing transport details',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $gateway->resetChanged=false;
    $gateway->resetError=new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    try {
        $service->resetCredentials($host,7);
        throw new RuntimeException('Expected reset failure');
    } catch (\DomainException $e) {
        eqP($e->getMessage(),'账号密码未修改，请稍后重试；如持续失败请联系管理员');
    }
    eqP($gateway->resetCalls,1);
    eqP($gateway->currentCalls,1);
});

$test('RST04B: failed write and failed verification are marked uncertain without hiding stable instance fields',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $before=Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials');
    $gateway->resetError=new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    $gateway->currentError=new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    try {
        $service->resetCredentials($host,7,['random'=>false,'username'=>'CustomUser9','password'=>'CustomPass9']);
        throw new RuntimeException('Expected an unverified result');
    } catch (\server\ipipd\lib\CredentialResetUnverifiedException $e) {
        eqP($e->getMessage(),'修改结果暂未确认，请稍后点击“刷新”完成核对');
    }
    eqP($gateway->resetCalls,1);
    eqP($gateway->currentCalls,1);
    eqP(Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials'),$before);
    $status=$service->customer($host,7);
    eqP($status['credentials_reconcile_required'],true);
    eqP($status['credentials_reset_available'],false);
    eqP($status['ip'],'192.0.2.10');
    eqP($status['port'],1080);
    eqP((int)$status['created_at']>0,true);
    eqP((int)$status['expires_at']>0,true);
    rejectP(function () use ($service,$host) { $service->resetCredentials($host,7); });
    eqP($gateway->resetCalls,1);
    eqP(Db::name('module_ipipd_recovery')->where('host_id',$host)
        ->where('previous_code','CREDENTIAL_RESET_UNVERIFIED')->where('outcome','uncertain')->count(),1);
});

$test('RST04C: read-only reconciliation confirms unchanged upstream credentials and unlocks reset',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $gateway->resetChanged=false;
    $gateway->resetError=new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    $gateway->currentError=new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    rejectP(function () use ($service,$host) { $service->resetCredentials($host,7); });
    $gateway->currentError=null;
    $result=$service->reconcileCredentials($host,7);
    eqP($result,['host_id'=>(int)$host,'changed'=>false]);
    eqP($gateway->resetCalls,1);
    eqP($gateway->currentCalls,2);
    $status=$service->customer($host,7);
    eqP($status['credentials_reconcile_required'],false);
    eqP($status['credentials_reset_available'],true);
    eqP($service->customer($host,7,true)['credentials'],
        ['username'=>'fixture-user','password'=>'fixture-only-proxy-password']);
    eqP(Db::name('module_ipipd_recovery')->where('host_id',$host)
        ->where('previous_code','CREDENTIAL_RESET_UNVERIFIED')->value('outcome'),'reconciled_unchanged');
});

$test('RST04D: read-only reconciliation adopts upstream credentials when the unknown write did change them',function () use ($service,$clock,$gateway) {
    list(,$host)=resetDeliveredP($service,$clock);
    $gateway->resetChanged=false;
    $gateway->resetError=new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    $gateway->currentError=new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    rejectP(function () use ($service,$host) { $service->resetCredentials($host,7); });
    $gateway->currentError=null;
    $gateway->resetCurrent=['username'=>'ResetUser9','password'=>'ResetPass9'];
    $result=$service->reconcileCredentials($host,7);
    eqP($result,['host_id'=>(int)$host,'changed'=>true]);
    eqP($gateway->resetCalls,1);
    eqP($gateway->currentCalls,2);
    eqP($service->customer($host,7,true)['credentials'],
        ['username'=>'ResetUser9','password'=>'ResetPass9']);
    $nativeAddition=Db::name('host_addition')->where('host_id',$host)->find();
    eqP($nativeAddition['username'],'ResetUser9');
    eqP(aes_password_decode($nativeAddition['password']),'ResetPass9');
    eqP(Db::name('module_ipipd_recovery')->where('host_id',$host)
        ->where('previous_code','CREDENTIAL_RESET_UNVERIFIED')->value('outcome'),'reconciled_changed');
});

$test('RST05: documented upstream payload and response contract are exact',function () {
    $calls=[]; $now=1800000000; $nonce='12345678-1234-4234-8234-123456789abc';
    $transport=function ($url,$headers,$body) use (&$calls) {
        $calls[]=[$url,$headers,$body];
        if (strpos($url,'/update-credentials')!==false) {
            return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>[
                'successCount'=>1,'failureCount'=>0,'totalCount'=>1,
                'successList'=>[['proxyId'=>'PX1','ip'=>'192.0.2.1','newUsername'=>'ResetUser9','newPassword'=>'ResetPass9']],
                'failedList'=>[],
            ]])];
        }
        return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>[
            'total'=>1,'current'=>0,'size'=>2,'records'=>[[
                'proxyId'=>'PX1','username'=>'ResetUser9','password'=>'ResetPass9',
            ]],
        ]])];
    };
    $api=new \server\ipipd\lib\CredentialResetApi('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',$transport,
        function () use ($now) { return $now; },function () use ($nonce) { return $nonce; });
    eqP($api->resetCredentials('PX1'),['username'=>'ResetUser9','password'=>'ResetPass9']);
    eqP($api->resetCredentials('PX1',['random'=>false,'username'=>'CustomUser9','password'=>'CustomPass9']),
        ['username'=>'ResetUser9','password'=>'ResetPass9']);
    eqP($api->currentCredentials('PX1'),['username'=>'ResetUser9','password'=>'ResetPass9']);
    eqP(parse_url($calls[0][0],PHP_URL_PATH),'/openapi/v2/static/instances/update-credentials');
    eqP(json_decode($calls[0][2],true),['proxyIds'=>['PX1'],'random'=>true]);
    eqP(parse_url($calls[1][0],PHP_URL_PATH),'/openapi/v2/static/instances/update-credentials');
    eqP(json_decode($calls[1][2],true),['proxyIds'=>['PX1'],'random'=>false,
        'username'=>'CustomUser9','password'=>'CustomPass9']);
    eqP(parse_url($calls[2][0],PHP_URL_PATH),'/openapi/v2/static/instances');
    eqP(json_decode($calls[2][2],true),['proxyIds'=>['PX1'],'current'=>0,'size'=>2]);
});
