<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\CredentialVault;

/** Native cart contract. New purchases and renewals use the native product price. */
class CartQuote
{
    public static function enabled()
    {
        return PurchaseRuntime::enabled() && getenv('IPIPD_SALES_ENABLED')==='1';
    }
    public function calculate(array $params)
    {
        if (!self::enabled()) { throw new \DomainException('购买尚未开放'); }
        // Refuse accepting payment when the deployment cannot encrypt subsequent delivery.
        new CredentialVault(getenv('IPIPD_CREDENTIAL_KEY'));
        $id=$params['product']['id'] ?? null;
        $qty=$params['qty'] ?? null;
        $days=$params['custom']['days'] ?? null;
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id) ||
            !in_array($qty,[1,'1'],true) || ($days!==null && !in_array($days,[30,60,90,'30','60','90'],true)) ||
            ($params['scene'] ?? 'buy')!=='buy') { throw new \DomainException('仅支持每次一个实例的新购'); }
        $product=Db::name('product')->where('id',(int)$id)->find();
        $mapping=Db::name('module_ipipd_product')->where('product_id',(int)$id)->find();
        if (!$product || !$mapping || $product['type']!=='server' || (int)$product['rel_id']!==(int)$mapping['server_id'] ||
            $product['pay_type']!=='recurring_prepayment' || (int)$product['auto_setup']!==0 ||
            (int)$product['natural_month_prepaid']!==0 || (int)$product['hidden']!==0 ||
            ((int)$product['stock_control']===1 && (int)$product['qty']<1)) { throw new \DomainException('商品尚未发布或计费配置不支持'); }
        $server=Db::name('server')->where('id',$mapping['server_id'])->find();
        $source=Db::name('module_ipipd_source')->where('server_id',$mapping['server_id'])->find();
        if (!$server || !$source || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0 ||
            hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$source['fingerprint']) { throw new \DomainException('上游接口配置已变化'); }
        $pricing=ProductPricing::quoteMapped($product,$mapping,$days===null?null:(int)$days); $days=$pricing['days']; $price=$pricing['price'];
        return ['price'=>$price,'renew_price'=>$price,'base_price'=>$price,'base_renew_price'=>$price,
            'billing_cycle'=>$pricing['cycle'],'duration'=>$days*86400,'description'=>'IPIPD 独立实例 / '.$pricing['cycle'],
            'discount'=>'0.00','ontrial'=>false,'sub_host'=>[]];
    }
}
