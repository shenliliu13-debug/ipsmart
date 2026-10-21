<?php
// New-purchase policy tests: actual PurchaseService + MySQL, fake upstream only.
use think\facade\Db;
use server\ipipd\logic\PurchaseService;
$test('A01: new snapshot freezes policy; recapture never upgrades an existing legacy intent',function()use($service){
    list($o,$h)=fixtureP($service);
    $s=json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);
    eqP($s['field_policy'],PurchaseService::FIELD_POLICY);
    legacySnapshotP($h);$before=Db::name('module_ipipd_snapshot')->where('host_id',$h)->find();
    $service->capture($h,'CNY');eqP(Db::name('module_ipipd_snapshot')->where('host_id',$h)->find(),$before);
});
foreach(['missing','false','embedded_false','embedded_isp'] as $kind){
    $test('A02-'.$kind.': new policy delivers automatically without recovery and replays once',function()use($service,$gateway,$clock,$kind){
        list($o,$h)=fixtureP($service);payP($service,$o,$h);$before=(int)Db::name('fake_upstream')->count();$service->step($h);
        $gateway->mutate=function($r)use($kind){
            if($kind!=='false')unset($r['instance']['autoRenew']);
            if($kind==='embedded_false')$r['order']['instances'][0]['autoRenew']=false;
            if($kind==='embedded_isp'){$r['order']['instances'][0]['ispType']=2;unset($r['instance']['ispType']);}
            return $r;
        };
        pollsP($service,$clock,$h);eqP(stateP($h),'delivered');
        $service->paid($o);pollsP($service,$clock,$h);
        eqP((int)Db::name('fake_upstream')->count(),$before+1);
        eqP((int)Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),1);
        eqP((int)Db::name('module_ipipd_recovery')->where('host_id',$h)->count(),0);
        eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),1);
        eqP(Db::name('host')->where('id',$h)->value('status'),'Active');
    });
}
foreach(['true','null','string_false','zero','embedded_true','embedded_null','conflict','wrong_order','wrong_proxy','wrong_city','wrong_country','missing_isp','conflicting_isp','invalid_ip','invalid_port','empty_password','expired'] as $kind){
    $test('A03-'.$kind.': confirmed defaults never bypass explicit conflicts or delivery integrity',function()use($service,$gateway,$clock,$kind){
        list($o,$h)=fixtureP($service);payP($service,$o,$h);$service->step($h);
        $gateway->mutate=function($r)use($kind){
            unset($r['instance']['autoRenew']);
            if($kind==='true')$r['instance']['autoRenew']=true;
            if($kind==='null')$r['instance']['autoRenew']=null;
            if($kind==='string_false')$r['instance']['autoRenew']='false';
            if($kind==='zero')$r['instance']['autoRenew']=0;
            if($kind==='embedded_true')$r['order']['instances'][0]['autoRenew']=true;
            if($kind==='embedded_null')$r['order']['instances'][0]['autoRenew']=null;
            if($kind==='conflict'){$r['instance']['autoRenew']=false;$r['order']['instances'][0]['autoRenew']=true;}
            if($kind==='wrong_order')$r['order']['orderNo']='WRONG';
            if($kind==='wrong_proxy')$r['instance']['proxyId']='WRONG';
            if($kind==='wrong_city')$r['instance']['cityCode']='WRONG';
            if($kind==='wrong_country')$r['instance']['countryCode']='WRONG';
            if($kind==='missing_isp')unset($r['instance']['ispType']);
            if($kind==='conflicting_isp')$r['order']['instances'][0]['ispType']=1;
            if($kind==='invalid_ip')$r['instance']['ip']='invalid';
            if($kind==='invalid_port')$r['instance']['port']=0;
            if($kind==='empty_password')$r['instance']['password']='';
            if($kind==='expired')$r['instance']['expiresAt']='1799999999000';
            return $r;
        };
        pollsP($service,$clock,$h);eqP(stateP($h),'manual_review');
        eqP(Db::name('host')->where('id',$h)->value('status'),'Pending');
        eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),0);
    });
}
foreach(['legacy','unknown','null'] as $kind){
    $test('A04-'.$kind.': missing or unrecognized policy keeps strict missing-field behavior',function()use($service,$gateway,$clock,$kind){
        list($o,$h)=fixtureP($service);legacySnapshotP($h);
        if($kind!=='legacy'){
            $s=json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);$s['field_policy']=$kind==='null'?null:'unknown-version';
            Db::name('module_ipipd_snapshot')->where('host_id',$h)->update(['payload'=>json_encode($s)]);
        }
        payP($service,$o,$h);$service->step($h);
        $gateway->mutate=function($r){unset($r['instance']['autoRenew']);return $r;};
        pollsP($service,$clock,$h);eqP(stateP($h),'manual_review');
        eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->value('last_code'),'AUTORENEW_UNVERIFIED');
    });
}
