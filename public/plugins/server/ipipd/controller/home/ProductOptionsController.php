<?php
namespace server\ipipd\controller\home;

use app\event\controller\BaseController;
use server\ipipd\lib\CatalogRules;
use server\ipipd\lib\LineOptions;
use server\ipipd\lib\ProductGroup;
use server\ipipd\logic\ServerProvider;
use server\ipipd\logic\StockSync;
use think\facade\Cache;
use think\facade\Db;

/** Customer-facing read-only line/CIDR catalogue for an imported product. */
class ProductOptionsController extends BaseController
{
    public function index()
    {
        $headers=['Cache-Control'=>'no-store, private','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff'];
        try {
            $id=$this->request->param('product_id');
            if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id)) throw new \InvalidArgumentException('无效商品 ID');
            $mapping=Db::name('module_ipipd_product')->where('product_id',(int)$id)->find();
            $product=Db::name('product')->where('id',(int)$id)->find();
            if (!$mapping || !$product || $product['type']!=='server' || (int)$product['rel_id']!==(int)$mapping['server_id']) {
                throw new \DomainException('商品暂不可用或配置已变化');
            }
            if ($product['pay_type']!=='recurring_prepayment' || (int)$product['auto_setup']!==0 ||
                (int)$product['natural_month_prepaid']!==0 || (int)$product['hidden']!==0) {
                throw new \DomainException('商品尚未发布或计费配置不支持');
            }
            StockSync::refreshProduct((int)$id);
            $product=Db::name('product')->where('id',(int)$id)->find();
            if (!$product) throw new \DomainException('商品暂不可用');
            $resource=json_decode($mapping['resource'],true);
            if (!is_array($resource)) throw new \DomainException('商品配置无效');
            $grouped=ProductGroup::isGrouped($resource);
            $required=$grouped?['countryCode','cityCode']:['countryCode','cityCode','businessType','ispType','tag'];
            foreach($required as $field)if(!array_key_exists($field,$resource))throw new \DomainException('商品配置无效');
            $cacheKey='ipipd_public_options_v1_'.hash('sha256',(int)$id."\n".$mapping['resource']."\n".(string)($product['update_time']??''));
            $options=Cache::get($cacheKey);
            $client=null;
            try { $client=ServerProvider::client((int)$mapping['server_id']); } catch (\Throwable $ignored) {}
            $ispTypes=Cache::get($cacheKey.'_isp_types');
            if (!is_array($ispTypes)) {
                $ispTypes=[];
                if($grouped) {
                    $byType=[];
                    foreach(ProductGroup::variants($resource) as $variant) {
                        $variantResource=ProductGroup::resourceForVariant($resource,$variant);
                        try{
                            if (!$client) throw new \DomainException('upstream unavailable');
                            $variantOptions=LineOptions::forVariant($client,$variantResource);
                        }
                        catch(\Throwable $ignored){
                            // The imported route remains selectable while the
                            // upstream catalogue is temporarily unavailable.
                            $variantOptions=[[
                                'tag'=>$variant['tag'],
                                'tag_name'=>$variant['tag'],
                                'line_id'=>'',
                                'line_name'=>$variant['tag'],
                                'available_count'=>$variant['available_count'],
                                'cidrs'=>[],
                            ]];
                        }
                        foreach($variantOptions as $option) {
                            $option['variant_key']=$variant['key'];
                            $option['business_type']=$variant['businessType'];
                            $option['isp_type']=(int)$variant['ispType'];
                            $option['sale_price']=ProductGroup::salePriceForVariant($resource,$variant['key'],$product['price']);
                            $byType[(int)$variant['ispType']][]=$option;
                        }
                    }
                    ksort($byType);
                    foreach($byType as $ispType=>$typeOptions) {
                        if($typeOptions)$ispTypes[]=['isp_type'=>$ispType,
                            'isp_name'=>$ispType===2?'原生 IP':'广播 IP','options'=>array_values($typeOptions)];
                    }
                } else {
                    foreach ([1,2] as $ispType) {
                        $typeResource=$resource; $typeResource['ispType']=$ispType;
                        try {
                            if (!$client) throw new \DomainException('upstream unavailable');
                            $typeOptions=LineOptions::forResource($client,$typeResource);
                            if ($typeOptions) $ispTypes[]=['isp_type'=>$ispType,
                                'isp_name'=>$ispType===2?'原生 IP':'广播 IP','options'=>$typeOptions];
                        } catch (\Throwable $ignored) {
                            $ispTypes[]=['isp_type'=>$ispType,'isp_name'=>$ispType===2?'原生 IP':'广播 IP','options'=>[[
                                'tag'=>$typeResource['tag'],'tag_name'=>$typeResource['tag'],'line_id'=>'',
                                'line_name'=>$typeResource['tag'],'available_count'=>(int)$mapping['available_count'],'cidrs'=>[],
                            ]]];
                        }
                    }
                }
                Cache::set($cacheKey.'_isp_types',$ispTypes,30);
            }
            $defaultIsp=$grouped?(int)($ispTypes[0]['isp_type'] ?? 2):(int)$resource['ispType'];
            $defaultType=null;
            foreach ($ispTypes as $type) if ((int)$type['isp_type']===$defaultIsp) { $defaultType=$type; break; }
            if (!$defaultType && $ispTypes) { $defaultType=$ispTypes[0]; $defaultIsp=(int)$defaultType['isp_type']; }
            if (!$defaultType) throw new \DomainException('当前商品没有可用 IP 类型');
            $options=$defaultType['options'];
            $defaultVariantKey=$grouped?(string)($options[0]['variant_key'] ?? ''):'';
            $region=['country_code'=>(string)$resource['countryCode'],'city_code'=>(string)$resource['cityCode'],
                'country_name'=>(string)$resource['countryCode'],'city_name'=>(string)$resource['cityCode']];
            // Region labels are display metadata. Keep line availability usable
            // if the optional location tree is temporarily unavailable.
            try {
                $serverIdentity=Db::name('server')->where('id',(int)$mapping['server_id'])->value('username');
                $directoryKey='ipipd_public_directory_v1_'.hash('sha256',(int)$mapping['server_id'].'\n'.(string)$serverIdentity);
                $directory=Cache::get($directoryKey);
                if (!is_array($directory)) {
                    $directory=\server\ipipd\lib\CatalogDirectory::locations($client->locations());
                    Cache::set($directoryKey,$directory,300);
                }
                foreach (($directory['cities']??[]) as $city) {
                    if (($city['code']??'')===$resource['cityCode']) {
                        $region['country_name']=(string)($city['country_name']??$region['country_name']);
                        $region['city_name']=(string)($city['name']??$region['city_name']);
                        break;
                    }
                }
            } catch (\Throwable $ignored) { }
            $ispType=(int)$defaultIsp;
            $defaultTag=$grouped?(string)($options[0]['tag'] ?? 'NONE'):CatalogRules::code($resource['tag']);
            return json(['status'=>200,'msg'=>'线路读取成功','data'=>['product_id'=>(int)$id,
                'product_name'=>(string)$product['name'],'city_code'=>$resource['cityCode'],
                'country_code'=>$resource['countryCode'],'country_name'=>$region['country_name'],
                'currency_code'=>(string)configuration('currency_code'),
                'city_name'=>$region['city_name'],'isp_type'=>$ispType,
                'isp_name'=>$ispType===2?'原生 IP':($ispType===1?'广播 IP':'未知 IP 类型'),
                'region'=>$region,'default_isp_type'=>$defaultIsp,'isp_types'=>$ispTypes,
                'default_tag'=>$defaultTag,'default_variant_key'=>$defaultVariantKey,
                'grouped'=>$grouped,'options'=>$options]],200,$headers);
        } catch (\InvalidArgumentException $e) { return json(['status'=>400,'msg'=>$e->getMessage()],200,$headers); }
        catch (\DomainException $e) { return json(['status'=>400,'msg'=>$e->getMessage()],200,$headers); }
        catch (\Throwable $e) { return json(['status'=>400,'msg'=>'线路暂时无法读取，请稍后重试'],200,$headers); }
    }
}
