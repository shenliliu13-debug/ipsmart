<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\ApiClient;
use server\ipipd\lib\LineOptions;
use server\ipipd\lib\ProductGroup;

/** Native cart contract. New purchases and renewals use the native product price. */
class CartQuote
{
    public function calculate(array $params)
    {
        // Native product visibility, price and stock are the sales controls.
        // Fulfillment and credential-encryption gates apply only later, before
        // payment/procurement, so they must never block adding to the cart.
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
        if (!is_array($mappingResource) || !isset($mappingResource['countryCode'],$mappingResource['cityCode'])) {
            throw new \DomainException('IPIPD 商品资源映射无效');
        }
        $pricing=ProductPricing::quoteMapped($product,$mapping,$days===null?null:(int)$days);
        $days=$pricing['days']; $price=$pricing['price'];
        $custom=$params['custom']??[];
        if (!is_array($custom)) throw new \DomainException('线路配置参数无效');
        $variantKey='';
        if(ProductGroup::isGrouped($mappingResource)) {
            if(!is_string($custom['ipipd_variant_key'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$custom['ipipd_variant_key'])) {
                throw new \DomainException('请选择商品线路');
            }
            $variantKey=$custom['ipipd_variant_key'];
            $variant=ProductGroup::variant($mappingResource,$variantKey);
            $selectedResource=ProductGroup::resourceForVariant($mappingResource,$variant);
            $lineTag=$variant['tag'];
            $ispType=(int)$variant['ispType'];
            // Profit percentage is calculated from the selected route's own
            // cost. ProductPricing still validates the native product cycle.
            $price=ProductGroup::salePriceForVariant($mappingResource,$variantKey,$price);
        } else {
            foreach (['businessType','ispType','tag'] as $field) {
                if(!array_key_exists($field,$mappingResource))throw new \DomainException('IPIPD 商品资源映射无效');
            }
            $lineTag=$mappingResource['tag']; $ispType=(int)$mappingResource['ispType'];
            $selectedResource=$mappingResource;
        }
        $cidr='';
        if (!$variantKey && array_key_exists('ipipd_isp_type',$custom)) {
            if (!is_scalar($custom['ipipd_isp_type']) || !in_array((string)$custom['ipipd_isp_type'],['1','2'],true)) throw new \DomainException('IP 类型参数无效');
            $ispType=(int)$custom['ipipd_isp_type'];
            $selectedResource['ispType']=$ispType;
        }
        if (!$variantKey && array_key_exists('ipipd_line_tag',$custom)) {
            if (!is_scalar($custom['ipipd_line_tag'])) throw new \DomainException('线路配置参数无效');
            $lineTag=(string)$custom['ipipd_line_tag'];
            $selectedResource['tag']=$lineTag;
        }
        if (array_key_exists('ipipd_cidr',$custom)) {
            if (!is_scalar($custom['ipipd_cidr'])) throw new \DomainException('网段配置参数无效');
            $cidr=trim((string)$custom['ipipd_cidr']);
        }
        // Validate the browser choice against the current upstream line/CIDR
        // catalogue. This is read-only and does not reserve or purchase stock.
        $selected=LineOptions::selected(new ApiClient($server['url'],$server['username'],aes_password_decode($server['password'])), $selectedResource, $lineTag, $cidr);
        // Deliberately omit discount: returning a zero-valued module discount
        // tells IDCsmart that client-level discounts were already calculated.
        return ['price'=>$price,'renew_price'=>$price,'base_price'=>$price,'base_renew_price'=>$price,
            'billing_cycle'=>$pricing['cycle'],'duration'=>$days*86400,'description'=>'IPIPD 独立实例 / '.$pricing['cycle'],
            'ontrial'=>false,'sub_host'=>[],'preview'=>[],
            'ipipd_variant_key'=>$variantKey,'ipipd_isp_type'=>$ispType,'ipipd_line_tag'=>$selected['tag'],
            'ipipd_line_id'=>$selected['line_id'],'ipipd_cidr'=>$selected['cidr']];
    }
}
