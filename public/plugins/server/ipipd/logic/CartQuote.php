<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\CatalogRules;
use server\ipipd\lib\ProductGroup;

/** Native cart contract. New purchases and renewals use the native product price. */
class CartQuote
{
    public function calculate(array $params)
    {
        // Native product visibility and price remain the sales controls. A fresh
        // local stock count rejects a known-short batch before an order exists;
        // credential checks and procurement stay in the paid fulfillment worker.
        $id=$params['product']['id'] ?? null;
        $qty=$params['qty'] ?? null;
        $days=$params['custom']['days'] ?? null;
        $scene=$params['scene'] ?? 'buy';
        // Previews request a unit price. Custom fields cannot lower checkout qty.
        if ($scene==='cal_price' && ($qty===1 || $qty==='1') && is_array($params['custom'] ?? null)
            && array_key_exists('settle_qty', $params['custom'])) {
            $qty=$params['custom']['settle_qty'];
        }
        $quantityValid=(is_int($qty)||is_string($qty)) &&
            preg_match('/^[1-9][0-9]{0,9}$/D',(string)$qty) &&
            (int)$qty<=2147483647;
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id) ||
            !$quantityValid || ($days!==null && !in_array($days,[30,60,90,'30','60','90'],true)) ||
            !in_array($scene,['buy','cal_price'],true)) {
            throw new \DomainException('购买数量必须为正整数且在系统支持范围内');
        }
        $quantity=(int)$qty;
        $productId=(int)$id;
        // Inventory refresh is best-effort. An upstream outage retains the last
        // successful local count instead of inventing availability.
        try { StockSync::refreshProduct($productId); } catch (\Throwable $e) {}
        $product=Db::name('product')->where('id',$productId)->find();
        $mapping=Db::name('module_ipipd_product')->where('product_id',$productId)->find();
        if (!$product || !$mapping || $product['type']!=='server' || (int)$product['rel_id']!==(int)$mapping['server_id'] ||
            $product['pay_type']!=='recurring_prepayment' || (int)$product['auto_setup']!==0 ||
            (int)$product['natural_month_prepaid']!==0 || (int)$product['hidden']!==0) {
            throw new \DomainException('商品尚未发布或计费配置不支持');
        }
        $server=Db::name('server')->where('id',$mapping['server_id'])->find();
        if (!$server || $server['module']!=='ipipd') { throw new \DomainException('上游接口配置不存在'); }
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
            if ((isset($custom['ipipd_line_tag']) && $custom['ipipd_line_tag']!==$lineTag)
                || (isset($custom['ipipd_isp_type']) && !in_array($custom['ipipd_isp_type'],[$ispType,(string)$ispType],true))) {
                throw new \DomainException('线路配置已变化，请重新选择');
            }
            // Profit percentage is calculated from the selected route's own
            // cost. ProductPricing still validates the native product cycle.
            $price=ProductGroup::salePriceForVariant($mappingResource,$variantKey,$price);
            $availableCount=(int)($variant['available_count'] ?? 0);
        } else {
            foreach (['businessType','ispType','tag'] as $field) {
                if(!array_key_exists($field,$mappingResource))throw new \DomainException('IPIPD 商品资源映射无效');
            }
            $lineTag=$mappingResource['tag']; $ispType=(int)$mappingResource['ispType'];
            $selectedResource=$mappingResource;
            $availableCount=array_key_exists('available_count',$mapping) && $mapping['available_count']!==null
                ? (int)$mapping['available_count'] : null;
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
        $lineTag=CatalogRules::code($lineTag);
        if ($cidr!=='' && !preg_match('/^(?:[0-9]{1,3}\.){3}[0-9]{1,3}\/[0-9]{1,2}$/D',$cidr)) {
            throw new \DomainException('网段配置参数无效');
        }
        if ($availableCount!==null && $availableCount<$quantity) {
            throw new \DomainException('库存不足，当前线路仅剩 '.max(0,$availableCount).' 个');
        }
        if ($cidr!=='') {
            NetworkStock::check($mapping, $product, $selectedResource, $variantKey, $lineTag, $cidr, $quantity);
        }
        $selected=['tag'=>$lineTag,'line_id'=>'','cidr'=>$cidr];
        // Deliberately omit discount: returning a zero-valued module discount
        // tells IDCsmart that client-level discounts were already calculated.
        return ['price'=>$price,'renew_price'=>$price,'base_price'=>$price,'base_renew_price'=>$price,
            'billing_cycle'=>$pricing['cycle'],'duration'=>$days*86400,'description'=>'独立实例 / '.$pricing['cycle'],
            'ontrial'=>false,'sub_host'=>[],'preview'=>[],
            'ipipd_variant_key'=>$variantKey,'ipipd_isp_type'=>$ispType,'ipipd_line_tag'=>$selected['tag'],
            'ipipd_line_id'=>$selected['line_id'],'ipipd_cidr'=>$selected['cidr']];
    }

}
