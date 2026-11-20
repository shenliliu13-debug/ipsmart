<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\CredentialVault;
use server\ipipd\lib\CredentialResetApi;
use server\ipipd\lib\PurchaseApi;
use server\ipipd\lib\ExpiryApi;

/** Explicit deployment gates; local tests inject fake gateways directly into PurchaseService. */
class PurchaseRuntime
{
    private static function vault($required=false)
    {
        $key=getenv('IPIPD_CREDENTIAL_KEY');
        if (!$required) {
            return new CredentialVault(is_string($key)&&$key!=='' ? $key : '',true);
        }
        return new CredentialVault($key);
    }
    public static function enabled() { return getenv('IPIPD_FULFILLMENT_ENABLED')==='1'; }
    public static function readEnabled() { return self::enabled() || getenv('IPIPD_DELIVERY_READ_ENABLED')==='1'; }
    public static function resetEnabled() { return getenv('IPIPD_CREDENTIAL_RESET_ENABLED')==='1'; }
    public static function recoveryEnabled() { return getenv('IPIPD_RECOVERY_ENABLED')==='1'; }
    public static function recoveryService()
    {
        if (!self::recoveryEnabled()) { throw new \DomainException('管理员恢复交付尚未启用'); }
        // Separate from sales/worker gates. The gateway cannot create orders even if purchase writes are enabled elsewhere.
        return new PurchaseService(function ($id) {
            $server=Db::name('server')->where('id',$id)->find();
            if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) { throw new \DomainException('接口未启用'); }
            return new PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),false);
        },new CredentialVault(getenv('IPIPD_CREDENTIAL_KEY')));
    }
    public static function reader()
    {
        if (!self::readEnabled()) { throw new \DomainException('交付信息读取尚未开放'); }
        // Read service cannot reach upstream even if accidentally used for recovery/worker work.
        return new PurchaseService(function () { throw new \DomainException('只读服务禁止上游请求'); },new CredentialVault(getenv('IPIPD_CREDENTIAL_KEY')));
    }
    /** Explicit opt-in write service for rotating an existing delivered instance's credentials. */
    public static function resetService()
    {
        if (!self::resetEnabled()) { throw new \DomainException('账号密码重置尚未启用'); }
        return new PurchaseService(function ($id) {
            $server=Db::name('server')->where('id',$id)->find();
            if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) { throw new \DomainException('接口未启用'); }
            return new CredentialResetApi($server['url'],$server['username'],aes_password_decode($server['password']));
        },new CredentialVault(getenv('IPIPD_CREDENTIAL_KEY')));
    }
    /** Native administrator "pull upstream information" only. No sales or upstream write gate. */
    public static function syncService()
    {
        if (!function_exists('get_admin_id') || (int)get_admin_id()<1) throw new \DomainException('请使用后台管理员拉取');
        return new PurchaseService(function ($id) {
            $server=Db::name('server')->where('id',$id)->find();
            if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) { throw new \DomainException('接口未启用'); }
            // Its inherited create method is hard-disabled; neither sync branch calls it.
            return new ExpiryApi($server['url'],$server['username'],aes_password_decode($server['password']));
        },self::vault(true));
    }
    public static function service()
    {
        if (!self::enabled()) { throw new \DomainException('履约开发预览尚未启用'); }
        return new PurchaseService(function ($id) {
            $server=Db::name('server')->where('id',$id)->find();
            if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) { throw new \DomainException('接口未启用'); }
            // Fulfillment is the single operational boundary. Once paid orders
            // reach the dedicated worker/admin retry, writes are allowed.
            return new PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),true);
        },self::vault());
    }
    public static function owns($hostId)
    {
        $host=Db::name('host')->where('id',$hostId)->find();
        if (!$host) { return false; }
        $server=Db::name('server')->where('id',$host['server_id'])->find();
        return $server && $server['module']==='ipipd';
    }
    public static function created($hostId,array $custom=[])
    {
        if (!self::owns($hostId)) { return; }
        // Original CartModel calls this while creating hosts inside its outer transaction.
        // Snapshot capture is local-only; it never checks upstream stock or writes.
        $service=self::localService('付款前快照禁止访问上游',false);
        $service->capture($hostId,configuration('currency_code'),$custom);
    }
    public static function paid($orderId)
    {
        $queued=false;
        try {
            // Persist the durable work item first. A subsequent upstream problem
            // must never roll back or hide a successful customer payment.
            $service=self::localService('付款入队禁止访问上游',false);
            self::recoverPaidSnapshots($service,$orderId);
            $service->paid($orderId);
            $queued=true;
        }
        catch (\Throwable $e) { error_log('IPIPD payment enqueue requires review; inspect local order/snapshot records.'); }
        if ($queued) { self::dispatchPaid($orderId); }
    }
    /**
     * Run the first fulfillment step immediately after payment when deployment
     * gates are enabled. The durable operation remains the only source of truth;
     * a timeout is recorded as uncertain and is never resubmitted.
     */
    public static function dispatchPaid($orderId, PurchaseService $injectedService=null)
    {
        if (!self::enabled()) { return 0; }
        try {
            $service=$injectedService ?: self::service();
            $ids=Db::name('module_ipipd_operation')->alias('o')
                ->join('module_ipipd_snapshot s','s.host_id=o.host_id')
                ->where('s.order_id',$orderId)->column('o.host_id');
            foreach ($ids as $hostId) {
                try {
                    $service->step((int)$hostId);
                    $op=Db::name('module_ipipd_operation')->where('host_id',$hostId)->find();
                    // Give a fast create response one authoritative lookup. This
                    // remains at most one create because later steps only poll.
                    if ($op && in_array($op['state'],['processing','uncertain'],true)) {
                        Db::name('module_ipipd_operation')->where('host_id',$hostId)
                            ->update(['next_at'=>time(),'lease_until'=>0]);
                        $service->step((int)$hostId);
                        $op=Db::name('module_ipipd_operation')->where('host_id',$hostId)->find();
                    }
                    if ($op && $op['state']==='failed_confirmed') {
                        Db::name('host')->where('id',$hostId)->whereIn('status',['Pending','Failed'])
                            ->update(['status'=>'Failed','update_time'=>time()]);
                    }
                } catch (\Throwable $e) {
                    error_log('IPIPD immediate fulfillment needs retry; inspect the durable operation state.');
                }
            }
            return count($ids);
        } catch (\Throwable $e) {
            error_log('IPIPD immediate fulfillment unavailable; the paid order remains queued.');
            return 0;
        }
    }
    /** Best-effort bridge for already-paid orders created before snapshots existed. */
    public static function ensurePaidSnapshot($hostId)
    {
        // Local snapshot repair never contacts upstream and remains available to
        // the administrator Pull action even when fulfillment writes are disabled.
        try {
            $service=self::localService('历史订单快照修复禁止访问上游',false);
            self::recoverPaidSnapshots($service,0,(int)$hostId);
            $orderId=(int)Db::name('host')->where('id',$hostId)->value('order_id');
            if ($orderId>0) { $service->paid($orderId); }
        }
        catch (\Throwable $e) { error_log('IPIPD legacy paid snapshot requires review; inspect local order/host records.'); }
    }
    private static function recoverPaidSnapshots(PurchaseService $service,$orderId,$hostId=0)
    {
        $query=Db::name('host')->alias('h')->join('server s','s.id=h.server_id')
            ->leftJoin('module_ipipd_snapshot snap','snap.host_id=h.id')
            ->where('s.module','ipipd')->whereNull('snap.host_id');
        if ($orderId>0) { $query->where('h.order_id',$orderId); }
        else { $query->where('h.id',$hostId); }
        foreach ($query->limit(25)->column('h.id') as $id) {
            try { $service->capturePaidLegacy((int)$id,configuration('currency_code')); }
            catch (\Throwable $e) {
                error_log('IPIPD legacy paid snapshot requires review; inspect local order/host records.');
            }
        }
    }
    private static function localService($upstreamMessage,$requireVault=true)
    {
        return new PurchaseService(function () use ($upstreamMessage) {
            throw new \DomainException($upstreamMessage);
        },self::vault($requireVault));
    }
    public static function beforePay($orderId)
    {
        // Payment is a platform financial operation. Upstream availability,
        // inventory, credentials and write gates are fulfillment concerns and
        // must never prevent a customer from paying a valid unpaid order.
        $owns=(bool)Db::name('host')->alias('h')->join('server s','s.id=h.server_id')
            ->where('h.order_id',$orderId)->where('s.module','ipipd')->find();
        if (!$owns) { return; }
        try {
            $service=new PurchaseService(function () {
                throw new \DomainException('付款检查禁止访问上游');
            },self::vault());
            $service->beforePayment($orderId);
        } catch (\Throwable $e) {
            return ['status'=>400,'msg'=>'订单金额或产品归属异常，请刷新订单后重试'];
        }
    }
    public static function cron()
    {
        if (!self::enabled()) { return; }
        try {
            $service=self::service();
            // Recover a crash between platform payment commit and hook enqueue. Never rebuild a missing snapshot.
            $paidHosts=Db::name('host')->alias('h')->join('server srv','srv.id=h.server_id')
                ->join('order o','o.id=h.order_id')->leftJoin('module_ipipd_snapshot snap','snap.host_id=h.id')
                ->where('srv.module','ipipd')->where('o.status','Paid')->whereNull('snap.host_id')
                ->limit(10)->column('h.id');
            foreach($paidHosts as $hostId) {
                try { $service->capturePaidLegacy((int)$hostId,configuration('currency_code')); }
                catch (\Throwable $e) {}
            }
            $orders=Db::name('module_ipipd_snapshot')->alias('s')->leftJoin('module_ipipd_operation o','o.host_id=s.host_id')
                ->join('order b','b.id=s.order_id')->whereNull('o.host_id')->where('b.status','Paid')->limit(10)->column('s.order_id');
            foreach (array_unique($orders) as $id) { self::paid($id); }
            $service->tick();
            // Separate opt-in; only queue receipts, never execute mail/SMS in this worker.
            if (getenv('IPIPD_NOTIFICATIONS_ENABLED')==='1') {
                (new PurchaseNotifier())->dispatch([NativeNoticeQueue::class,'send']);
            }
        } catch (\Throwable $e) { error_log('IPIPD worker stopped safely; inspect deployment gates, schema and operation states.'); }
    }
}
