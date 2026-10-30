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
    putenv('IPIPD_CREDENTIAL_RESET_ENABLED=1');
    try {
        eqP($service->customer($host,7)['credentials_reset_available'],true);
        $result=$service->resetCredentials($host,7);
        eqP($result,['host_id'=>(int)$host,'reset'=>true]);
        eqP($gateway->resetCalls,1); eqP($gateway->currentCalls,0);
        $new=$service->customer($host,7,true)['credentials'];
        eqP($new,['username'=>'ResetUser9','password'=>'ResetPass9']);
        if (hash_equals($old['password'],$new['password'])) { throw new RuntimeException('Password did not rotate'); }
        $cipher=Db::name('module_ipipd_delivery')->where('host_id',$host)->value('credentials');
        eqP(strpos($cipher,'g1.')===0,true);
        eqP(strpos($cipher,$new['password'])===false,true);
        eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$host)->count(),$deliveries);
        eqP((int)Db::name('module_ipipd_operation')->where('host_id',$host)->count(),$operations);
        eqP(Db::name('module_ipipd_operation')->where('host_id',$host)->value('state'),'delivered');
        eqP(Db::name('order')->where('id',$order)->value('status'),'Paid');
    } finally { putenv('IPIPD_CREDENTIAL_RESET_ENABLED'); }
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
    eqP($api->currentCredentials('PX1'),['username'=>'ResetUser9','password'=>'ResetPass9']);
    eqP(parse_url($calls[0][0],PHP_URL_PATH),'/openapi/v2/static/instances/update-credentials');
    eqP(json_decode($calls[0][2],true),['proxyIds'=>['PX1'],'random'=>true]);
    eqP(parse_url($calls[1][0],PHP_URL_PATH),'/openapi/v2/static/instances');
    eqP(json_decode($calls[1][2],true),['proxyIds'=>['PX1'],'current'=>0,'size'=>2]);
});
