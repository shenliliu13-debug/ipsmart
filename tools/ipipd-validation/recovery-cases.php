<?php
// Loaded by purchase-tests.php: isolated MySQL fixture and fake gateway only.
use think\facade\Db;
function heldRecoveryP($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); legacySnapshotP($h); payP($service,$o,$h); $service->step($h);
    $gateway->mutate=function ($r) { unset($r['instance']['autoRenew']); return $r; };
    pollsP($service,$clock,$h); eqP(stateP($h),'manual_review');
    $gateway->writes=false;
    return [$o,$h];
}
$test('R01: scoped sandbox recovery delivers existing order, records exception, retries are idempotent',function () use ($service,$gateway,$clock) {
    list($o,$h)=heldRecoveryP($service,$gateway,$clock);
    $before=(int)Db::name('fake_upstream')->count();
    eqP($service->recoverExisting($h,'fixture-admin','Authorized sandbox test; autoRenew remains unknown',true),'delivered');
    eqP(Db::name('host')->where('id',$h)->value('status'),'Active');
    $data=$service->customer($h,7,true); eqP($data['credentials']['password'],'fixture-only-proxy-password');
    eqP(isset($data['notice']),true);
    eqP($service->recoverExisting($h,'fixture-admin','Repeat same test',true),'delivered');
    eqP((int)Db::name('module_ipipd_recovery')->where('host_id',$h)->count(),1);
    eqP(Db::name('module_ipipd_recovery')->where('host_id',$h)->value('outcome'),'delivered');
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),1);
    eqP((int)Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),1);
    eqP((int)Db::name('fake_upstream')->count(),$before);
});
$test('R02: normal recovery remains strict; corrected evidence can later complete without exception',function () use ($service,$gateway,$clock) {
    list($o,$h)=heldRecoveryP($service,$gateway,$clock);
    eqP($service->recoverExisting($h,'fixture-admin','Recheck only'),'manual_review');
    eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->value('last_code'),'AUTORENEW_UNVERIFIED');
    $gateway->mutate=null;
    eqP($service->recoverExisting($h,'fixture-admin','Upstream now explicitly returns false'),'delivered');
    eqP(isset($service->customer($h,7)['notice']),false);
});
foreach (['null','true','wrong_order','wrong_proxy','wrong_city','invalid_ip','invalid_port','empty_password','expired'] as $kind) {
    $test('R03-'.$kind.': sandbox exception cannot bypass other validation',function () use ($service,$gateway,$clock,$kind) {
        list($o,$h)=heldRecoveryP($service,$gateway,$clock);
        $gateway->mutate=function ($r) use ($kind) {
            unset($r['instance']['autoRenew']);
            if ($kind==='null') { $r['instance']['autoRenew']=null; }
            if ($kind==='true') { $r['instance']['autoRenew']=true; }
            if ($kind==='wrong_order') { $r['order']['orderNo']='WRONG'; }
            if ($kind==='wrong_proxy') { $r['instance']['proxyId']='WRONG'; }
            if ($kind==='wrong_city') { $r['instance']['cityCode']='WRONG'; }
            if ($kind==='invalid_ip') { $r['instance']['ip']='invalid'; }
            if ($kind==='invalid_port') { $r['instance']['port']=0; }
            if ($kind==='empty_password') { $r['instance']['password']=''; }
            if ($kind==='expired') { $r['instance']['expiresAt']='1799999999000'; }
            return $r;
        };
        eqP($service->recoverExisting($h,'fixture-admin','Sandbox test',true),'manual_review');
        eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),0);
        eqP(Db::name('host')->where('id',$h)->value('status'),'Pending');
    });
}
$test('R04: production source rejects missing-field sandbox exception before lookup',function () use ($service,$gateway,$vault,$clock) {
    list($o,$h)=heldRecoveryP($service,$gateway,$clock);
    $prod=new class extends FakePurchaseGateway {
        public function fingerprint() { return hash('sha256',"https://api.ipipd.com\nfixture-app"); }
        public function lookup(array $s,$e,$n) { throw new LogicException('must not query'); }
    };
    $original=Db::name('server')->where('id',5)->value('url');
    Db::name('server')->where('id',5)->update(['url'=>'https://api.ipipd.com']);
    Db::name('module_ipipd_snapshot')->where('host_id',$h)->update(['fingerprint'=>$prod->fingerprint()]);
    try {
        rejectP(function () use ($prod,$vault,$clock,$h) { serviceP($prod,$vault,$clock)->recoverExisting($h,'fixture-admin','Sandbox exception requested',true); });
        eqP((int)Db::name('module_ipipd_recovery')->where('host_id',$h)->count(),0); eqP(stateP($h),'manual_review');
    } finally { Db::name('server')->where('id',5)->update(['url'=>$original]); }
});
$test('R05: recovery cannot consume ready task, reset attempts, or revive refunded order',function () use ($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h);
    rejectP(function () use ($service,$h) { $service->recoverExisting($h,'fixture-admin','No submitted order',true); }); eqP(stateP($h),'ready');
    list($o,$h)=heldRecoveryP($service,$gateway,$clock);
    Db::name('order')->where('id',$o)->update(['refund_amount'=>'20.00']);
    rejectP(function () use ($service,$h) { $service->recoverExisting($h,'fixture-admin','Refunded',true); }); eqP(stateP($h),'manual_review');
    eqP((int)Db::name('module_ipipd_recovery')->where('host_id',$h)->count(),0);
});
$test('R06: held lease prevents a concurrent recovery; one delivery and purchase remain',function () use ($service,$gateway,$clock) {
    list($o,$h)=heldRecoveryP($service,$gateway,$clock);
    $gateway->beforeReturn=function () use ($service,$h) {
        rejectP(function () use ($service,$h) { $service->recoverExisting($h,'fixture-admin','Concurrent',true); });
        $service->step($h);
    };
    eqP($service->recoverExisting($h,'fixture-admin','First worker',true),'delivered');
    eqP((int)Db::name('module_ipipd_recovery')->where('host_id',$h)->count(),1);
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),1);
});
$test('R07: read-only delivery gate exposes owned credentials without enabling purchase or worker',function () use ($service,$gateway,$clock) {
    list($o,$h)=heldRecoveryP($service,$gateway,$clock); $service->recoverExisting($h,'fixture-admin','Sandbox',true);
    putenv('IPIPD_DELIVERY_READ_ENABLED=1'); putenv('IPIPD_CREDENTIAL_KEY='.getenv('IPIPD_TEST_VAULT_KEY'));
    putenv('IPIPD_FULFILLMENT_ENABLED'); putenv('IPIPD_SALES_ENABLED'); putenv('IPIPD_PURCHASE_WRITES_ENABLED');
    try {
        eqP(\server\ipipd\logic\PurchaseRuntime::enabled(),false);
        $reader=\server\ipipd\logic\PurchaseRuntime::reader();
        eqP($reader->customer($h,7,true)['credentials_available'],true);
        rejectP(function () use ($reader,$h) { $reader->customer($h,8,true); });
        rejectP(function () use ($reader,$h) { $reader->recoverExisting($h,'fixture-admin','Read only',true); });
        rejectP(function () { \server\ipipd\logic\PurchaseRuntime::service(); });
        eqP((new \server\ipipd\Ipipd())->cartCalculatePrice([])['status'],400);
    } finally { putenv('IPIPD_DELIVERY_READ_ENABLED'); putenv('IPIPD_CREDENTIAL_KEY'); }
});
$test('R08: recovery delivery failure rolls back host, credentials and event together',function () use ($service,$gateway,$clock,$pdo) {
    list($o,$h)=heldRecoveryP($service,$gateway,$clock);
    $pdo->exec("CREATE TRIGGER fixture_recovery_fail BEFORE INSERT ON fixture_module_ipipd_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
    try {
        eqP($service->recoverExisting($h,'fixture-admin','Failure fixture',true),'uncertain');
        eqP(Db::name('host')->where('id',$h)->value('status'),'Pending');
        eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),0);
        eqP((int)Db::name('module_ipipd_outbox')->where('host_id',$h)->count(),0);
        eqP((int)Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),1);
    } finally { $pdo->exec('DROP TRIGGER fixture_recovery_fail'); }
});
$test('R09: web recovery action stays strict, succeeds after corrected evidence, repeats without delivery or procurement',function () use ($service,$gateway,$clock) {
    list($o,$h)=heldRecoveryP($service,$gateway,$clock);
    $factory=function()use($service){return $service;};
    $body=['reason'=>'Verified existing order through admin recovery','confirm'=>true];
    $count=(int)Db::name('fake_upstream')->count();
    $r=\server\ipipd\logic\RecoveryAction::execute(1,$h,$body,$factory); eqP($r['state'],'manual_review');
    eqP(Db::name('module_ipipd_recovery')->where('host_id',$h)->value('sandbox_missing_autorenew'),0);
    $gateway->mutate=null;
    $r=\server\ipipd\logic\RecoveryAction::execute(1,$h,$body,$factory); eqP($r['state'],'delivered');
    $auditCount=(int)Db::name('module_ipipd_recovery')->where('host_id',$h)->count();
    eqP(\server\ipipd\logic\RecoveryAction::execute(1,$h,$body,$factory)['state'],'delivered');
    eqP((int)Db::name('module_ipipd_recovery')->where('host_id',$h)->count(),$auditCount);
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),1);
    eqP((int)Db::name('module_ipipd_outbox')->where('host_id',$h)->count(),1);
    eqP((int)Db::name('fake_upstream')->count(),$count);
    eqP(Db::name('host')->where('id',$h)->value('status'),'Active');
});
