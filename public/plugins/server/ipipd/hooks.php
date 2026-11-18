<?php
use server\ipipd\logic\PurchaseRuntime;
use server\ipipd\logic\PurchaseStateGuard;
use server\ipipd\logic\RenewalRuntime;
use server\ipipd\logic\StockSync;

if (PurchaseRuntime::readEnabled()) { PurchaseStateGuard::register(); }
add_hook('before_task_create',function ($param) { PurchaseStateGuard::beforeTask($param); });
add_hook('product_left_join_append',function ($param) { StockSync::refreshForProductList((array)($param['param'] ?? [])); });

add_hook('after_host_create',function ($param) {
    $custom=isset($param['param']['config_options'])&&is_array($param['param']['config_options'])
        ? $param['param']['config_options'] : [];
    PurchaseRuntime::created((int)($param['id'] ?? 0),$custom);
});
add_hook('after_host_create_fail',function ($param) { \server\ipipd\Ipipd::restoreNativeRetry((int)($param['id'] ?? 0)); });
add_hook('order_paid',function ($param) { PurchaseRuntime::paid((int)($param['id'] ?? 0)); RenewalRuntime::paid((int)($param['id'] ?? 0)); });
add_hook('before_order_pay',function ($param) {
    $id=(int)($param['order_id'] ?? 0);
    return RenewalRuntime::beforePay($id) ?: PurchaseRuntime::beforePay($id);
});
add_hook('five_minute_cron',function ($param) { StockSync::cron(); PurchaseRuntime::cron(); RenewalRuntime::cron(); });
add_hook('before_host_renew',function ($param) {
    if (PurchaseRuntime::owns((int)($param['host_id'] ?? 0))) {
        return ['status'=>400,'msg'=>'请在 IPIPD 产品详情使用手动续费入口；不能使用原生提前延长到期时间的续费流程'];
    }
});
