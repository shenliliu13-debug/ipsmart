<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\RenewalApi;
class RenewalRuntime
{
    public static function enabled(){return getenv('IPIPD_RENEWAL_ENABLED')==='1';}
    public static function writes(){return self::enabled() && getenv('IPIPD_RENEWAL_WRITES_ENABLED')==='1';}
    public static function service()
    {
        if(!self::enabled())throw new \DomainException('IPIPD 手动续费尚未开放');
        return new RenewalService(function($id){
            $s=Db::name('server')->where('id',$id)->find();
            if(!$s || $s['module']!=='ipipd' || (int)$s['status']!==1 || (int)$s['upstream_use']!==0)throw new \DomainException('续费接口未启用');
            return new RenewalApi($s['url'],$s['username'],aes_password_decode($s['password']),self::writes());
        });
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
        if(!self::enabled())return;
        try{self::service()->tick();if(getenv('IPIPD_NOTIFICATIONS_ENABLED')==='1')(new RenewalNotifier())->dispatch();}
        catch(\Throwable $e){error_log('IPIPD renewal worker stopped safely');}
    }
}
