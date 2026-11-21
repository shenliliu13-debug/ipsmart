<?php
// Real native billing + RenewalService in the dedicated MySQL fixture. NEVER live HTTP.
use think\facade\Db;
use server\ipipd\logic\RenewalService;
use server\ipipd\lib\RenewalRules;
\server\ipipd\logic\RenewalSchema::install();
if (!Db::query("SHOW TABLES LIKE 'fixture_plugin'")) {
    $sql=file_get_contents(dirname(__DIR__,2).'/public/install/idcsmart.sql');
    preg_match('/CREATE TABLE `idcsmart_plugin` \(.*?\) ENGINE=[^;]+;/s',$sql,$match);
    Db::execute(str_replace('`idcsmart_plugin`','`fixture_plugin`',$match[0]));
}
if (!Db::query("SHOW TABLES LIKE 'fixture_addon_idcsmart_renew'")) {
    Db::execute("CREATE TABLE fixture_addon_idcsmart_renew (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL DEFAULT 0,
        host_id INT UNSIGNED NOT NULL DEFAULT 0,
        new_billing_cycle VARCHAR(255) NOT NULL DEFAULT '',
        new_billing_cycle_time INT UNSIGNED NOT NULL DEFAULT 0,
        new_billing_cycle_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        status ENUM('Completed','Pending') NOT NULL DEFAULT 'Pending',
        create_time INT UNSIGNED NOT NULL DEFAULT 0,
        base_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        client_level_discount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        is_continuous_renew TINYINT(1) NOT NULL DEFAULT 0,
        natural_month_due_time INT UNSIGNED NOT NULL DEFAULT 0,
        KEY host_id(host_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
class FakeRenewalGateway implements \server\ipipd\lib\RenewalGateway {
    public $calls=0,$lost=false,$conflict=false,$failure=false,$preflightFail=false,$preflightUnavailable=false,$callback=null,$empty=false,$writes=true,$orders=[];
    public function fingerprint(){return hash('sha256',"https://api-sandbox.ipipd.com\nfixture-app");}
    public function canSubmit(){return $this->writes;}
    public function preflight(array $s){if($this->preflightUnavailable)throw new RuntimeException('upstream unavailable');if($this->preflightFail)throw new UnexpectedValueException('unknown autoRenew');}
    public function renew(array $s,$external){
        if(!$this->writes)throw new DomainException('disabled');$this->calls++;
        $number='RENEW'.bin2hex(random_bytes(8));
        $this->orders[$external]=['order'=>['orderNo'=>$number,'externalOrderNo'=>$external,'type'=>2,'quantity'=>1,'days'=>$s['days'],
            'currency'=>$s['currency'],'status'=>3,'instances'=>[['proxyId'=>$s['proxy_id']]]],
            'instance'=>array_merge($s['resource'],['proxyId'=>$s['proxy_id'],'status'=>2,'autoRenew'=>false,'ip'=>$s['ip'],'port'=>$s['port'],
                'expiresAt'=>(string)($s['expected_expiry']*1000)])];
        if($this->lost)throw new RuntimeException('lost response');return $number;
    }
    public function lookupRenewal(array $s,$e,$number){
        if($this->empty)return null;$r=$this->orders[$e]??null;
        if($r && $this->failure)$r['order']['status']=4;
        if($r && $this->conflict)$r['instance']['proxyId']='wrong';
        if($this->callback)call_user_func($this->callback);return $r;
    }
}
function renewFixtureP($purchase,$purchaseGateway,$clock){
    $purchaseGateway->writes=true;$purchaseGateway->mutate=null;$purchaseGateway->beforeReturn=null;
    list($o,$h)=fixtureP($purchase);payP($purchase,$o,$h);$purchase->step($h);pollsP($purchase,$clock,$h);eqP(stateP($h),'delivered');
    $g=new FakeRenewalGateway();$s=new RenewalService(function()use($g){return $g;},function()use($clock){return $clock->now;});
    return [$s,$g,$h];
}
function renewKeyP(){ $h=bin2hex(random_bytes(16));return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20); }
function renewStateP($id){return Db::name('module_ipipd_renewal')->where('id',$id)->value('state');}
function renewPaidP($s,$r){Db::name('order')->where('id',$r['order_id'])->update(['status'=>'Paid','amount_unpaid'=>'0.00']);$s->paid($r['order_id']);}
$test('Y01: native unpaid renewal bill freezes price without extending expiry or calling upstream write',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$old=Db::name('host')->where('id',$h)->value('due_time');
    $key=renewKeyP();$r=$s->create($h,7,30,$key,'20.00');
    eqP(Db::name('order')->where('id',$r['order_id'])->value('status'),'Unpaid');eqP(renewStateP($r['id']),'unpaid');
    eqP(Db::name('order_item')->where('order_id',$r['order_id'])->value('type'),'ipipd_renew');
    eqP(Db::name('host')->where('id',$h)->value('due_time'),$old);eqP($g->calls,0);
    eqP($s->create($h,7,30,$key,'20.00')['order_id'],$r['order_id']);eqP($s->create($h,7,30,renewKeyP(),'20.00')['order_id'],$r['order_id']);
    $s->paid($r['order_id']);$s->step($r['id']);eqP($g->calls,0);eqP(renewStateP($r['id']),'unpaid');
});
$test('Y02: native payment hook queues once; upstream confirmed expiry commits once',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');$old=Db::name('host')->where('id',$h)->value('due_time');
    $GLOBALS['ipipd_native_renewal_service']=$s;$GLOBALS['ipipd_native_notices']=[];
    try {
        Db::name('order')->where('id',$r['order_id'])->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        (new \app\common\model\OrderModel())->processPaidOrder($r['order_id']);
        eqP(renewStateP($r['id']),'ready');eqP(Db::name('host')->where('id',$h)->value('due_time'),$old);
        eqP(in_array('host_renew',$GLOBALS['ipipd_native_notices']),false);
        $s->step($r['id']);$s->step($r['id']);eqP($g->calls,1);eqP(Db::name('host')->where('id',$h)->value('due_time'),$old);
        $clock->now+=200;$s->step($r['id']);$s->step($r['id']);
        eqP(renewStateP($r['id']),'delivered');eqP((int)Db::name('host')->where('id',$h)->value('due_time'),(int)$old+2592000);
        eqP(Db::name('module_ipipd_renewal')->where('id',$r['id'])->value('notice_state'),'pending');
        eqP(Db::name('module_ipipd_delivery')->where('host_id',$h)->value('expires_at'),Db::name('host')->where('id',$h)->value('due_time'));
        (new \app\common\model\OrderModel())->processPaidOrder($r['order_id']);$s->step($r['id']);eqP($g->calls,1);
        $second=$s->create($h,7,60,renewKeyP(),'38.00');renewPaidP($s,$second);$s->step($second['id']);$clock->now+=200;$s->step($second['id']);
        eqP(renewStateP($second['id']),'delivered');eqP($g->calls,2);eqP((int)Db::name('host')->where('id',$h)->value('due_time'),(int)$old+7776000);
    }finally{unset($GLOBALS['ipipd_native_renewal_service']);}
});
$test('Y03: lost submit response is reconciled by external number without second write',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');renewPaidP($s,$r);$g->lost=true;$s->step($r['id']);eqP(renewStateP($r['id']),'uncertain');
    $clock->now+=200;$s->step($r['id']);eqP(renewStateP($r['id']),'delivered');eqP($g->calls,1);
});
foreach(['failure','conflict','missing','refund','lease','rollback'] as $kind){
    $test('Y04-'.$kind.': uncertain/failed/conflicting evidence never extends local expiry',function()use($service,$gateway,$clock,$kind,$pdo){
        list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');renewPaidP($s,$r);$old=Db::name('host')->where('id',$h)->value('due_time');$s->step($r['id']);
        if($kind==='failure')$g->failure=true;if($kind==='conflict')$g->conflict=true;if($kind==='missing')$g->empty=true;
        if($kind==='refund')Db::name('order')->where('id',$r['order_id'])->update(['refund_amount'=>'20.00']);
        if($kind==='lease')$g->callback=function()use($r){Db::name('module_ipipd_renewal')->where('id',$r['id'])->update(['lease_token'=>'revoked']);};
        if($kind==='rollback')$pdo->exec("CREATE TRIGGER fixture_renew_fail BEFORE UPDATE ON fixture_host FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
        try{$clock->now+=200;$s->step($r['id']);eqP(Db::name('host')->where('id',$h)->value('due_time'),$old);eqP(Db::name('module_ipipd_delivery')->where('host_id',$h)->value('expires_at'),$old);eqP($g->calls,1);}
        finally{if($kind==='rollback')$pdo->exec('DROP TRIGGER fixture_renew_fail');}
        eqP(renewStateP($r['id'])==='delivered',false);
    });
}
$test('Y05: ownership and repricing reject bills while upstream preflight is deferred',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$count=(int)Db::name('order')->count();
    rejectP(function()use($s,$h){$s->create($h,8,30,renewKeyP(),'20.00');});
    rejectP(function()use($s,$h){$s->create($h,7,30,renewKeyP(),'0.01');});
    $g->preflightFail=true;$g->writes=false;
    $r=$s->create($h,7,30,renewKeyP(),'20.00');
    eqP((int)Db::name('order')->count(),$count+1);eqP($g->calls,0);eqP(renewStateP($r['id']),'unpaid');
    eqP($s->beforePay($r['order_id']),null);
});
$test('Y06: valid renewal can be paid while upstream writes are closed; tampering still fails closed',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');
    $g->writes=false;eqP($s->beforePay($r['order_id']),null);
    Db::name('order')->where('id',$r['order_id'])->update(['amount'=>'0.01','amount_unpaid'=>'0.01']);
    rejectP(function()use($s,$r){$s->beforePay($r['order_id']);});renewPaidP($s,$r);eqP(renewStateP($r['id']),'manual_review');$s->step($r['id']);eqP($g->calls,0);
});
$test('Y07: polling worker repairs missed paid hook independently of customer visits',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');
    Db::name('order')->where('id',$r['order_id'])->update(['status'=>'Paid','amount_unpaid'=>'0.00']);$s->tick();eqP($g->calls,1);
    $clock->now+=200;$s->tick();eqP(renewStateP($r['id']),'delivered');
});
$test('Y08: real native credit payment succeeds during upstream outage and queues after payment',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');
    putenv('IPIPD_RENEWAL_ENABLED');putenv('IPIPD_RENEWAL_WRITES_ENABLED');
    Db::name('client')->where('id',7)->update(['credit'=>'99.00']);
    $before=Db::name('client')->where('id',7)->value('credit');
    $GLOBALS['ipipd_fixture_credit_enabled']=true;
    try {
        $payment=(new \app\common\model\OrderTmpModel())->pay(['id'=>$r['order_id'],'gateway'=>'credit']);
        eqP($payment['status'],200,$payment['msg'] ?? '');eqP($payment['code'],'Paid');
        eqP(Db::name('client')->where('id',7)->value('credit'),bcsub($before,'20.00',2));
        eqP(Db::name('order')->where('id',$r['order_id'])->value('status'),'Paid');eqP($g->calls,0);
        $s->paid($r['order_id']);eqP(renewStateP($r['id']),'ready');
    } finally { unset($GLOBALS['ipipd_fixture_credit_enabled']); }
});
$test('Y08A: transient preflight failure keeps a paid renewal ready for retry',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');renewPaidP($s,$r);
    $g->preflightUnavailable=true;$s->step($r['id']);
    eqP(renewStateP($r['id']),'ready');eqP($g->calls,0);
    eqP(Db::name('module_ipipd_renewal')->where('id',$r['id'])->value('last_code'),'SOURCE_CHECK_PENDING');
    $g->preflightUnavailable=false;$clock->now+=301;$s->step($r['id']);
    eqP(renewStateP($r['id']),'processing');eqP($g->calls,1);
});
$test('Y09: renewal API signs one async single-instance write; default write gate blocks transport',function(){
    $calls=[];$post=function($u,$h,$b)use(&$calls){$calls[]=[$u,$h,$b];return ['status'=>200,'body'=>'{"success":true,"code":"SUCCESS","data":{"orderNo":"RENEW1"}}'];};
    $q=['proxy_id'=>'PROXY1','days'=>30,'currency'=>'CNY'];
    $api=new \server\ipipd\lib\RenewalApi('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',false,$post);
    rejectP(function()use($api,$q){$api->renew($q,'EXT1');});eqP(count($calls),0);
    $api=new \server\ipipd\lib\RenewalApi('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',true,$post,null,function(){return 1800000000;},function(){return '12345678-1234-4123-8123-123456789abc';});
    eqP($api->renew($q,'EXT1'),'RENEW1');eqP(count($calls),1);
    eqP(json_decode($calls[0][2],true),['proxyIds'=>['PROXY1'],'days'=>30,'currency'=>'CNY','orderNo'=>'EXT1','sync'=>false]);
    eqP($calls[0][1][5],'X-API-Signature: '.hash_hmac('sha256','POST/openapi/v2/static/instances/renew180000000012345678-1234-4123-8123-123456789abc'.$calls[0][2],'fixture-secret'));
});
$test('Y10: strict renewal evidence rejects missing autoRenew/ISP, wrong expiry, proxy and partial orders',function(){
    $s=['proxy_id'=>'P1','resource'=>['countryCode'=>'US','cityCode'=>'SFO','ispType'=>2],'ip'=>'192.0.2.1','port'=>1234,'expected_expiry'=>1802592000,'days'=>30,'currency'=>'CNY'];
    $i=array_merge($s['resource'],['proxyId'=>'P1','status'=>2,'autoRenew'=>false,'ip'=>$s['ip'],'port'=>1234,'expiresAt'=>'1802592000123']);
    $o=['externalOrderNo'=>'EXT1','orderNo'=>'R1','type'=>2,'quantity'=>1,'days'=>30,'currency'=>'CNY','status'=>3,'instances'=>[['proxyId'=>'P1']]];
    eqP(RenewalRules::outcome($s,['order'=>$o,'instance'=>$i],'EXT1','R1'),'delivered');
    foreach(['autoRenew','ispType','expiresAt','proxyId','port'] as $field){$bad=$i;unset($bad[$field]);rejectP(function()use($s,$o,$bad){RenewalRules::outcome($s,['order'=>$o,'instance'=>$bad],'EXT1','R1');});}
    foreach([true,null,0,'false'] as $v){$bad=$i;$bad['autoRenew']=$v;rejectP(function()use($s,$bad){RenewalRules::instance($s,$bad,$s['expected_expiry']);});}
    foreach(['days'=>60,'type'=>1,'quantity'=>2,'currency'=>'USD','status'=>6,'instances'=>[]] as $k=>$v){$bad=$o;$bad[$k]=$v;rejectP(function()use($s,$i,$bad){RenewalRules::outcome($s,['order'=>$bad,'instance'=>$i],'EXT1','R1');});}
});
$test('Y11: renewal lookup queries existing proxy and rejects duplicate pages',function(){
    $calls=[];$duplicate=false;
    $post=function($u,$h,$b)use(&$calls,&$duplicate){$calls[]=[$u,json_decode($b,true)];$instance=substr($u,-10)==='/instances';
        $row=$instance?['proxyId'=>'P1']:['orderNo'=>'R1','externalOrderNo'=>'EXT1','status'=>3];
        return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>['total'=>$duplicate?2:1,'current'=>0,'size'=>2,'records'=>$duplicate?[$row,$row]:[$row]]])];};
    $api=new \server\ipipd\lib\RenewalApi('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',false,$post);
    $api->lookupRenewal(['proxy_id'=>'P1'],'EXT1','R1');eqP($calls[1][1],['proxyIds'=>['P1'],'current'=>0,'size'=>2]);
    $duplicate=true;rejectP(function()use($api){$api->lookupRenewal(['proxy_id'=>'P1'],'EXT1','R1');});eqP(count($calls),3);
});
$test('Y12A: manual renewal discount is accepted above the frozen cost floor and rejected below it',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);
    $productId=(int)Db::name('host')->where('id',$h)->value('product_id');
    $old=Db::name('module_ipipd_product')->where('product_id',$productId)->value('prices');
    $product=Db::name('product')->where('id',$productId)->find();
    try{
        Db::name('product')->where('id',$productId)->update(['price'=>'20.00','cycle'=>'30 天']);
        Db::name('module_ipipd_product')->where('product_id',$productId)
            ->update(['prices'=>json_encode([30=>'10.00',60=>'20.00',90=>'30.00'])]);
        $r=$s->create($h,7,30,renewKeyP(),'20.00');
        $item=Db::name('order_item')->where('order_id',$r['order_id'])->where('type','ipipd_renew')->find();
        $manual=Db::name('order_item')->insertGetId(['order_id'=>$r['order_id'],'client_id'=>7,'host_id'=>$h,
            'product_id'=>$item['product_id'],'type'=>'manual','rel_id'=>0,'amount'=>'-10.01',
            'description'=>'fixture excessive renewal discount','create_time'=>time()]);
        Db::name('order')->where('id',$r['order_id'])->update(['amount'=>'9.99','amount_unpaid'=>'9.99']);
        rejectP(function()use($s,$r){$s->beforePay($r['order_id']);});
        Db::name('order_item')->where('id',$manual)->update(['amount'=>'-5.00']);
        Db::name('order')->where('id',$r['order_id'])->update(['amount'=>'15.00','amount_unpaid'=>'15.00']);
        eqP($s->beforePay($r['order_id']),null);
        Db::name('order')->where('id',$r['order_id'])->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        $s->paid($r['order_id']);eqP(renewStateP($r['id']),'ready');
    }finally{
        Db::name('product')->where('id',$productId)->update(['price'=>$product['price'],'cycle'=>$product['cycle']]);
        Db::name('module_ipipd_product')->where('product_id',$productId)->update(['prices'=>$old]);
    }
});
$test('Y12: API preflight requires account currency and explicit disabled auto-renew before billing',function(){
    $q=['proxy_id'=>'P1','resource'=>['countryCode'=>'US','cityCode'=>'SFO','ispType'=>2],'ip'=>'192.0.2.1','port'=>1234,'before_expiry'=>1800000000,'currency'=>'CNY'];
    $i=array_merge($q['resource'],['proxyId'=>'P1','status'=>2,'autoRenew'=>false,'ip'=>$q['ip'],'port'=>1234,'expiresAt'=>'1800000000779']);$currency='CNY';$calls=0;
    $get=function()use(&$currency){return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>['userId'=>1,'currency'=>$currency,'status'=>'ACTIVE']])];};
    $post=function($u)use(&$i,&$calls){if(substr($u,-10)!=='/instances')throw new RuntimeException('unexpected write');$calls++;return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>['total'=>1,'current'=>0,'size'=>2,'records'=>[$i]]])];};
    $api=new \server\ipipd\lib\RenewalApi('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',false,$post,$get);
    $api->preflight($q);eqP($calls,1);unset($i['autoRenew']);rejectP(function()use($api,$q){$api->preflight($q);});eqP($calls,2);
    $currency='USD';rejectP(function()use($api,$q){$api->preflight($q);});eqP($calls,2);
});
$test('Y13: renewal success notice only after confirmed expiry, no duplicate or uncertain retry',function()use($service,$gateway,$clock){
    Db::name('module_ipipd_renewal')->where('notice_state','pending')->update(['notice_state'=>'fixture_skipped']);
    $notifier=new \server\ipipd\logic\RenewalNotifier();$calls=0;
    foreach([false,true] as $lost){
        list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);$r=$s->create($h,7,30,renewKeyP(),'20.00');renewPaidP($s,$r);
        $sender=function($event)use(&$calls,$lost,$r){eqP((int)$event['order_id'],$r['order_id']);eqP($event['state'],'delivered');$calls++;if($lost)throw new RuntimeException('lost notice receipt');return 'queued';};
        $before=$calls;$notifier->dispatch($sender);eqP($calls,$before);$s->step($r['id']);$clock->now+=200;$s->step($r['id']);
        $notifier->dispatch($sender);$notifier->dispatch($sender);eqP($calls,$before+1);
        eqP(Db::name('module_ipipd_renewal')->where('id',$r['id'])->value('notice_state'),$lost?'uncertain':'queued');
    }
});
$test('Y14: confirmed field defaults are versioned; omissions pass, explicit contradictions and other omissions fail',function()use($service,$gateway,$clock){
    list($svc,$g,$h)=renewFixtureP($service,$gateway,$clock);$s=$svc->quote($h,7,30);
    eqP($s['field_policy'],RenewalRules::FIELD_POLICY);
    $i=['proxyId'=>$s['proxy_id'],'status'=>2,'ip'=>$s['ip'],'port'=>$s['port'],'countryCode'=>$s['resource']['countryCode'],
        'cityCode'=>$s['resource']['cityCode'],'expiresAt'=>(string)($s['before_expiry']*1000)];
    RenewalRules::instance($s,$i,$s['before_expiry']);
    foreach(['autoRenew'=>[true,null,0,'false'],'ispType'=>[null,'2',99]] as $field=>$values){foreach($values as $v){$bad=$i;$bad[$field]=$v;rejectP(function()use($s,$bad){RenewalRules::instance($s,$bad,$s['before_expiry']);});}}
    foreach(['proxyId','ip','port','countryCode','cityCode','expiresAt'] as $field){$bad=$i;unset($bad[$field]);rejectP(function()use($s,$bad){RenewalRules::instance($s,$bad,$s['before_expiry']);});}
    $legacy=$s;unset($legacy['field_policy']);rejectP(function()use($legacy,$i){RenewalRules::instance($legacy,$i,$legacy['before_expiry']);});
    $bad=$s;unset($bad['resource']['ispType']);rejectP(function()use($bad,$i){RenewalRules::instance($bad,$i,$bad['before_expiry']);});
    $r=$svc->create($h,7,30,renewKeyP(),'20.00');renewPaidP($svc,$r);$svc->step($r['id']);
    foreach($g->orders as &$order){unset($order['instance']['autoRenew'],$order['instance']['ispType']);}unset($order);
    $clock->now+=200;$svc->step($r['id']);eqP(renewStateP($r['id']),'delivered');eqP($g->calls,1);
});
$test('Y15: paid native renewal is adopted without creating another bill and submits upstream once',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);
    $old=(int)Db::name('host')->where('id',$h)->value('due_time');
    $expected=$old+2592000;
    Db::name('host')->where('id',$h)->update([
        'due_time'=>$expected,
        'billing_cycle_time'=>2592000,
        'billing_cycle_name'=>'30 天',
    ]);
    $order=seedP('order',['client_id'=>7,'status'=>'Paid','amount'=>'20.00','amount_unpaid'=>'0.00','type'=>'renew']);
    $native=seedP('addon_idcsmart_renew',[
        'client_id'=>7,'host_id'=>$h,'new_billing_cycle'=>'30 天','new_billing_cycle_time'=>2592000,
        'new_billing_cycle_amount'=>'20.00','status'=>'Completed','create_time'=>$clock->now,'base_price'=>'20.00'
    ]);
    $item=seedP('order_item',[
        'order_id'=>$order,'client_id'=>7,'host_id'=>$h,'product_id'=>5,'type'=>'renew',
        'rel_id'=>$native,'amount'=>'20.00','description'=>'native renewal'
    ]);
    $orders=(int)Db::name('order')->count();
    $row=$s->adoptNative($h,$order);
    eqP(renewStateP($row['id']),'ready');
    eqP((int)Db::name('order')->count(),$orders);
    eqP((int)Db::name('module_ipipd_renewal')->where('id',$row['id'])->value('item_id'),(int)$item);
    $s->step($row['id']);eqP($g->calls,1);eqP(renewStateP($row['id']),'processing');
    $clock->now+=200;$s->step($row['id']);
    eqP(renewStateP($row['id']),'delivered');
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->value('expires_at'),$expected);
    eqP((int)Db::name('host')->where('id',$h)->value('due_time'),$expected);
    eqP(Db::name('module_ipipd_renewal')->where('id',$row['id'])->value('notice_state'),'native');
    eqP($s->adoptNative($h,$order)['id'],$row['id']);eqP($g->calls,1);
});
$test('Y16: native renewal gets one route-aware cycle price for the current host',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);
    $result=(new \server\ipipd\Ipipd())->durationPrice(['host'=>['id'=>$h]]);
    eqP($result['status'],200,$result['msg'] ?? '');
    eqP(count($result['data']),1);
    eqP($result['data'][0]['duration'],2592000);
    eqP($result['data'][0]['billing_cycle'],'30 天');
    eqP($result['data'][0]['price'],'20.00');
});
$test('Y17: native renewal writes without the retired manual feature gate',function(){
    putenv('IPIPD_RENEWAL_ENABLED');putenv('IPIPD_RENEWAL_WRITES_ENABLED');
    eqP(\server\ipipd\logic\RenewalRuntime::writes(),false);
    rejectP(function(){\server\ipipd\logic\RenewalRuntime::service();});
    $runtime=\server\ipipd\logic\RenewalRuntime::nativeService();
    $property=(new ReflectionClass($runtime))->getProperty('factory');$property->setAccessible(true);
    $factory=$property->getValue($runtime);
    $native=$factory(5);
    eqP($native->canSubmit(),true);
});
$test('Y18: native pull reconciles an accepted paid renewal before comparing expiries',function()use($service,$gateway,$clock){
    list($s,$g,$h)=renewFixtureP($service,$gateway,$clock);
    $delivery=Db::name('module_ipipd_delivery')->where('host_id',$h)->find();
    $old=(int)$delivery['expires_at'];
    $expected=$old+2592000;
    Db::name('host')->where('id',$h)->update([
        'due_time'=>$expected,
        'billing_cycle_time'=>2592000,
        'billing_cycle_name'=>'30 天',
    ]);
    $order=seedP('order',['client_id'=>7,'status'=>'Paid','amount'=>'20.00','amount_unpaid'=>'0.00','type'=>'renew']);
    $native=seedP('addon_idcsmart_renew',[
        'client_id'=>7,'host_id'=>$h,'new_billing_cycle'=>'30 天','new_billing_cycle_time'=>2592000,
        'new_billing_cycle_amount'=>'20.00','status'=>'Completed','create_time'=>$clock->now,'base_price'=>'20.00'
    ]);
    $item=seedP('order_item',[
        'order_id'=>$order,'client_id'=>7,'host_id'=>$h,'product_id'=>5,'type'=>'renew',
        'rel_id'=>$native,'amount'=>'20.00','description'=>'native renewal'
    ]);
    $row=$s->adoptNative($h,$order);
    $s->step($row['id']);
    eqP($g->calls,1);
    eqP(renewStateP($row['id']),'processing');
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->value('expires_at'),$old);
    $gateway->inspectResult=[
        'proxyId'=>$delivery['proxy_id'],'status'=>2,'ip'=>$delivery['ip'],'port'=>(int)$delivery['port'],
        'username'=>'fixture-user','password'=>'fixture-only-proxy-password',
        'activatedAt'=>'1800000000000','expiresAt'=>(string)($old*1000),
    ];
    $pending=$service->syncExisting($h,'admin:1');
    eqP($pending['state'],'renewal_pending');
    eqP($pending['renewal_state'],'processing');
    Db::name('module_ipipd_renewal')->where('id',$row['id'])->update(['next_at'=>$clock->now+3600]);
    $reconciled=\server\ipipd\logic\RenewalRuntime::reconcileForHost($h,$s);
    eqP($reconciled['state'],'delivered');
    eqP($g->calls,1);
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->value('expires_at'),$expected);
    eqP((int)Db::name('host')->where('id',$h)->value('due_time'),$expected);
    $gateway->inspectResult['expiresAt']=(string)($expected*1000);
    $synced=$service->syncExisting($h,'admin:1');
    eqP($synced['state'],'delivered');
    eqP($g->calls,1);
    eqP(renewStateP($row['id']),'delivered');
    eqP((int)Db::name('module_ipipd_renewal')->where('host_id',$h)->count(),1);
});
