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
        $key=getenv('IPIPD_CREDENTIAL_KEY');
        if (!is_string($key) || $key==='') { throw new \DomainException('IPIPD 独立凭证加密密钥未配置'); }
        return new PurchaseService(function ($id) {
            $server=Db::name('server')->where('id',$id)->find();
            if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) { throw new \DomainException('接口未启用'); }
            // Its inherited create method is hard-disabled; neither sync branch calls it.
            return new ExpiryApi($server['url'],$server['username'],aes_password_decode($server['password']));
        },new CredentialVault($key));
    }
    public static function service()
    {
        if (!self::enabled()) { throw new \DomainException('履约开发预览尚未启用'); }
        $vault=new CredentialVault(getenv('IPIPD_CREDENTIAL_KEY'));
        return new PurchaseService(function ($id) {
            $server=Db::name('server')->where('id',$id)->find();
            if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) { throw new \DomainException('接口未启用'); }
            return new PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),getenv('IPIPD_PURCHASE_WRITES_ENABLED')==='1');
        },$vault);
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
        if (!self::enabled() || !self::owns($hostId)) { return; }
        // Original CartModel calls this while creating hosts inside its outer transaction.
        // Failures propagate so that a sale cannot silently omit its pre-payment snapshot.
        self::service()->capture($hostId,configuration('currency_code'),$custom);
    }
    public static function paid($orderId)
    {
        if (!self::enabled()) { return; }
        try { self::service()->paid($orderId); }
        catch (\Throwable $e) { error_log('IPIPD payment enqueue requires review; inspect local order/snapshot records.'); }
    }
    public static function beforePay($orderId)
    {
        // Use core tables first so a disabled/uninitialized module does not affect unrelated orders.
        $owns=(bool)Db::name('host')->alias('h')->join('server s','s.id=h.server_id')->where('h.order_id',$orderId)->where('s.module','ipipd')->find();
        if (!$owns && (!self::enabled() || !Db::name('module_ipipd_snapshot')->where('order_id',$orderId)->find())) { return; }
        if (!CartQuote::enabled() || getenv('IPIPD_PURCHASE_WRITES_ENABLED')!=='1') {
            return ['status'=>400,'msg'=>'IPIPD 履约、采购或销售已关闭，暂不能支付'];
        }
        try { self::service()->beforePayment($orderId); }
        catch (\Throwable $e) { return ['status'=>400,'msg'=>'IPIPD 订单快照、金额或接口状态不一致，请联系管理员核实后付款']; }
    }
    public static function cron()
    {
        if (!self::enabled()) { return; }
        try {
            $service=self::service();
            // Recover a crash between platform payment commit and hook enqueue. Never rebuild a missing snapshot.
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
