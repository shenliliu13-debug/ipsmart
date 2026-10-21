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
            if(!self::writes())throw new \DomainException('IPIPD 手动续费暂未开放收款');
            self::service()->beforePay($orderId,configuration('currency_code'));
        }catch(\Throwable $e){return ['status'=>400,'msg'=>'IPIPD 续费尚不能支付：请核对接口、账单、原有效期和上游自动续费状态；没有发起上游续费。'];}
    }
    public static function paid($orderId)
    {
        if(!self::enabled())return;
        try{self::service()->paid($orderId);}catch(\Throwable $e){error_log('IPIPD renewal paid bill requires reconciliation');}
    }
    public static function cron()
    {
        if(!self::enabled())return;
        try{self::service()->tick();if(getenv('IPIPD_NOTIFICATIONS_ENABLED')==='1')(new RenewalNotifier())->dispatch();}
        catch(\Throwable $e){error_log('IPIPD renewal worker stopped safely');}
    }
}
