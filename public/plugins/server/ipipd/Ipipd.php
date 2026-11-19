<?php
namespace server\ipipd;

use server\ipipd\lib\ApiClient;
use server\ipipd\logic\Schema;

class Ipipd
{
    private static $nativeRetryHosts=[];
    public function metaData() { return ['display_name'=>'IPIPD 对接（开发预览）','version'=>'0.3.14']; }
    public function afterCreateFirstServer() { Schema::install(); \server\ipipd\logic\PurchaseSchema::install(); \server\ipipd\logic\RenewalSchema::install(); }
    public function afterDeleteLastServer() { /* Preserve mappings and audit records. No DROP TABLE. */ }
    public function testConnect($params)
    {
        try {
            $server=$params['server'];
            // Core ServerModel::status has already decrypted this field. Never decode twice.
            $account=(new ApiClient($server['url'],$server['username'],$server['password']))->account();
            return ['status'=>200,'msg'=>'API 鉴权与账户查询成功；不代表可采购或库存充足','data'=>$account];
        } catch (\Throwable $e) { return ['status'=>400,'msg'=>'IPIPD 连接验证失败，请核对地址、AppId、AppSecret 和服务器时间']; }
    }
    public function serverConfigOption($params=[])
    {
        return ['template'=>'template/admin/catalog.html','vars'=>['ipipd_server_id'=>(int)($params['product']['rel_id'] ?? 0)]];
    }
    public function getPriceCycle($params)
    {
        $product=$params['product'] ?? [];
        if (is_object($product) && method_exists($product,'toArray')) $product=$product->toArray();
        return \server\ipipd\logic\ProductPricing::summary((array)$product);
    }
    /** IDCsmart native host-detail "拉取上游信息" action. Read-only existing-order reconciliation. */
    public function syncAccount($params)
    {
        $host=$params['host'] ?? [];
        $id=is_object($host) && isset($host->id) ? (int)$host->id : (int)($host['id'] ?? 0);
        if ($id<1) return ['status'=>400,'msg'=>'IPIPD 产品实例不存在'];
        try {
            \server\ipipd\logic\PurchaseRuntime::ensurePaidSnapshot($id);
            return \server\ipipd\logic\NativeSyncResult::format(
                \server\ipipd\logic\PurchaseRuntime::syncService()->syncExisting($id,'admin:'.get_admin_id()));
        } catch (\Throwable $e) {
            $message=trim(preg_replace('/[\x00-\x1f\x7f]/',' ',(string)$e->getMessage()));
            return ['status'=>400,'msg'=>$message!=='' ? substr($message,0,240) : 'IPIPD 上游订单尚未完成，或查询结果需要人工核实'];
        }
    }
    public function adminArea($params=[])
    {
        return \server\ipipd\logic\AdminOrderInfo::forHost((int)($params['host']['id'] ?? 0));
    }
    public function clientArea($params=[])
    {
        if (!\server\ipipd\logic\PurchaseRuntime::readEnabled()) {
            // Native clientArea already enforces host ownership. Display only local safe fields;
            // a disabled fulfilment gate must not hide the customer's purchased product identity.
            $escape=function ($value) { return htmlspecialchars((string)$value,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); };
            $host=$params['host'] ?? []; $product=$params['product'] ?? [];
            $states=['Unpaid'=>'未付款','Pending'=>'开通中','Active'=>'已开通','Suspended'=>'已暂停','Failed'=>'开通失败'];
            $html='<section style="padding:24px;background:#fff"><h2>IPIPD 产品信息</h2><dl>';
            foreach (['产品 ID'=>$host['id'] ?? '', '商品名称'=>$product['name'] ?? '', '产品标识'=>$host['name'] ?? '',
                '本地订单 ID'=>$host['order_id'] ?? '', '状态'=>$states[$host['status'] ?? ''] ?? ($host['status'] ?? ''),
                '订购周期'=>$host['billing_cycle_name'] ?? ''] as $label=>$value) {
                $html.='<dt>'.$escape($label).'</dt><dd style="margin:4px 0 16px;overflow-wrap:anywhere">'.$escape($value).'</dd>';
            }
            return $html.'</dl><p>该产品尚未开放自动交付，请联系管理员。</p><p>IP 与连接凭证将在交付核验完成后提供。</p></section>';
        }
        return ['template'=>'template/client/delivery.html','vars'=>['ipipd_host_id'=>(int)($params['host']['id'] ?? 0)]];
    }
    private function blocked() { return ['status'=>400,'msg'=>'IPIPD 自动采购与交付尚未启用；本版本禁止下单及续费']; }
    public function cartCalculatePrice($params)
    {
        try { return ['status'=>200,'msg'=>'报价成功','data'=>(new \server\ipipd\logic\CartQuote())->calculate($params)]; }
        catch (\Throwable $e) {
            $message=preg_replace('/[\x00-\x1f\x7f]/',' ', (string)$e->getMessage());
            error_log('IPIPD quote rejected: '.substr($message,0,240));
            return ['status'=>400,'msg'=>'IPIPD 商品未开放，或周期、数量、接口与计费配置不满足购买条件'];
        }
    }
    /**
     * Native admin "开通" retry. Only an upstream order already confirmed as
     * failed can enter a fresh attempt. Processing/uncertain orders stay
     * pull-only so a timeout can never create a second upstream purchase.
     */
    public function createAccount($params)
    {
        $host=$params['host'] ?? $params;
        $id=is_object($host) && isset($host->id) ? (int)$host->id : (int)($host['id'] ?? 0);
        if ($id<1) return ['status'=>400,'msg'=>'IPIPD 产品实例不存在'];
        self::$nativeRetryHosts[$id]=true;
        try {
            \server\ipipd\logic\PurchaseRuntime::ensurePaidSnapshot($id);
            $service=\server\ipipd\logic\PurchaseRuntime::service();
            $service->retryFailed($id,'native_create');
            $service->step($id);
            // Give a fast upstream response one immediate authoritative lookup.
            // This is still at most one create; later processing is pull/cron only.
            $op=\think\facade\Db::name('module_ipipd_operation')->where('host_id',$id)->find();
            if ($op && in_array($op['state'],['processing','uncertain'],true)) {
                \think\facade\Db::name('module_ipipd_operation')->where('host_id',$id)->update(['next_at'=>time(),'lease_until'=>0]);
                $service->step($id);
            }
            $state=\think\facade\Db::name('module_ipipd_operation')->where('host_id',$id)->value('state');
            if ($state==='delivered') {
                unset(self::$nativeRetryHosts[$id]);
                return ['status'=>200,'msg'=>'IPIPD 已重新开通，信息已同步'];
            }
            if (in_array($state,['processing','uncertain'],true)) {
                return ['status'=>400,'msg'=>'上游订单已提交或结果待核实，请点击“拉取”查询，未重复采购'];
            }
            return ['status'=>400,'msg'=>'客户付款已保留；上游暂不可用、余额不足或暂无库存，稍后可再次点击“开通”重试'];
        } catch (\Throwable $e) {
            return ['status'=>400,'msg'=>$e->getMessage() ?: '仅允许重试已确认失败的上游订单'];
        }
    }
    /** Restore the native host after IDCsmart marks a queued/unknown retry as failed. */
    public static function restoreNativeRetry($id)
    {
        if (!isset(self::$nativeRetryHosts[$id])) return;
        unset(self::$nativeRetryHosts[$id]);
        try {
            $op=\think\facade\Db::name('module_ipipd_operation')->where('host_id',$id)->find();
            $delivery=\think\facade\Db::name('module_ipipd_delivery')->where('host_id',$id)->find();
            if ($op && !$delivery && in_array($op['state'],['ready','submitting','processing','uncertain'],true)) {
                \think\facade\Db::name('host')->where('id',$id)->update(['status'=>'Pending','active_time'=>0,'due_time'=>0,'update_time'=>time()]);
            }
        } catch (\Throwable $e) { /* keep the durable operation for the next pull/cron */ }
    }
    public function renew($params) { return $this->blocked(); }
    public function afterSettle($params)
    {
        \server\ipipd\logic\PurchaseRuntime::created((int)($params['host_id'] ?? 0),(array)($params['custom'] ?? []));
        return ['status'=>200,'msg'=>'已保存付款前快照'];
    }
    public function changePackage($params) { return $this->blocked(); }
    public function changeProduct($params) { return $this->blocked(); }
    public function suspendAccount($params) { return ['status'=>400,'msg'=>'尚无已确认的 IPIPD 暂停接口，未暂停上游资源']; }
    public function unsuspendAccount($params) { return ['status'=>400,'msg'=>'尚无已确认的 IPIPD 解除暂停接口，未操作上游资源']; }
    public function terminateAccount($params) { return ['status'=>400,'msg'=>'尚无已确认的 IPIPD 销毁接口，未销毁上游资源']; }
    public function durationPrice($params) { return $this->blocked(); }
    public function clientProductConfigOption($params)
    {
        $productId=(int)($params['product']['id'] ?? 0);
        \server\ipipd\logic\StockSync::refreshProduct($productId);
        return ['template'=>'template/client/order.html','vars'=>['ipipd_product_id'=>$productId]];
    }
}
