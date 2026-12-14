<?php
// Included after purchase integration tests; real native CartModel/ModuleLogic, no application bootstrap.
require __DIR__.'/native-cart-fixtures.php';
require_once dirname(__DIR__,2).'/vendor/topthink/framework/src/helper.php';
\think\Container::getInstance()->instance('http',new class { public function getName() { return 'home'; } });
if (!defined('WEB_ROOT')) { define('WEB_ROOT',dirname(__DIR__,2).'/public/'); }
$sql=file_get_contents(dirname(__DIR__,2).'/public/install/idcsmart.sql');
foreach (['cart','upstream_product','self_defined_field','self_defined_field_link','self_defined_field_value','product_group'] as $table) {
    if (!preg_match('/CREATE TABLE `idcsmart_'.$table.'` \(.*?\) ENGINE=[^;]+;/s',$sql,$m)) { throw new RuntimeException('Missing native cart table DDL'); }
    \think\facade\Db::execute(str_replace('`idcsmart_'.$table.'`','`fixture_'.$table.'`',$m[0]));
}
$GLOBALS['ipipd_native_config']['currency_code']='CNY';
$GLOBALS['ipipd_native_config']['website_url']='http://127.0.0.1';
$GLOBALS['ipipd_cart_notices']=[];
function cartFixtureP() {
    \think\facade\Db::name('product')->where('id',5)->update(['hidden'=>0,'stock_control'=>1,'qty'=>10]);
    putenv('IPIPD_FULFILLMENT_ENABLED=1');
    putenv('IPIPD_CREDENTIAL_KEY='.getenv('IPIPD_TEST_VAULT_KEY'));
    putenv('IPIPD_PURCHASE_WRITES_ENABLED'); putenv('IPIPD_NOTIFICATIONS_ENABLED');
    $cart=new \app\home\model\CartModel(); $cart->clearCart([]); return $cart;
}
function cartCleanupP() {
    unset($GLOBALS['ipipd_cart_before_hook'],$GLOBALS['ipipd_cart_after_hook']);
    putenv('IPIPD_FULFILLMENT_ENABLED'); putenv('IPIPD_CREDENTIAL_KEY');
}
function cartInputP($days=30) { return ['product_id'=>5,'qty'=>1,'config_options'=>['days'=>$days]]; }
function countsCartP() {
    $counts=[];
    foreach (['order','host','order_item','module_ipipd_snapshot','module_ipipd_operation','fake_upstream'] as $table) {
        $counts[$table]=(int)\think\facade\Db::name($table)->count();
    }
    $counts['qty']=(int)\think\facade\Db::name('product')->where('id',5)->value('qty'); return $counts;
}
$test('G01: REAL native cart add and settle freeze the quote BEFORE any payment or item insert',function () use ($service) {
    $cart=cartFixtureP();
    try {
        $before=countsCartP(); $observed=0;
        $GLOBALS['ipipd_cart_after_hook']=function ($name,$params) use (&$observed) {
            if ($name!=='after_host_create') { return; }
            $snapshot=\think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$params['id'])->find();
            if (!$snapshot) { throw new RuntimeException('Pre-payment snapshot missing'); }
            eqP(\think\facade\Db::name('order')->where('id',$snapshot['order_id'])->value('status'),'Unpaid');
            eqP((int)\think\facade\Db::name('order_item')->where('host_id',$params['id'])->count(),0);
            $observed++;
        };
        eqP($cart->createCart(cartInputP(60))['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200,'settle '.($r['msg'] ?? '')); eqP($observed,1);
        eqP($r['data']['amount'],'38.00'); eqP(count($r['data']['host_ids']),1);
        $h=$r['data']['host_ids'][0]; $o=$r['data']['order_id'];
        $snapshot=\think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$h)->find(); $payload=json_decode($snapshot['payload'],true);
        eqP($payload['days'],60); eqP($payload['unit_price'],'38.00');
        eqP(\think\facade\Db::name('host')->where('id',$h)->value('status'),'Unpaid');
        eqP((int)\think\facade\Db::name('order_item')->where('host_id',$h)->count(),1);
        eqP(stateP($h),null); eqP((int)\think\facade\Db::name('fake_upstream')->count(),$before['fake_upstream']);
        rejectP(function () use ($service,$o) { $service->paid($o); });
    } finally { cartCleanupP(); }
});
$test('G02: snapshot insert failure rolls back native order, host, stock and persisted cart',function () use ($pdo) {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP())['status'],200); $before=countsCartP();
        $saved=\think\facade\Db::name('cart')->where('client_id',7)->value('data');
        $pdo->exec("CREATE TRIGGER fixture_cart_snapshot_fail BEFORE INSERT ON fixture_module_ipipd_snapshot FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture snapshot unavailable'");
        try { eqP($cart->settle([0])['status'],400); }
        finally { $pdo->exec('DROP TRIGGER fixture_cart_snapshot_fail'); }
        eqP(countsCartP(),$before); eqP(\think\facade\Db::name('cart')->where('client_id',7)->value('data'),$saved);
    } finally { cartCleanupP(); }
});
$test('G03: failure AFTER snapshot rolls back snapshot too, not just the native order',function () use ($pdo) {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP(90))['status'],200); $before=countsCartP(); $seen=false;
        $GLOBALS['ipipd_cart_after_hook']=function ($name,$param) use (&$seen) {
            if ($name==='after_host_create') { $seen=(bool)\think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$param['id'])->find(); }
        };
        $pdo->exec("CREATE TRIGGER fixture_cart_item_fail BEFORE INSERT ON fixture_order_item FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture item unavailable'");
        try { eqP($cart->settle([0])['status'],400); }
        finally { $pdo->exec('DROP TRIGGER fixture_cart_item_fail'); }
        eqP($seen,true); eqP(countsCartP(),$before);
    } finally { cartCleanupP(); }
});
$test('G04: invalid site currency fails during pre-payment capture and rolls back native sale',function () {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP())['status'],200); $before=countsCartP();
        $GLOBALS['ipipd_native_config']['currency_code']='';
        eqP($cart->settle([0])['status'],400); eqP(countsCartP(),$before);
    } finally { $GLOBALS['ipipd_native_config']['currency_code']='CNY'; cartCleanupP(); }
});
$test('G05: native cart quantity 2 creates two independent hosts at the unit price',function () {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP())['status'],200);
        eqP($cart->updateCart(array_merge(cartInputP(90),['position'=>0]))['status'],200);
        eqP($cart->updateCartQty(['position'=>0,'qty'=>2])['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200,'settle '.($r['msg'] ?? ''));
        eqP($r['data']['amount'],'112.00'); eqP(count($r['data']['host_ids']),2);
        foreach ($r['data']['host_ids'] as $h) {
            eqP(\think\facade\Db::name('host')->where('id',$h)->value('first_payment_amount'),'56.00');
            $snapshot=\think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$h)->find();
            $payload=json_decode($snapshot['payload'],true);
            eqP($payload['days'],90); eqP($payload['unit_price'],'56.00');
        }
    } finally { cartCleanupP(); }
});
$test('G05A: quantity must be a positive system-supported integer',function () {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP())['status'],200);
        foreach ([0,1.5,2147483648] as $qty) {
            eqP($cart->updateCartQty(['position'=>0,'qty'=>$qty])['status'],200);
            $before=countsCartP(); $r=$cart->settle([0]);
            eqP($r['status'],400); eqP(strpos($r['msg'],'正整数')!==false,true); eqP(countsCartP(),$before);
        }
    } finally { cartCleanupP(); }
});
$test('G05B: known insufficient stock rejects the whole multi-instance checkout before creating records',function () {
    $cart=cartFixtureP();
    $server=\think\facade\Db::name('server')->where('id',5)->find();
    $mapping=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['stock_control'=>0,'qty'=>100]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>19]);
        \think\facade\Db::name('server')->where('id',5)->update(['url'=>'http://127.0.0.1:1']);
        $before=countsCartP();
        $r=$cart->createCart(array_merge(cartInputP(),['qty'=>20]));
        eqP($r['status'],400); eqP(strpos($r['msg'],'仅剩 19 个')!==false,true); eqP(countsCartP(),$before);
    } finally {
        \think\facade\Db::name('server')->where('id',5)->update(['url'=>$server['url']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>$mapping['available_count']]);
        cartCleanupP();
    }
});
$test('G05B1: preview checks settle_qty, keeps unit price and cannot lower checkout quantity',function () {
    $cart=cartFixtureP();
    $mapping=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        $module=new \server\ipipd\Ipipd();
        $params=['product'=>['id'=>5],'custom'=>['days'=>30,'settle_qty'=>2],'qty'=>1,'scene'=>'cal_price'];
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>2]);
        $before=countsCartP();
        eqP($module->cartCalculatePrice($params)['data']['price'],'20.00');
        foreach ([3,'3',0,'1.5',-1,[],null] as $qty) {
            $params['custom']['settle_qty']=$qty;
            eqP($module->cartCalculatePrice($params)['status'],400);
        }
        $params['custom']['settle_qty']=1;
        $params['qty']=3;
        foreach (['buy','cal_price'] as $scene) {
            $params['scene']=$scene;
            eqP($module->cartCalculatePrice($params)['status'],400);
        }
        $params['qty']=1;
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>0]);
        eqP($module->cartCalculatePrice($params)['status'],400);
        eqP(countsCartP(),$before);
    } finally {
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>$mapping['available_count']]);
        cartCleanupP();
    }
});
$test('G05B2: selected CIDR must belong to this route and fit both stock counts',function () {
    $validate=['server\\ipipd\\logic\\NetworkStock','validate'];
    $network='192.0.2.0/24';
    $options=[['variant_key'=>'a','tag'=>'NONE','available_count'=>999,'cidrs'=>[['cidr'=>$network,'available_count'=>2]]]];
    $validate($options,'a','NONE',$network,2);
    foreach ([['a','NONE',$network,3],['b','NONE',$network,1],['a','NONE','198.51.100.0/24',1]] as $args) {
        try { $validate($options,...$args); } catch (\DomainException $e) { continue; }
        throw new RuntimeException('Unexpected CIDR acceptance');
    }
    $options[0]['available_count']=1;
    rejectP(function () use ($validate,$options,$network) { $validate($options,'a','NONE',$network,2); });
});
$test('G05C: route inventory 999 permits 999 independent host snapshots',function () {
    $cart=cartFixtureP();
    $server=\think\facade\Db::name('server')->where('id',5)->find();
    $mapping=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['stock_control'=>0,'qty'=>100]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>999]);
        \think\facade\Db::name('server')->where('id',5)->update(['status'=>0]);
        $before=countsCartP();
        eqP($cart->createCart(array_merge(cartInputP(),['qty'=>1000]))['status'],400);
        eqP(countsCartP(),$before);
        eqP($cart->createCart(array_merge(cartInputP(),['qty'=>999]))['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200,'settle '.($r['msg'] ?? ''));
        eqP($r['data']['amount'],'19980.00'); eqP(count($r['data']['host_ids']),999);
        eqP((int)\think\facade\Db::name('module_ipipd_snapshot')->where('order_id',$r['data']['order_id'])->count(),999);
    } finally {
        \think\facade\Db::name('server')->where('id',5)->update(['status'=>$server['status']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>$mapping['available_count']]);
        cartCleanupP();
    }
});
$test('G05D: paid dispatch handles ten hosts immediately and leaves the rest to the scheduler',function () use ($service,$clock) {
    $cart=cartFixtureP();
    $server=\think\facade\Db::name('server')->where('id',5)->find();
    $mapping=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->find();
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['stock_control'=>0,'qty'=>100]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>12]);
        \think\facade\Db::name('server')->where('id',5)->update(['status'=>0]);
        eqP($cart->createCart(array_merge(cartInputP(),['qty'=>12]))['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200,'settle '.($r['msg'] ?? ''));
        \think\facade\Db::name('server')->where('id',5)->update(['status'=>$server['status']]);
        $o=$r['data']['order_id'];
        \think\facade\Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        eqP($service->paid($o),12);
        eqP((int)\think\facade\Db::name('module_ipipd_operation')->whereIn('host_id',$r['data']['host_ids'])->count(),12,'queued operations');
        eqP((int)\think\facade\Db::name('module_ipipd_snapshot')->where('order_id',$o)->count(),12,'order snapshots');
        eqP(\server\ipipd\logic\PurchaseRuntime::enabled(),true,'fulfillment enabled before dispatch');
        eqP(\server\ipipd\logic\PurchaseRuntime::dispatchPaid($o,$service),10);
        eqP((int)\think\facade\Db::name('module_ipipd_operation')->whereIn('host_id',$r['data']['host_ids'])
            ->where('attempts',1)->count(),10);
        eqP((int)\think\facade\Db::name('module_ipipd_operation')->whereIn('host_id',$r['data']['host_ids'])
            ->where('attempts',0)->where('state','ready')->count(),2);
        $service->tick();
        $clock->now+=200;
        $service->tick();
        eqP((int)\think\facade\Db::name('module_ipipd_operation')->whereIn('host_id',$r['data']['host_ids'])
            ->where('state','ready')->count(),0);
        eqP((int)\think\facade\Db::name('module_ipipd_operation')->whereIn('host_id',$r['data']['host_ids'])
            ->where('state','delivered')->count(),12);
    } finally {
        \think\facade\Db::name('server')->where('id',5)->update(['status'=>$server['status']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['available_count'=>$mapping['available_count']]);
        cartCleanupP();
    }
});
$test('G05E: a 20-unit order keeps 19 deliveries on late rejection and retries only the last host',function () use ($vault,$clock) {
    $cart=cartFixtureP();
    $gateway=new class extends FakePurchaseGateway {
        public $remaining=19;
        public function create(array $s,$external) {
            if (!$this->remaining) throw new \server\ipipd\lib\PurchaseRejectedException('UPSTREAM_REJECTED');
            --$this->remaining;
            return parent::create($s,$external);
        }
    };
    $service=serviceP($gateway,$vault,$clock);
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['stock_control'=>0]);
        $before=countsCartP()['fake_upstream'];
        eqP($cart->createCart(array_merge(cartInputP(),['qty'=>20]))['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200);
        $order=$r['data']['order_id']; $hosts=$r['data']['host_ids'];
        eqP(count($hosts),20);
        eqP(countsCartP()['fake_upstream'],$before);
        \think\facade\Db::name('order')->where('id',$order)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        eqP($service->paid($order),20);
        $last=array_pop($hosts);
        foreach ($hosts as $id) {
            $service->step($id); pollsP($service,$clock,$id); eqP(stateP($id),'delivered');
        }
        $service->step($last); eqP(stateP($last),'failed_confirmed');
        $service->paid($order);
        \server\ipipd\logic\PurchaseRuntime::dispatchPaid($order,$service);
        eqP(countsCartP()['fake_upstream'],$before+19);
        eqP(stateP($last),'failed_confirmed');
        $gateway->remaining=1;
        $service->retryFailed($last); $service->step($last); pollsP($service,$clock,$last);
        eqP(stateP($last),'delivered');
        foreach ($hosts as $id) eqP(stateP($id),'delivered');
        eqP(countsCartP()['fake_upstream'],$before+20);
    } finally { cartCleanupP(); }
});
$test('G06: repeated add merges to quantity 2 and fulfills two independent upstream purchases',function () use ($service,$clock) {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP())['status'],200); eqP($cart->createCart(cartInputP())['status'],200);
        $stored=json_decode(\think\facade\Db::name('cart')->where('client_id',7)->value('data'),true);
        eqP(count($stored),1); eqP($stored[0]['qty'],2);
        $upstreamBefore=(int)\think\facade\Db::name('fake_upstream')->count();
        $r=$cart->settle([0]); eqP($r['status'],200,'settle '.($r['msg'] ?? ''));
        eqP($r['data']['amount'],'40.00'); eqP(count($r['data']['host_ids']),2);
        eqP((int)\think\facade\Db::name('module_ipipd_operation')->whereIn('host_id',$r['data']['host_ids'])->count(),0);
        $o=$r['data']['order_id']; $GLOBALS['ipipd_native_purchase_service']=$service;
        \think\facade\Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        eqP((new \app\common\model\OrderModel())->processPaidOrder($o),true);
        foreach ($r['data']['host_ids'] as $h) {
            eqP(stateP($h),'ready'); $service->step($h); pollsP($service,$clock,$h); eqP(stateP($h),'delivered');
        }
        $operations=\think\facade\Db::name('module_ipipd_operation')->whereIn('host_id',$r['data']['host_ids'])->select()->toArray();
        eqP(count($operations),2); eqP(count(array_unique(array_column($operations,'external_no'))),2);
        $rows=\think\facade\Db::name('fake_upstream')->select()->toArray();
        eqP(count($rows)-$upstreamBefore,2);
        foreach (array_slice($rows,$upstreamBefore) as $row) {
            eqP(json_decode($row['response'],true)['order']['quantity'],1);
        }
    } finally { cartCleanupP(); }
});
$test('G07: afterSettle fallback captures when the after_host_create listener is unavailable',function () {
    $cart=cartFixtureP(); $listener=$GLOBALS['ipipd_purchase_test_hooks']['after_host_create'];
    unset($GLOBALS['ipipd_purchase_test_hooks']['after_host_create']);
    try {
        eqP($cart->createCart(cartInputP())['status'],200); $r=$cart->settle([0]); eqP($r['status'],200);
        eqP((int)\think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$r['data']['host_ids'][0])->count(),1);
    } finally { $GLOBALS['ipipd_purchase_test_hooks']['after_host_create']=$listener; cartCleanupP(); }
});
$test('G08: REAL cart multi-line order and native payment reach fake delivery without early activation',function () use ($service,$clock) {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP(30))['status'],200); eqP($cart->createCart(cartInputP(60))['status'],200);
        $r=$cart->settle([0,1]); eqP($r['status'],200); eqP($r['data']['amount'],'58.00'); eqP(count($r['data']['host_ids']),2);
        $o=$r['data']['order_id']; $GLOBALS['ipipd_native_purchase_service']=$service;
        \think\facade\Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        eqP((new \app\common\model\OrderModel())->processPaidOrder($o),true);
        foreach ($r['data']['host_ids'] as $h) {
            eqP(stateP($h),'ready'); $service->step($h); eqP(\think\facade\Db::name('host')->where('id',$h)->value('status'),'Pending');
            pollsP($service,$clock,$h); eqP(stateP($h),'delivered');
        }
        eqP((int)\think\facade\Db::name('module_ipipd_snapshot')->where('order_id',$o)->count(),2);
    } finally { cartCleanupP(); }
});
$test('G09: changed mapping between quote and capture aborts native settlement without orphan records',function () {
    $cart=cartFixtureP(); $prices=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->value('prices');
    try {
        eqP($cart->createCart(cartInputP())['status'],200); $before=countsCartP();
        $GLOBALS['ipipd_cart_before_hook']=function ($name) {
            if ($name==='after_host_create') { \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>json_encode([30=>'99.00'])]); }
        };
        eqP($cart->settle([0])['status'],400); eqP(countsCartP(),$before);
        eqP(\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->value('prices'),$prices);
    } finally { \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>$prices]); cartCleanupP(); }
});
$test('G10: native after-order hook cannot lower the bill total while leaving a full-price IPIPD item',function () use ($service) {
    $cart=cartFixtureP();
    try {
        $GLOBALS['ipipd_cart_after_hook']=function ($name,$params) {
            if ($name==='after_order_create') { \think\facade\Db::name('order')->where('id',$params['id'])->update(['amount'=>'0.01','amount_unpaid'=>'0.01']); }
        };
        eqP($cart->createCart(cartInputP())['status'],200); $r=$cart->settle([0]); eqP($r['status'],200);
        $o=$r['data']['order_id']; $h=$r['data']['host_ids'][0];
        \think\facade\Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        rejectP(function () use ($service,$o) { $service->paid($o); }); eqP(stateP($h),null);
    } finally { cartCleanupP(); }
});
$test('G11: negative discount lines cannot make a paid low-value bill eligible for procurement',function () use ($service) {
    list($o,$h)=fixtureP($service);
    seedP('order_item',['order_id'=>$o,'client_id'=>7,'host_id'=>0,'product_id'=>0,'type'=>'discount','rel_id'=>0,'amount'=>'-19.99']);
    \think\facade\Db::name('order')->where('id',$o)->update(['amount'=>'0.01','amount_unpaid'=>'0.00','status'=>'Paid']);
    rejectP(function () use ($service,$o) { $service->paid($o); }); eqP(stateP($h),null);
});
$test('G12: bill-total tampering after enqueue is rechecked before the fake upstream submit',function () use ($service) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h);
    $before=(int)\think\facade\Db::name('fake_upstream')->count();
    \think\facade\Db::name('order')->where('id',$o)->update(['amount'=>'0.01']);
    rejectP(function () use ($service,$h) { $service->step($h); });
    eqP((int)\think\facade\Db::name('fake_upstream')->count(),$before);
    eqP((int)\think\facade\Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),0);
});
$test('G13: native payment entry rejects a financial total mismatch BEFORE credit mutation',function () {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP())['status'],200); $r=$cart->settle([0]); eqP($r['status'],200); $o=$r['data']['order_id'];
        \think\facade\Db::name('order')->where('id',$o)->update(['amount'=>'0.01','amount_unpaid'=>'0.01']);
        // Upstream availability is irrelevant here: the platform bill itself is inconsistent,
        // so rejection must happen before our credit sentinel or any upstream call.
        $before=countsCartP(); $credit=\think\facade\Db::name('client')->where('id',7)->value('credit');
        $payment=(new \app\common\model\OrderTmpModel())->pay(['id'=>$o,'gateway'=>'credit']);
        eqP($payment['status'],400); eqP($payment['msg'],'订单金额或产品归属异常，请刷新订单后重试');
        eqP(\think\facade\Db::name('order')->where('id',$o)->value('status'),'Unpaid');
        eqP(\think\facade\Db::name('client')->where('id',7)->value('credit'),$credit); eqP(countsCartP(),$before);
    } finally { cartCleanupP(); }
});
$test('G14A: product-level promotion is accepted when net payment covers upstream cost and minimum profit',function () use ($service) {
    $cart=cartFixtureP();
    $old=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->value('prices');
    $product=\think\facade\Db::name('product')->where('id',5)->find();
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>'20.00','cycle'=>'30 天']);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)
            ->update(['prices'=>json_encode([30=>'10.00',60=>'20.00',90=>'30.00'])]);
        $GLOBALS['ipipd_cart_after_hook']=function ($name,$params) {
            if ($name!=='after_order_create') return;
            $order=\think\facade\Db::name('order')->where('id',$params['id'])->find();
            $base=\think\facade\Db::name('order_item')->where('order_id',$order['id'])->where('type','host')->find();
            \think\facade\Db::name('order_item')->insert([
                'order_id'=>$order['id'],'client_id'=>$order['client_id'],'host_id'=>$base['host_id'],
                'product_id'=>$base['product_id'],'type'=>'addon_promo_code','rel_id'=>1,'amount'=>'-5.00',
                'description'=>'fixture promotion','create_time'=>time(),
            ]);
            \think\facade\Db::name('host')->where('id',$base['host_id'])->update(['first_payment_amount'=>'15.00']);
            \think\facade\Db::name('order')->where('id',$order['id'])->update(['amount'=>'15.00','amount_unpaid'=>'15.00']);
        };
        eqP($cart->createCart(cartInputP())['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200); eqP($r['data']['amount'],'15.00');
        $o=$r['data']['order_id']; $h=$r['data']['host_ids'][0];
        $snapshot=json_decode(\think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);
        eqP($snapshot['upstream_cost'],'10.00'); eqP($snapshot['minimum_net'],'10.00');
        \think\facade\Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        $service->paid($o); eqP(stateP($h),'ready');
    } finally {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>$product['price'],'cycle'=>$product['cycle']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>$old]);
        cartCleanupP();
    }
});
$test('G15: discount below upstream cost is rejected before automatic procurement',function () use ($service) {
    $cart=cartFixtureP();
    $old=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->value('prices');
    $product=\think\facade\Db::name('product')->where('id',5)->find();
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>'20.00','cycle'=>'30 天']);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)
            ->update(['prices'=>json_encode([30=>'10.00',60=>'20.00',90=>'30.00'])]);
        $GLOBALS['ipipd_cart_after_hook']=function ($name,$params) {
            if ($name!=='after_order_create') return;
            $order=\think\facade\Db::name('order')->where('id',$params['id'])->find();
            $base=\think\facade\Db::name('order_item')->where('order_id',$order['id'])->where('type','host')->find();
            \think\facade\Db::name('order_item')->insert([
                'order_id'=>$order['id'],'client_id'=>$order['client_id'],'host_id'=>$base['host_id'],
                'product_id'=>$base['product_id'],'type'=>'manual','rel_id'=>0,'amount'=>'-10.01',
                'description'=>'fixture excessive discount','create_time'=>time(),
            ]);
            \think\facade\Db::name('order')->where('id',$order['id'])->update(['amount'=>'9.99','amount_unpaid'=>'9.99']);
        };
        eqP($cart->createCart(cartInputP())['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200); eqP($r['data']['amount'],'9.99');
        $o=$r['data']['order_id']; $h=$r['data']['host_ids'][0];
        \think\facade\Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        rejectP(function () use ($service,$o) { $service->paid($o); }); eqP(stateP($h),null);
    } finally {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>$product['price'],'cycle'=>$product['cycle']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>$old]);
        cartCleanupP();
    }
});
$test('G16: unknown negative product adjustment is rejected even above the cost floor',function () use ($service) {
    $cart=cartFixtureP();
    $old=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->value('prices');
    $product=\think\facade\Db::name('product')->where('id',5)->find();
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>'20.00','cycle'=>'30 天']);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)
            ->update(['prices'=>json_encode([30=>'10.00',60=>'20.00',90=>'30.00'])]);
        $GLOBALS['ipipd_cart_after_hook']=function ($name,$params) {
            if ($name!=='after_order_create') return;
            $order=\think\facade\Db::name('order')->where('id',$params['id'])->find();
            $base=\think\facade\Db::name('order_item')->where('order_id',$order['id'])->where('type','host')->find();
            \think\facade\Db::name('order_item')->insert([
                'order_id'=>$order['id'],'client_id'=>$order['client_id'],'host_id'=>$base['host_id'],
                'product_id'=>$base['product_id'],'type'=>'discount','rel_id'=>0,'amount'=>'-1.00',
                'description'=>'fixture unknown adjustment','create_time'=>time(),
            ]);
            \think\facade\Db::name('order')->where('id',$order['id'])->update(['amount'=>'19.00','amount_unpaid'=>'19.00']);
        };
        eqP($cart->createCart(cartInputP())['status'],200);
        $r=$cart->settle([0]); eqP($r['status'],200);
        $o=$r['data']['order_id']; $h=$r['data']['host_ids'][0];
        \think\facade\Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        rejectP(function () use ($service,$o) { $service->paid($o); }); eqP(stateP($h),null);
    } finally {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>$product['price'],'cycle'=>$product['cycle']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>$old]);
        cartCleanupP();
    }
});
$test('G17: grouped recommendation uses its own 200 percent price at cart and snapshot',function () use ($service) {
    $cart=cartFixtureP();
    $mapping=\think\facade\Db::name('module_ipipd_product')->where('product_id',5)->find();
    $product=\think\facade\Db::name('product')->where('id',5)->find();
    $recommended=str_repeat('c',64);
    try {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>'24.00','cycle'=>'30 天']);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update([
            'resource'=>json_encode([
                'countryCode'=>'USA','cityCode'=>'SFO',
                'variants'=>[
                    ['key'=>str_repeat('a',64),'businessType'=>'RESIDENTIAL','ispType'=>1,'tag'=>'NONE','upstream_cost'=>'10.00','available_count'=>10],
                    ['key'=>$recommended,'businessType'=>'twitter','ispType'=>2,'tag'=>'RECOMMENDED','upstream_cost'=>'8.00','available_count'=>10],
                ],
                'pricing'=>['mode'=>'profit_percent','value'=>'200.00','sale_price'=>'24.00'],
            ]),
            'prices'=>json_encode([30=>'10.00']),
        ]);
        $created=$cart->createCart(['product_id'=>5,'qty'=>1,'config_options'=>['days'=>30,'ipipd_variant_key'=>$recommended]]);
        if (($created['status'] ?? null)!==200) { throw new RuntimeException(json_encode($created)); }
        $r=$cart->settle([0]);
        if (($r['status'] ?? null)!==200) { throw new RuntimeException(json_encode($r)); }
        eqP($r['data']['amount'],'24.00');
        $h=$r['data']['host_ids'][0];
        $snapshot=json_decode(\think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);
        eqP($snapshot['unit_price'],'24.00'); eqP($snapshot['upstream_cost'],'8.00'); eqP($snapshot['variant_key'],$recommended);
        // The real page supplies a short-lived catalogue. Keep this fixture
        // offline while exercising both native order paths with the same data.
        $container=\think\Container::getInstance();
        $previous=$container->exists('cache') ? $container->make('cache') : null;
        $net='192.0.2.0/24';
        $cache=new class {
            public $data=[];
            public function get($key) {
                // Simulate the upstream failure cache. No outbound stock calls,
                // and the last verified route count must survive each quote.
                if (strpos($key,'ipipd_stock_v1_')===0) return ['ok'=>false];
                return $this->data[$key] ?? null;
            }
            public function set($key,$value,$ttl=null) { $this->data[$key]=$value; return true; }
            public function delete($key) { unset($this->data[$key]); return true; }
        };
        $key=\server\ipipd\logic\NetworkStock::key(
            \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->find(),
            \think\facade\Db::name('product')->where('id',5)->find());
        $cache->data[$key]=[['isp_type'=>2,'options'=>[['tag'=>'RECOMMENDED','variant_key'=>$recommended,
            'available_count'=>10,'cidrs'=>[['cidr'=>$net,'available_count'=>2]]]]]];
        $container->instance('cache',$cache);
        try {
            $input=['product_id'=>5,'qty'=>2,'customfield'=>[],'self_defined_field'=>[],
                'config_options'=>['ipipd_variant_key'=>$recommended,'ipipd_isp_type'=>2,
                    'ipipd_line_tag'=>'RECOMMENDED','ipipd_cidr'=>$net]];
            $direct=new \app\common\model\ProductModel();
            $before=countsCartP();
            $tooMany=array_merge($input,['qty'=>3]);
            eqP($cart->createCart($tooMany)['status'],400);
            eqP($direct->settle($tooMany)['status'],400);
            eqP(countsCartP(),$before);
            $created=$cart->createCart($input);
            eqP($created['status'],200,$created['msg'] ?? '');
            foreach ([$cart->settle([0]),$direct->settle($input)] as $result) {
                eqP($result['status'],200,$result['msg'] ?? '');
                eqP($result['data']['amount'],'48.00');
                $rows=\think\facade\Db::name('module_ipipd_snapshot')->where('order_id',$result['data']['order_id'])->column('payload');
                eqP(count($rows),2);
                foreach ($rows as $payload) {
                    $row=json_decode($payload,true);
                    eqP($row['variant_key'],$recommended); eqP($row['unit_price'],'24.00');
                    eqP($row['resource']['ispType'],2); eqP($row['resource']['cidr'],$net);
                }
            }
            eqP(countsCartP()['fake_upstream'],$before['fake_upstream']);
        } finally {
            if ($previous) $container->instance('cache',$previous);
            else $container->delete('cache');
        }
    } finally {
        \think\facade\Db::name('product')->where('id',5)->update(['price'=>$product['price'],'cycle'=>$product['cycle']]);
        \think\facade\Db::name('module_ipipd_product')->where('product_id',5)->update(['resource'=>$mapping['resource'],'prices'=>$mapping['prices'],'available_count'=>$mapping['available_count']]);
        cartCleanupP();
    }
});
$test('G14: payment never depends on upstream writes, source status or snapshot availability',function () {
    $cart=cartFixtureP();
    try {
        eqP($cart->createCart(cartInputP())['status'],200); $r=$cart->settle([0]); eqP($r['status'],200); $o=$r['data']['order_id'];
        eqP(\server\ipipd\logic\PurchaseRuntime::beforePay($o),null);
        // Missing fulfillment snapshot and a disabled upstream source do not block the bill.
        $h=$r['data']['host_ids'][0]; \think\facade\Db::name('module_ipipd_snapshot')->where('host_id',$h)->update(['host_id'=>99999999]);
        \think\facade\Db::name('server')->where('id',5)->update(['status'=>0]);
        try { eqP(\server\ipipd\logic\PurchaseRuntime::beforePay($o),null); }
        finally { \think\facade\Db::name('module_ipipd_snapshot')->where('host_id',99999999)->update(['host_id'=>$h]); }
        \think\facade\Db::name('server')->where('id',5)->update(['status'=>1]);
        putenv('IPIPD_FULFILLMENT_ENABLED'); eqP(\server\ipipd\logic\PurchaseRuntime::beforePay($o),null);
        eqP(\server\ipipd\logic\PurchaseRuntime::beforePay(99999999),null);
    } finally { \think\facade\Db::name('server')->where('id',5)->update(['status'=>1]); cartCleanupP(); }
});
