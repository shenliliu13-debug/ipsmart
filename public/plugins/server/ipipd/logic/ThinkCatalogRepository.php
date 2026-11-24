<?php
namespace server\ipipd\logic;

use app\common\model\ProductModel;
use server\ipipd\lib\CatalogRepository;
use server\ipipd\lib\ProductGroup;
use think\facade\Db;

class ThinkCatalogRepository implements CatalogRepository
{
    public function attachClientMenu($serverId, array $productIds, $menuId) { return ClientMenu::attach($serverId,$productIds,$menuId); }
    public function savePreview($hash, array $payload, $expires)
    {
        Db::name('module_ipipd_preview')->insert(['token_hash'=>$hash,'payload'=>json_encode($payload,JSON_UNESCAPED_UNICODE),
            'result'=>null,'expires_at'=>$expires,'create_time'=>time()]);
    }
    public function transaction(callable $callback) { return Db::transaction($callback); }
    public function lockPreview($hash)
    {
        $row=Db::name('module_ipipd_preview')->where('token_hash',$hash)->lock(true)->find();
        if (!$row) { return null; }
        $storedResult=$row['result'];
        $row['payload']=json_decode($row['payload'],true);
        $row['result']=$storedResult===null ? null : json_decode($storedResult,true);
        if (!is_array($row['payload']) || ($storedResult!==null && !is_array($row['result']))) {
            throw new \DomainException('预览记录损坏，请重新查询');
        }
        return $row;
    }
    public function lockSource($serverId,$fingerprint)
    {
        // Serializes imports for the same source, including first-time binding, and blocks config races.
        $server=Db::name('server')->where('id',$serverId)->lock(true)->find();
        if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0 ||
            hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$fingerprint) {
            throw new \DomainException('接口已变更或停用，请重新查询');
        }
        $source=Db::name('module_ipipd_source')->where('server_id',$serverId)->lock(true)->find();
        if ($source && $source['fingerprint']!==$fingerprint) {
            throw new \DomainException('该接口已有其他上游身份的商品；换账户请新增接口，不要复用');
        }
        if (!$source) { Db::name('module_ipipd_source')->insert(['server_id'=>$serverId,'fingerprint'=>$fingerprint,'create_time'=>time()]); }
    }
    public function findMapping($key)
    {
        $row=Db::name('module_ipipd_product')->where('resource_key',$key)->find();
        if ($row) {
            $product=Db::name('product')->where('id',$row['product_id'])->find();
            if (!$product) {
                // IDCsmart prevents deletion of a product that is still in use.
                // A missing product is therefore a stale import record, not a
                // reason to block discovery. Treat the resource as unimported
                // and remove the orphan marker before it can be imported again.
                Db::name('module_ipipd_product')->where('resource_key',$key)->where('product_id',$row['product_id'])->delete();
                return null;
            }
            if ($product['type']!=='server' || (int)$product['rel_id']!==(int)$row['server_id']) {
                throw new \DomainException('已有映射的本地商品被删除或更换接口，请人工核实，未重新创建');
            }
            $row['product_name']=(string)$product['name'];
            $row['product_price']=$product['price'];
        }
        return $row;
    }
    public function createProduct(array $item)
    {
        $group=Db::name('product_group')->where('id',$item['product_group_id'])->where('parent_id','>',0)->find();
        if (!$group || in_array($group['type'] ?? '',['domain','ssl'],true)) { throw new \InvalidArgumentException('请选择普通二级商品分组'); }
        $resource=$item['resource'] ?? null;
        if (!is_array($resource)) { throw new \DomainException('商品线路配置缺失，未导入'); }
        // Profit pricing is calculated per route. The native starting price is
        // the cheapest route price and may legitimately be below the group's
        // most expensive upstream cost. Validate every route against its own
        // cost instead of comparing the starting price with the maximum cost.
        $pricing=ProductGroup::pricing($resource);
        $upstreamPrice=\server\ipipd\lib\CatalogRules::upstreamPrice($pricing['cost_basis']);
        $salePrice=\server\ipipd\lib\CatalogRules::salePrice($pricing['sale_price']);
        $currency=\server\ipipd\lib\CatalogRules::currency($item['currency'] ?? '');
        $siteCurrency=(string)configuration('currency_code');
        if ($siteCurrency==='' || strtoupper($siteCurrency)!==$currency) {
            throw new \DomainException('上游线路币种 '.$currency.' 与站点币种 '.($siteCurrency ?: '未设置').' 不一致，未导入');
        }
        $model=new ProductModel();
        $created=$model->createProduct(['name'=>$item['name'],'product_group_id'=>$item['product_group_id']]);
        $this->requireSuccess($created);
        $id=(int)$created['data']['product_id'];
        $this->requireSuccess($model->updateServer(['id'=>$id,'auto_setup'=>0,'type'=>'server','rel_id'=>$item['server_id'],'show'=>0]));
        $this->requireSuccess($model->updateProduct(['id'=>$id,'name'=>$item['name'],'product_group_id'=>$item['product_group_id'],
            'description'=>'',
            // IPIPD collects payment first and fulfills asynchronously. Native
            // stock control must not reject a valid sale merely because the
            // upstream is temporarily sold out, unavailable or awaiting funds.
            'hidden'=>0,'stock_control'=>0,'qty'=>(int)$item['available_count'],'pay_type'=>'recurring_prepayment','product_id'=>0,
            'price'=>$salePrice,'upgrade'=>[],'renew_rule'=>'due','auto_renew_in_advance'=>0,'sync_stock'=>0]));
        // Explicit exact-day marker; public updateProduct has no natural_month_prepaid parameter.
        $model->where('id',$id)->update(['natural_month_prepaid'=>0]);
        $model->setPriceCycle($id,$salePrice,'30 天');
        return $id;
    }
    private function requireSuccess($result)
    {
        if (!is_array($result) || ($result['status'] ?? null)!==200) { throw new \DomainException('平台商品创建或配置失败，本批导入已回滚'); }
    }
    public function saveMapping(array $mapping)
    {
        $mapping['resource']=json_encode($mapping['resource']);
        $mapping['prices']=json_encode($mapping['prices']);
        $mapping['create_time']=time();
        Db::name('module_ipipd_product')->insert($mapping);
    }
    public function migrateMapping($sourceKey,array $mapping)
    {
        if(!is_string($sourceKey)||!preg_match('/^[a-f0-9]{64}$/D',$sourceKey)||
            !isset($mapping['resource_key'],$mapping['product_id']))throw new \DomainException('旧商品映射迁移参数无效');
        $changed=Db::name('module_ipipd_product')->where('resource_key',$sourceKey)
            ->where('product_id',(int)$mapping['product_id'])->update([
                'resource_key'=>$mapping['resource_key'],
                'resource'=>json_encode($mapping['resource']),
                'prices'=>json_encode($mapping['prices']),
                'available_count'=>(int)$mapping['available_count'],
            ]);
        if($changed!==1)throw new \DomainException('旧商品映射已变化，请重新查询后再迁移');
    }
    public function appendMapping($key,$productId,array $resource,array $prices,$availableCount)
    {
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||(int)$productId<=0) {
            throw new \DomainException('追加线路映射参数无效');
        }
        $changed=Db::name('module_ipipd_product')->where('resource_key',$key)
            ->where('product_id',(int)$productId)->update([
                'resource'=>json_encode($resource),
                'prices'=>json_encode($prices),
                'available_count'=>(int)$availableCount,
            ]);
        if($changed!==1)throw new \DomainException('已有商品映射已变化，请重新查询后再追加');
    }
    public function completePreview($hash,array $result)
    {
        Db::name('module_ipipd_preview')->where('token_hash',$hash)->update(['result'=>json_encode($result)]);
    }
}
