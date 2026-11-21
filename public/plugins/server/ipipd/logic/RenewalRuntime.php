<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\RenewalApi;
class RenewalRuntime
{
    public static function enabled(){return getenv('IPIPD_RENEWAL_ENABLED')==='1';}
    public static function writes(){return self::enabled() && getenv('IPIPD_RENEWAL_WRITES_ENABLED')==='1';}
    private static function buildService($requireEnabled,$allowNativeWrite=false)
    {
        if($requireEnabled && !self::enabled())throw new \DomainException('IPIPD 手动续费尚未开放');
        return new RenewalService(function($id)use($allowNativeWrite){
            $s=Db::name('server')->where('id',$id)->find();
            if(!$s || $s['module']!=='ipipd' || (int)$s['status']!==1 || (int)$s['upstream_use']!==0)throw new \DomainException('续费接口未启用');
            return new RenewalApi($s['url'],$s['username'],aes_password_decode($s['password']),$allowNativeWrite || self::writes());
        });
    }
    public static function service(){return self::buildService(true);}
    /**
     * Native IDCsmart renewal is the supported customer entry. A paid native
     * bill is the write authorization; the retired module-only manual-renewal
     * feature gate must not leave paid renewals permanently queued.
     */
    public static function nativeService(){return self::buildService(false,true);}
    public static function nativeRenew($hostId)
    {
        RenewalSchema::install();
        $service=self::nativeService();
        $row=$service->adoptNative((int)$hostId);
        $service->step((int)$row['id']);
        return $service->latest((int)$row['id']);
    }
    /**
     * A native administrator pull is an explicit request to reconcile every
     * already-authorized renewal for this host. A ready task may submit once;
     * processing/uncertain tasks only perform their existing read-only lookup.
     */
    public static function reconcileForHost($hostId,RenewalService $service=null)
    {
        $rows=Db::name('module_ipipd_renewal')->where('host_id',(int)$hostId)
            ->whereIn('state',['ready','submitting','processing','uncertain'])
            ->order('id')->select()->toArray();
        if(!$rows)return null;
        $service=$service ?: self::nativeService();
        foreach($rows as $row)$service->step((int)$row['id'],true);
        return $service->latest((int)end($rows)['id']);
    }
    public static function beforePay($orderId)
    {
        if(!Db::name('order_item')->where('order_id',$orderId)->where('type','ipipd_renew')->find())return;
        try {
            // Financial validation must not depend on the fulfillment feature or
            // upstream write gates. Never contact upstream from this payment hook.
            $service=new RenewalService(function () {
                throw new \DomainException('续费付款检查禁止访问上游');
            });
            $service->beforePay($orderId,configuration('currency_code'));
        }catch(\Throwable $e){return ['status'=>400,'msg'=>'续费账单金额、产品归属或原有效期异常，请刷新后重试'];}
    }
    public static function paid($orderId)
    {
        try {
            // The paid bill must become a durable local renewal task even when
            // the upstream is unavailable. The worker checks upstream later.
            $service=new RenewalService(function () {
                throw new \DomainException('续费付款入队禁止访问上游');
            });
            $service->paid($orderId);
        } catch(\Throwable $e) {
            error_log('IPIPD renewal paid bill requires reconciliation');
        }
    }
    public static function cron()
    {
        try{self::nativeService()->tick();if(getenv('IPIPD_NOTIFICATIONS_ENABLED')==='1')(new RenewalNotifier())->dispatch();}
        catch(\Throwable $e){error_log('IPIPD renewal worker stopped safely');}
    }
}
