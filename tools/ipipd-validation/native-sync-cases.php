<?php
// Included by purchase-tests.php: real isolated MySQL, fake upstream only.
use think\facade\Db;
use server\ipipd\logic\NativeSyncResult;
class SyncFixtureGateway extends FakePurchaseGateway
{
    public $inspections=0,$change=null,$callback=null;
    public function inspect($proxy) {
        $this->inspections++;
        foreach (Db::name('fake_upstream')->select()->toArray() as $row) {
            $data=json_decode($row['response'],true);
            if ($data['instance']['proxyId']!==$proxy) continue;
            if ($this->callback) call_user_func($this->callback);
            return $this->change ? call_user_func($this->change,$data['instance']) : $data['instance'];
        }
        return null;
    }
}
function syncFixture($vault,$clock) {
    $g=new SyncFixtureGateway();$svc=serviceP($g,$vault,$clock);
    list($o,$h)=fixtureP($svc);payP($svc,$o,$h);$svc->step($h);
    $clock->now+=200;$svc->syncExisting($h,'admin:1');
    return [$svc,$g,$o,$h];
}
$test('S01 repeat native pull queries existing instance, preserves custom name, suspension, expiry and ciphertext',function()use($vault,$clock){
    list($svc,$g,$o,$h)=syncFixture($vault,$clock);
    Db::name('host')->where('id',$h)->update(['name'=>'my-custom-host','status'=>'Suspended']);
    $d=Db::name('module_ipipd_delivery')->where('host_id',$h)->find();
    $before=(int)Db::name('fake_upstream')->count();
    for($i=0;$i<2;$i++) {
        $res=NativeSyncResult::format($svc->syncExisting($h));eqP($res['status'],200);
        eqP(isset($res['data']['status']),false);eqP(isset($res['data']['due_time']),false);
        eqP(isset($res['data']['credentials']),false);eqP($res['data']['dedicate_ip'],$d['ip']);
    }
    eqP($g->inspections,2);
    $current=Db::name('host')->where('id',$h)->find();
    eqP($current['name'],'my-custom-host');eqP($current['status'],'Active');
    eqP(Db::name('module_ipipd_delivery')->where('host_id',$h)->find(),$d);eqP((int)Db::name('fake_upstream')->count(),$before);
});
foreach(['proxy','invalid_ip','invalid_port','status','malformed_expiry','timeout','concurrent_suspend','concurrent_delete'] as $kind) {
    $test('S02-'.$kind.' invalid or stale instance evidence never overwrites host',function()use($vault,$clock,$kind){
        list($svc,$g,$o,$h)=syncFixture($vault,$clock);$d=Db::name('module_ipipd_delivery')->where('host_id',$h)->find();
        $g->change=function($i)use($kind){
            if($kind==='proxy')$i['proxyId']='OTHER';if($kind==='invalid_ip')$i['ip']='not-an-ip';
            if($kind==='invalid_port')$i['port']=0;if($kind==='status')$i['status']=999;
            if($kind==='malformed_expiry')$i['expiresAt']='tomorrow';if($kind==='timeout')throw new RuntimeException('timeout');
            return $i;
        };
        if($kind==='concurrent_suspend')$g->callback=function()use($h){Db::name('host')->where('id',$h)->update(['status'=>'Suspended']);};
        if($kind==='concurrent_delete')$g->callback=function()use($h){Db::name('host')->where('id',$h)->update(['is_delete'=>1]);};
        rejectP(function()use($svc,$h){$svc->syncExisting($h);});eqP(Db::name('module_ipipd_delivery')->where('host_id',$h)->find(),$d);
    });
}
$test('S03 expiry anomaly remains visible after pull, not overwritten',function()use($vault,$clock){
    list($svc,$g,$o,$h)=syncFixture($vault,$clock);
    Db::name('host')->where('id',$h)->inc('due_time',30*86400)->update();
    $before=Db::name('host')->where('id',$h)->find();
    $r=$svc->syncExisting($h);eqP($r['state'],'expiry_mismatch');eqP(NativeSyncResult::format($r)['status'],400);
    eqP(Db::name('host')->where('id',$h)->find(),$before);
});
$test('S04 refunded pending order cannot be pulled or acquire a lease',function()use($service,$clock){
    list($o,$h)=fixtureP($service);payP($service,$o,$h);$service->step($h);$clock->now+=200;
    Db::name('order')->where('id',$o)->update(['refund_amount'=>'20.00']);
    $before=Db::name('module_ipipd_operation')->where('host_id',$h)->find();
    rejectP(function()use($service,$h){$service->syncExisting($h);});eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->find(),$before);
});
$test('S05 lost create reply recovered by native pull without second write and audited',function()use($service,$gateway,$clock){
    list($o,$h)=fixtureP($service);payP($service,$o,$h);$gateway->loseReply=true;$service->step($h);$clock->now+=200;
    $before=(int)Db::name('fake_upstream')->count();$r=$service->syncExisting($h,'admin:1');eqP($r['state'],'delivered');
    eqP((int)Db::name('fake_upstream')->count(),$before);
    $audit=Db::name('module_ipipd_recovery')->where('host_id',$h)->find();eqP($audit['actor'],'admin:1');eqP($audit['outcome'],'delivered');
});
$test('S06 pending, failed and unverified native pulls never return success',function(){
    foreach(['processing','uncertain','manual_review','failed_confirmed','renewal_pending','unknown'] as $state){
        $r=NativeSyncResult::format(['state'=>$state,'delivery'=>null]);eqP($r['status'],400);eqP(isset($r['data']),false);
    }
});
$test('S07 paid pending renewal is not masked by matching expiry',function()use($vault,$clock){
    list($svc,$g,$o,$h)=syncFixture($vault,$clock);
    seedP('module_ipipd_renewal',['host_id'=>$h,'order_id'=>$o,'external_no'=>'SYNC-TEST-'.$h,'state'=>'manual_review']);
    $r=$svc->syncExisting($h);eqP($r['state'],'renewal_pending');eqP(NativeSyncResult::format($r)['status'],400);
});
$test('S08 pull explains an unsubmitted order instead of treating its generated host name as an upstream number',function()use($service){
    list($o,$h)=fixtureP($service);Db::name('host')->where('id',$h)->update(['name'=>'ser123456789012']);
    payP($service,$o,$h);$before=(int)Db::name('fake_upstream')->count();
    $r=$service->syncExisting($h,'admin:1');
    eqP($r['state'],'not_submitted');eqP(NativeSyncResult::format($r)['status'],400);
    eqP((int)Db::name('fake_upstream')->count(),$before);
});
$test('S09 first administrator Open is not blocked by a transient pre-submit lookup',function()use($vault,$clock){
    $g=new class extends SyncFixtureGateway {
        public function lookup(array $snapshot,$external,$orderNo) { throw new RuntimeException('transient read failure'); }
    };
    $svc=serviceP($g,$vault,$clock);list($o,$h)=fixtureP($svc);payP($svc,$o,$h);
    Db::name('host')->where('id',$h)->update(['name'=>'ser123456789012']);
    $r=$svc->prepareNativeOpen($h);
    eqP($r['state'],'ready');eqP($r['last_code'],'');
});
$test('S10 native pull reconciles a submitted order after IDCsmart marks the host Failed',function()use($vault,$clock){
    $g=new SyncFixtureGateway();$svc=serviceP($g,$vault,$clock);
    list($o,$h)=fixtureP($svc);payP($svc,$o,$h);
    $op=Db::name('module_ipipd_operation')->where('host_id',$h)->find();
    $snapshot=json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);
    $number=$g->create($snapshot,$op['external_no']);
    Db::name('module_ipipd_operation')->where('host_id',$h)->update([
        'upstream_no'=>$number,'state'=>'uncertain','attempts'=>1,'polls'=>1,
        'lease_token'=>'','lease_until'=>0,'last_code'=>'LOOKUP_OR_LOCAL_FAILURE',
    ]);
    Db::name('host')->where('id',$h)->update(['name'=>$number,'status'=>'Failed']);
    $r=$svc->syncExisting($h,'admin:1');
    eqP($r['state'],'delivered');
    eqP(Db::name('host')->where('id',$h)->value('status'),'Active');
});
$test('S11 delivered pull copies changed upstream credentials and connection fields without a purchase',function()use($vault,$clock){
    list($svc,$g,$o,$h)=syncFixture($vault,$clock);
    $g->change=function($i){$i['username']='newuser123';$i['password']='newpass456';$i['ip']='192.0.2.77';$i['port']=8443;return $i;};
    $before=(int)Db::name('fake_upstream')->count();
    $r=$svc->syncExisting($h,'admin:1');eqP($r['state'],'delivered');
    $d=Db::name('module_ipipd_delivery')->where('host_id',$h)->find();
    $plain=$vault->open($d['credentials'],'ipipd:'.$h.':'.$d['server_id'].':'.$d['proxy_id']);
    eqP($d['ip'],'192.0.2.77');eqP((int)$d['port'],8443);
    eqP($plain['username'],'newuser123');eqP($plain['password'],'newpass456');
    $nativeAddition=Db::name('host_addition')->where('host_id',$h)->find();
    eqP($nativeAddition['username'],'newuser123');eqP((int)$nativeAddition['port'],8443);
    eqP(aes_password_decode($nativeAddition['password']),'newpass456');
    eqP(Db::name('host_ip')->where('host_id',$h)->value('dedicate_ip'),'192.0.2.77');
    eqP((int)Db::name('fake_upstream')->count(),$before);
});
$test('S12 delivered pull maps documented upstream statuses and leaves unknown status untouched',function()use($vault,$clock){
    foreach([1=>'Pending',3=>'Suspended',4=>'Failed',5=>'Failed'] as $upstream=>$local) {
        list($svc,$g,$o,$h)=syncFixture($vault,$clock);
        $g->change=function($i)use($upstream){$i['status']=$upstream;return $i;};
        $svc->syncExisting($h,'admin:1');
        eqP(Db::name('host')->where('id',$h)->value('status'),$local);
    }
});
$test('S13 legacy customer base_info branding is normalized without changing the instance identity',function()use($vault,$clock){
    list($svc,$g,$o,$h)=syncFixture($vault,$clock);
    $legacy='IPIPD 上游实例：proxy-123；到期时间：2027-01-19 11:50:33';
    $v29='实例编号：proxy-123；到期时间：2027-01-19 11:50:33';
    $clean='实例编号：proxy-123';
    Db::name('host')->where('id',$h)->update(['base_info'=>$legacy]);
    eqP(NativeSyncResult::scrubLegacyBaseInfo($h),true);
    eqP(Db::name('host')->where('id',$h)->value('base_info'),$clean);
    eqP(NativeSyncResult::scrubLegacyBaseInfo($h),false);
    Db::name('host')->where('id',$h)->update(['base_info'=>$v29]);
    eqP(NativeSyncResult::scrubLegacyBaseInfo($h),true);
    eqP(Db::name('host')->where('id',$h)->value('base_info'),$clean);
    Db::name('host')->where('id',$h)->update(['base_info'=>$v29]);
    eqP(NativeSyncResult::scrubAllLegacyBaseInfo()>=1,true);
    eqP(Db::name('host')->where('id',$h)->value('base_info'),$clean);
});
