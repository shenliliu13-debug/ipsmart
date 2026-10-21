<?php
namespace server\ipipd\logic;
use server\ipipd\lib\CatalogRules;
class ProductPricing
{
    public static function days($cycle){
        // Earlier unpriced imports used this marker. Their supported default is 30 exact days.
        if ($cycle==='待定价') return 30;
        if(!is_string($cycle)||!preg_match('/^\s*(30|60|90)\s*天\s*$/u',$cycle,$m))throw new \DomainException('商品周期未配置，请联系管理员核对 IPIPD 商品');
        return (int)$m[1];
    }
    public static function quote(array $product,$requestedDays=null){
        if(($product['pay_type']??'')!=='recurring_prepayment'||(int)($product['natural_month_prepaid']??0)!==0)throw new \DomainException('IPIPD 商品必须使用 IDCsmart 原生预付费周期');
        $days=self::days($product['cycle']??'');$price=number_format((float)($product['price']??0),2,'.','');
        if((float)$price<=0)throw new \DomainException('商品尚未定价，请在 IDCsmart 商品基本信息中设置起售价');
        if($requestedDays!==null&&(int)$requestedDays!==$days)throw new \DomainException('该商品仅提供 '.$days.' 天周期');
        return ['days'=>$days,'price'=>$price,'cycle'=>$days.' 天'];
    }
    public static function quoteMapped(array $product,array $mapping,$requestedDays=null){
        try{return self::quote($product,$requestedDays);}catch(\Throwable $native){
            // Only genuinely old, cycle-less mappings may use the historical price table.
            // Never bypass a configured native price, cycle mismatch, or payment-type guard.
            $nativeCycle=trim((string)($product['cycle']??''));
            if (($nativeCycle!=='' && $nativeCycle!=='待定价') || (float)($product['price']??0)!==0.0 ||
                ($product['pay_type']??'')!=='recurring_prepayment' || (int)($product['natural_month_prepaid']??0)!==0) throw $native;
            $legacy=json_decode($mapping['prices']??'',true);if(!is_array($legacy)||!$legacy)throw $native;
            $prices=CatalogRules::prices($legacy);$days=$requestedDays===null?30:(int)$requestedDays;
            if(!isset($prices[$days]))throw $native;return ['days'=>$days,'price'=>$prices[$days],'cycle'=>$days.' 天','legacy'=>true];
        }
    }
    public static function summary(array $product){
        try{$days=self::days($product['cycle']??'');return ['price'=>number_format(max(0,(float)($product['price']??0)),2,'.',''),'cycle'=>$days.' 天'];}
        catch(\Throwable $e){return ['price'=>null,'cycle'=>$product['cycle']??''];}
    }
}
