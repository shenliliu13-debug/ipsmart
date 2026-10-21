<?php
use think\facade\Db;
use server\ipipd\logic\UpstreamIdentifier;
$test('I01: accepted order populates native identifier before delivery',function () use ($service) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    $op=Db::name('module_ipipd_operation')->where('host_id',$h)->find();
    eqP(Db::name('host')->where('id',$h)->value('name'),$op['upstream_no']); eqP(stateP($h),'processing');
    eqP(Db::name('host')->where('id',$h)->value('status'),'Pending');
});
$test('I02: lost submit reply sets identifier only after verified lookup',function () use ($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); Db::name('host')->where('id',$h)->update(['name'=>'ser-original']);
    payP($service,$o,$h); $gateway->loseReply=true; $service->step($h);
    eqP(Db::name('host')->where('id',$h)->value('name'),'ser-original');
    pollsP($service,$clock,$h);
    eqP(Db::name('host')->where('id',$h)->value('name'),Db::name('module_ipipd_operation')->where('host_id',$h)->value('upstream_no')); eqP(stateP($h),'delivered');
});
$test('I03: administrator rename is preserved during polling and never used as upstream authority',function () use ($service,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    $number=Db::name('module_ipipd_operation')->where('host_id',$h)->value('upstream_no');
    Db::name('host')->where('id',$h)->update(['name'=>'operator-custom']);
    pollsP($service,$clock,$h); eqP(stateP($h),'delivered');
    eqP(Db::name('host')->where('id',$h)->value('name'),'operator-custom');
    eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->value('upstream_no'),$number);
});
$test('I04: explicit existing-host sync changes only name and is idempotent',function () use ($service,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h); pollsP($service,$clock,$h);
    Db::name('host')->where('id',$h)->update(['name'=>'ser-legacy']);
    $before=Db::name('host')->where('id',$h)->find(); $op=Db::name('module_ipipd_operation')->where('host_id',$h)->find();
    eqP(UpstreamIdentifier::sync($h,'ser-legacy'),true); eqP(UpstreamIdentifier::sync($h,'ser-legacy'),false);
    $after=Db::name('host')->where('id',$h)->find(); $before['name']=$op['upstream_no']; eqP($after,$before);
    eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->find(),$op);
});
$test('I05: backfill cannot overwrite concurrently edited name or unrelated module host',function () use ($service) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    Db::name('host')->where('id',$h)->update(['name'=>'edited']);
    rejectP(function () use ($h) { UpstreamIdentifier::sync($h,'old'); });
    Db::name('host')->where('id',$h)->update(['server_id'=>999]);
    rejectP(function () use ($h) { UpstreamIdentifier::sync($h,'edited'); });
    eqP(Db::name('host')->where('id',$h)->value('name'),'edited');
});
$test('I06: missing upstream number cannot replace native identifier',function () use ($service) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h);
    rejectP(function () use ($h) { UpstreamIdentifier::sync($h); });
    eqP(stateP($h),'ready');
});
