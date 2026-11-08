<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\CredentialVault;
use server\ipipd\lib\ApiClient;
use server\ipipd\lib\LineOptions;

/** Native cart contract. New purchases and renewals use the native product price. */
class CartQuote
{
    public static function enabled()
    {
        // Imported products follow the native IDCsmart sale state. There is no
        // separate IPIPD sales switch; fulfillment remains independently gated.
        return PurchaseRuntime::enabled();
    }
    public function calculate(array $params)
    {
        if (!self::enabled()) { throw new \DomainException('购买尚未开放'); }
        // Refuse accepting payment when the deployment cannot encrypt subsequent delivery.
        new CredentialVault(getenv('IPIPD_CREDENTIAL_KEY'));
        $id=$params['product']['id'] ?? null;
        $qty=$params['qty'] ?? null;
        $days=$params['custom']['days'] ?? null;
        $scene=$params['scene'] ?? 'buy';
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id) ||
            !in_array($qty,[1,'1'],true) || ($days!==null && !in_array($days,[30,60,90,'30','60','90'],true)) ||
            !in_array($scene,['buy','cal_price'],true)) { throw new \DomainException('仅支持每次一个实例的新购'); }
        $productId=(int)$id;
        StockSync::refreshProduct($productId);
        $product=Db::name('product')->where('id',$productId)->find();
        $mapping=Db::name('module_ipipd_product')->where('product_id',$productId)->find();
        if (!$product || !$mapping || $product['type']!=='server' || (int)$product['rel_id']!==(int)$mapping['server_id'] ||
            $product['pay_type']!=='recurring_prepayment' || (int)$product['auto_setup']!==0 ||
            (int)$product['natural_month_prepaid']!==0 || (int)$product['hidden']!==0 ||
            ((int)$product['stock_control']===1 && (int)$product['qty']<1)) { throw new \DomainException('商品尚未发布或计费配置不支持'); }
        $server=Db::name('server')->where('id',$mapping['server_id'])->find();
        $source=Db::name('module_ipipd_source')->where('server_id',$mapping['server_id'])->find();
        if (!$server || !$source || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0 ||
            hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$source['fingerprint']) { throw new \DomainException('上游接口配置已变化'); }
        $mappingResource=json_decode($mapping['resource'],true);
        if (!is_array($mappingResource) || !isset($mappingResource['countryCode'],$mappingResource['cityCode'],$mappingResource['businessType'],$mappingResource['ispType'],$mappingResource['tag'])) {
            throw new \DomainException('IPIPD 商品资源映射无效');
        }
        $pricing=ProductPricing::quoteMapped($product,$mapping,$days===null?null:(int)$days); $days=$pricing['days']; $price=$pricing['price'];
        $custom=$params['custom']??[];
        if (!is_array($custom)) throw new \DomainException('线路配置参数无效');
        $lineTag=$mappingResource['tag']; $cidr=''; $ispType=(int)$mappingResource['ispType'];
        if (array_key_exists('ipipd_isp_type',$custom)) {
            if (!is_scalar($custom['ipipd_isp_type']) || !in_array((string)$custom['ipipd_isp_type'],['1','2'],true)) throw new \DomainException('IP 类型参数无效');
            $ispType=(int)$custom['ipipd_isp_type'];
        }
        $selectedResource=$mappingResource; $selectedResource['ispType']=$ispType;
        if (array_key_exists('ipipd_line_tag',$custom)) {
            if (!is_scalar($custom['ipipd_line_tag'])) throw new \DomainException('线路配置参数无效');
            $lineTag=(string)$custom['ipipd_line_tag'];
        }
        if (array_key_exists('ipipd_cidr',$custom)) {
            if (!is_scalar($custom['ipipd_cidr'])) throw new \DomainException('网段配置参数无效');
            $cidr=trim((string)$custom['ipipd_cidr']);
        }
        // Validate the browser choice against the current upstream line/CIDR
        // catalogue. This is read-only and does not reserve or purchase stock.
        $selected=LineOptions::selected(new ApiClient($server['url'],$server['username'],aes_password_decode($server['password'])), $selectedResource, $lineTag, $cidr);
        return ['price'=>$price,'renew_price'=>$price,'base_price'=>$price,'base_renew_price'=>$price,
            'billing_cycle'=>$pricing['cycle'],'duration'=>$days*86400,'description'=>'IPIPD 独立实例 / '.$pricing['cycle'],
            'discount'=>'0.00','ontrial'=>false,'sub_host'=>[],'preview'=>[],
            'ipipd_isp_type'=>$ispType,'ipipd_line_tag'=>$selected['tag'],'ipipd_line_id'=>$selected['line_id'],'ipipd_cidr'=>$selected['cidr']];
    }
}
