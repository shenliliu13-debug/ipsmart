<?php
namespace server\ipipd\lib;

class CatalogService
{
    private $api, $repo, $serverId, $adminId, $clock;
    public function __construct(ApiClient $api, CatalogRepository $repo, $serverId, $adminId, callable $clock = null)
    {
        if ((int)$serverId<=0 || (int)$adminId<=0) { throw new \InvalidArgumentException('无效接口或管理员'); }
        $this->api=$api; $this->repo=$repo; $this->serverId=(int)$serverId; $this->adminId=(int)$adminId;
        $this->clock=$clock ?: function () { return time(); };
    }
    public function preview(array $query)
    {
        $query=CatalogRules::query($query);
        $rows=$this->groupRows(CatalogRules::rows($this->serverId,$query,$this->api->available($query)));
        foreach ($rows as $rowIndex => &$row) {
            $existing=$this->repo->findMapping($row['key']);
            $legacy=[];$legacyKeys=[];
            if (!$existing) {
                foreach ($row['variants'] as $variant) {
                    $legacyMapping=$this->repo->findMapping($variant['key']);
                    if($legacyMapping&&!isset($legacy[(int)$legacyMapping['product_id']])) {
                        $legacy[(int)$legacyMapping['product_id']]=$legacyMapping;
                        $legacyKeys[(int)$legacyMapping['product_id']]=$variant['key'];
                    }
                }
                if(count($legacy)>1)throw new \DomainException('该城市有多个旧版分线路商品，无法安全合并为一个商品组，请先人工处理');
                if(count($legacy)===1) {
                    $existing=reset($legacy);
                    $row['legacy_migration']=true;
                    $row['legacy_source_key']=$legacyKeys[(int)$existing['product_id']];
                }
            }
            $row['existing_product_id']=$existing ? (int)$existing['product_id'] : null;
            $row['existing_product_name']=$existing ? ($existing['product_name'] ?? null) : null;
            if ($existing&&empty($row['legacy_migration'])) {
                $this->hydrateExistingGroup($row,$existing);
                // New upstream routes are not part of an already imported
                // product until they have a stored, reviewed cost. Do not send
                // those unbound routes to the browser as unpriced variants.
                if(!$row['variants'])unset($rows[$rowIndex]);
            }
        }
        unset($row);
        $priced=$this->attachUpstreamPrices($query,$rows);
        $rows=$priced['rows'];
        $token=bin2hex(random_bytes(32)); $expires=call_user_func($this->clock)+600;
        $payload=['server_id'=>$this->serverId,'admin_id'=>$this->adminId,'fingerprint'=>$this->api->fingerprint(),'rows'=>$rows];
        $this->repo->savePreview(hash('sha256',$token),$payload,$expires);
        return [
            'preview_token'=>$token,
            'expires_at'=>$expires,
            'rows'=>$rows,
            'omitted_unpriced_variants'=>$priced['omitted_unpriced_variants'],
        ];
    }
    /**
     * Capture the documented line price in the server-held preview. The
     * browser never supplies this value and later imports cannot alter it.
     * Existing products are skipped because their operator-set price must win.
     */
    private function attachUpstreamPrices(array $query,array $rows)
    {
        $needed=[];$wanted=[];$omitted=0;
        foreach($rows as $row) {
            if(($row['existing_product_id'] ?? null)!==null&&empty($row['legacy_migration']))continue;
            foreach($row['variants'] as $variant) {
                $needed[$variant['businessType']]=true;
                $wanted[$variant['key']]=true;
            }
        }
        if(!$needed)return ['rows'=>$rows,'omitted_unpriced_variants'=>0];
        $prices=[];$currencies=[];
        foreach(array_keys($needed) as $business) {
            $base=$query;$base['businessType']=$business;$base['current']=0;$base['size']=100;
            $current=0;$total=null;$seen=0;
            do {
                $base['current']=$current;
                $page=$this->api->lines($base);
                if($total===null)$total=$page['total'];
                if($page['total']!==$total)throw new \DomainException('上游线路价格目录在读取过程中发生变化，请重新查询');
                if($total>1000)throw new \DomainException('上游线路过多，请改为按城市查询后再导入');
                foreach($page['records'] as $line) {
                    if(!is_array($line))throw new \DomainException('上游线路价格格式异常');
                    $country=CatalogRules::code($line['countryCode'] ?? '');
                    $city=CatalogRules::code($line['cityCode'] ?? '');
                    $lineBusiness=array_key_exists('businessTypeCode',$line) ?
                        CatalogRules::code($line['businessTypeCode']) :
                        (array_key_exists('businessType',$line) ? CatalogRules::code($line['businessType']) : $business);
                    if($lineBusiness!==$business)throw new \DomainException('上游线路业务类型与价格查询条件不一致');
                    $tag=CatalogRules::code($line['tag'] ?? '');
                    $isp=$line['ispType'] ?? null;
                    if(!in_array($isp,[1,2,'1','2'],true))throw new \DomainException('上游线路 ISP 格式异常');
                    if(($line['active'] ?? true)===false)continue;
                    $key=ProductGroup::variantKey($this->serverId,$country,$city,$lineBusiness,(int)$isp,$tag);
                    if(!isset($wanted[$key]))continue;
                    try {
                        $price=CatalogRules::upstreamPrice($line['price'] ?? null);
                        $currency=CatalogRules::currency($line['currency'] ?? '');
                    } catch (\DomainException $e) {
                        // A single upstream route without a trustworthy cost must
                        // not abort every other route returned by a broad query.
                        // Omit only that route from the preview so it cannot be
                        // imported with a fabricated or missing price.
                        unset($prices[$key],$currencies[$key]);
                        continue;
                    }
                    if((isset($prices[$key])&&$prices[$key]!==$price)||
                        (isset($currencies[$key])&&$currencies[$key]!==$currency)) {
                        throw new \DomainException('上游同一资源返回了多个价格，请先按城市查询后再导入');
                    }
                    $prices[$key]=$price;$currencies[$key]=$currency;
                }
                $seen+=count($page['records']);$current++;
                if($total>0&&$page['records']===[]&&$seen<$total)throw new \DomainException('上游线路分页未返回完整价格目录');
            } while($seen<$total);
        }
        foreach($rows as $rowIndex=>&$row) {
            if(($row['existing_product_id'] ?? null)!==null&&empty($row['legacy_migration']))continue;
            $currency=null;
            $kept=[];
            foreach($row['variants'] as &$variant) {
                $key=$variant['key'];
                if(!isset($prices[$key],$currencies[$key])) {
                    $omitted++;
                    continue;
                }
                if($currency!==null&&$currency!==$currencies[$key])throw new \DomainException('同一商品组的线路币种不一致，未生成预览');
                $currency=$currencies[$key];
                $variant['upstream_price']=$prices[$key];
                $variant['currency']=$currency;
                $kept[]=$variant;
            }
            unset($variant);
            if(!$kept) {
                unset($rows[$rowIndex]);
                continue;
            }
            $row['variants']=$kept;
            $this->summarizeGroup($row);
        }
        unset($row);
        return ['rows'=>array_values($rows),'omitted_unpriced_variants'=>$omitted];
    }

    private function groupRows(array $rows)
    {
        $groups=[];
        foreach($rows as $row) {
            $resource=$row['resource'];
            $groupKey=ProductGroup::key($this->serverId,$resource['countryCode'],$resource['cityCode']);
            if(!isset($groups[$groupKey])) {
                $groups[$groupKey]=[
                    'key'=>$groupKey,
                    'group_key'=>$groupKey,
                    'name'=>'IPIPD '.$row['city_name'],
                    'city_name'=>$row['city_name'],
                    'resource'=>[
                        'countryCode'=>CatalogRules::code((string)$resource['countryCode']),
                        'cityCode'=>CatalogRules::code((string)$resource['cityCode']),
                    ],
                    'available_count'=>0,
                    'upstream_price'=>null,
                    'currency'=>null,
                    'variants'=>[],
                ];
            }
            if($groups[$groupKey]['resource']['countryCode']!==$resource['countryCode'] ||
                $groups[$groupKey]['resource']['cityCode']!==$resource['cityCode']) {
                throw new \DomainException('上游同一商品组返回了不一致的地区条件');
            }
            $variant=[
                'key'=>$row['key'],
                'businessType'=>$resource['businessType'],
                'ispType'=>(int)$resource['ispType'],
                'tag'=>$resource['tag'],
                'available_count'=>(int)$row['available_count'],
            ];
            $groups[$groupKey]['variants'][]=$variant;
            $groups[$groupKey]['available_count']=max($groups[$groupKey]['available_count'],$variant['available_count']);
        }
        foreach($groups as &$group)$this->summarizeGroup($group);
        unset($group);
        return array_values($groups);
    }

    private function summarizeGroup(array &$group)
    {
        $stock=0;$cost=null;$currency=null;
        foreach($group['variants'] as $variant) {
            $stock=max($stock,(int)$variant['available_count']);
            if(!isset($variant['upstream_price']))continue;
            $price=CatalogRules::upstreamPrice($variant['upstream_price']);
            if($cost===null||bccomp($price,$cost,2)>0)$cost=$price;
            if(isset($variant['currency'])) {
                $variantCurrency=CatalogRules::currency($variant['currency']);
                if($currency!==null&&$currency!==$variantCurrency)throw new \DomainException('同一商品组的线路币种不一致，未生成预览');
                $currency=$variantCurrency;
            }
        }
        $group['available_count']=$stock;
        if($cost!==null)$group['upstream_price']=$cost;
        if($currency!==null)$group['currency']=$currency;
    }

    private function hydrateExistingGroup(array &$group,array $mapping)
    {
        $resource=$mapping['resource'] ?? null;
        if(is_string($resource))$resource=json_decode($resource,true);
        if(!is_array($resource))throw new \DomainException('已有商品组映射无效');
        $stored=[];
        foreach(ProductGroup::variants($resource) as $variant)$stored[$variant['key']]=$variant;
        $kept=[];
        foreach($group['variants'] as &$variant) {
            if(!isset($stored[$variant['key']]))continue;
            $variant['upstream_price']=$stored[$variant['key']]['upstream_cost'];
            $variant['available_count']=$stored[$variant['key']]['available_count'];
            $kept[]=$variant;
        }
        unset($variant);
        $group['variants']=$kept;
        if(isset($resource['pricing'])&&is_array($resource['pricing']))$group['pricing']=$resource['pricing'];
        $this->summarizeGroup($group);
    }
    /** Combine only server-held snapshots; never accept browser-supplied stock or identities. */
    public function mergePreviews($tokens)
    {
        if(!is_array($tokens)||!$tokens||count($tokens)>100)throw new \InvalidArgumentException('请选择 1–100 项资源后导入');
        foreach($tokens as $token)if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new \InvalidArgumentException('无效预览');
        $tokens=array_values(array_unique($tokens));sort($tokens);
        if(count($tokens)===1)return $tokens[0];
        $merged=hash('sha256','ipipd-catalog-merge-v1:'.implode(':',$tokens));
        return $this->repo->transaction(function()use($tokens,$merged) {
            $existing=$this->repo->lockPreview(hash('sha256',$merged));
            if($existing) {
                $data=$existing['payload'];
                if($data['server_id']!==$this->serverId||$data['admin_id']!==$this->adminId||$data['fingerprint']!==$this->api->fingerprint())throw new \DomainException('预览归属或接口已变化');
                return $merged; // import checks expiry or replays the already committed, immutable intent.
            }
            $rows=[];$expires=PHP_INT_MAX;
            foreach($tokens as $token) {
                $preview=$this->repo->lockPreview(hash('sha256',$token));
                if(!$preview||$preview['expires_at']<=call_user_func($this->clock))throw new \DomainException('部分库存预览已过期，请缩小筛选范围后重新查询');
                $data=$preview['payload'];
                if($data['server_id']!==$this->serverId||$data['admin_id']!==$this->adminId||$data['fingerprint']!==$this->api->fingerprint())throw new \DomainException('预览归属或接口已变化');
                $expires=min($expires,$preview['expires_at']);
                foreach($data['rows'] as $row) {
                    $rows=$this->mergeGroupRow($rows,$row);
                    if(count($rows)>10000)throw new \DomainException('商品组过多，请缩小筛选范围');
                }
            }
            $this->repo->savePreview(hash('sha256',$merged),[
                'server_id'=>$this->serverId,'admin_id'=>$this->adminId,'fingerprint'=>$this->api->fingerprint(),'rows'=>array_values($rows)],$expires);
            return $merged;
        });
    }

    private function mergeGroupRow(array $groups,array $row)
    {
        $key=$row['key'] ?? null;
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!isset($row['variants'])||!is_array($row['variants'])) {
            throw new \DomainException('预览商品组格式异常，请重新查询');
        }
        $incomingVariants=$row['variants'];
        if(!isset($groups[$key])) {
            $row['variants']=[];
            $groups[$key]=$row;
            $incoming=[];
        } else {
            if(($groups[$key]['resource']['countryCode']??null)!==($row['resource']['countryCode']??null) ||
                ($groups[$key]['resource']['cityCode']??null)!==($row['resource']['cityCode']??null)) {
                throw new \DomainException('合并预览中的商品组身份不一致，请重新查询');
            }
            $currentProductId=(int)($groups[$key]['existing_product_id']??0);
            $incomingProductId=(int)($row['existing_product_id']??0);
            if($currentProductId>0&&$incomingProductId>0&&$currentProductId!==$incomingProductId) {
                throw new \DomainException('该城市有多个旧版分线路商品，无法安全合并为一个商品组，请先人工处理');
            }
            if($currentProductId===0&&$incomingProductId>0) {
                $groups[$key]['existing_product_id']=$incomingProductId;
                $groups[$key]['existing_product_name']=$row['existing_product_name']??null;
                if(!empty($row['legacy_migration'])) {
                    $groups[$key]['legacy_migration']=true;
                    $groups[$key]['legacy_source_key']=$row['legacy_source_key']??null;
                }
            }
            $incoming=[];
            foreach($groups[$key]['variants'] as $variant)$incoming[$variant['key']]=true;
        }
        foreach($incomingVariants as $variant) {
            $variantKey=$variant['key'] ?? null;
            if(!is_string($variantKey)||!preg_match('/^[a-f0-9]{64}$/D',$variantKey))throw new \DomainException('预览线路标识异常，请重新查询');
            if(isset($incoming[$variantKey]))throw new \DomainException('合并预览存在重复线路，请重新查询');
            $incoming[$variantKey]=true;
            $groups[$key]['variants'][]=$variant;
        }
        $this->summarizeGroup($groups[$key]);
        return $groups;
    }
    public function import($token, $groupId, array $selected, $menuId=0)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token) || (int)$groupId<=0 || !$selected || count($selected)>100) {
            throw new \InvalidArgumentException('请选择分组和 1–100 个城市商品组');
        }
        $hash=hash('sha256',$token);
        // Import only a city-level group identity and one pricing rule for the
        // whole group. Route identity, cost and stock always come from the
        // server-held preview.
        $selection=[];
        foreach ($selected as $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || isset($selection[$item['key']])) { throw new \InvalidArgumentException('导入项重复或格式错误'); }
            if (array_key_exists('prices',$item)) throw new \InvalidArgumentException('导入不接收周期价目表，请刷新页面');
            if (($item['preserve'] ?? false)===true) {
                $selection[$item['key']]=['preserve'=>true];
            } else {
                $options=['name'=>CatalogRules::name($item['name'] ?? '')];
                $mode=$item['pricing_mode'] ?? (array_key_exists('sale_price',$item) ? 'fixed' : 'profit_percent');
                $value=$item['pricing_value'] ?? ($item['sale_price'] ?? '0');
                if(!in_array($mode,['profit_percent','fixed'],true))throw new \InvalidArgumentException('计价方式无效');
                $options['pricing_mode']=$mode;
                $options['pricing_value']=$value;
                $selection[$item['key']]=$options;
            }
        }
        ksort($selection);
        if (!is_int($menuId) || $menuId<0) { throw new \InvalidArgumentException('无效客户中心栏目'); }
        $intent=hash('sha256',json_encode($menuId ? [(int)$groupId,$selection,$menuId] : [(int)$groupId,$selection]));
        return $this->repo->transaction(function () use ($hash,$selection,$groupId,$intent,$menuId) {
            $preview=$this->repo->lockPreview($hash);
            if (!$preview) { throw new \DomainException('预览不存在，请重新查询'); }
            $data=$preview['payload'];
            if ($data['server_id']!==$this->serverId || $data['admin_id']!==$this->adminId || $data['fingerprint']!==$this->api->fingerprint()) {
                throw new \DomainException('预览与当前管理员或接口身份不一致');
            }
            if ($preview['result'] !== null) {
                if ($preview['result']['intent']!==$intent) { throw new \DomainException('该预览已用于另一组导入参数，请重新查询'); }
                return $preview['result']['data'];
            }
            if ($preview['expires_at']<=call_user_func($this->clock)) { throw new \DomainException('预览已过期，请重新查询库存'); }
            $this->repo->lockSource($this->serverId,$data['fingerprint']);
            $rows=array_column($data['rows'],null,'key'); $result=[];
            foreach ($selection as $key=>$options) {
                if (!isset($rows[$key])) { throw new \DomainException('选中商品组不属于本次预览'); }
                $existing=$this->repo->findMapping($key);
                if ($existing&&empty($rows[$key]['legacy_migration'])) {
                    $result[]=['key'=>$key,'product_id'=>(int)$existing['product_id'],'action'=>'preserved'];
                    continue;
                }
                $item=$rows[$key];
                $legacySource=$item['legacy_source_key'] ?? '';
                if(!$existing&&$legacySource!=='')$existing=$this->repo->findMapping($legacySource);
                if(!$existing&&$legacySource==='') {
                    $legacyProducts=[];
                    foreach($item['variants'] as $variant) {
                        $legacyMapping=$this->repo->findMapping($variant['key']);
                        if($legacyMapping)$legacyProducts[(int)$legacyMapping['product_id']]=$variant['key'];
                    }
                    if(count($legacyProducts)>1)throw new \DomainException('该城市有多个旧版分线路商品，无法安全合并为一个商品组，请先人工处理');
                    if(count($legacyProducts)===1) {
                        $existing=$this->repo->findMapping(reset($legacyProducts));
                        $legacySource=reset($legacyProducts);
                    }
                }
                if(!$existing&&isset($options['preserve']))throw new \DomainException('该商品组尚无本地商品，不能按保留模式导入');
                $item['name']=$existing?($existing['product_name']??$item['name']):$options['name'];
                $currency=null;$storedVariants=[];
                foreach($item['variants'] as $variant) {
                    if(!isset($variant['key'],$variant['businessType'],$variant['ispType'],$variant['tag'],$variant['upstream_price'],$variant['currency'])) {
                        throw new \DomainException('该商品组缺少线路价格，请重新查询后再导入');
                    }
                    $variantCurrency=CatalogRules::currency($variant['currency']);
                    if($currency!==null&&$currency!==$variantCurrency)throw new \DomainException('同一商品组的线路币种不一致，未导入');
                    $currency=$variantCurrency;
                    $storedVariants[]=[
                        'key'=>$variant['key'],
                        'businessType'=>CatalogRules::code((string)$variant['businessType']),
                        'ispType'=>(int)$variant['ispType'],
                        'tag'=>CatalogRules::code((string)$variant['tag']),
                        'upstream_cost'=>CatalogRules::upstreamPrice($variant['upstream_price']),
                        'available_count'=>(int)$variant['available_count'],
                    ];
                }
                if(!$storedVariants||$currency===null)throw new \DomainException('该商品组没有可导入线路');
                if($existing) {
                    // A legacy per-line product becomes a city group without
                    // editing the operator-owned native product. Preserve its
                    // current native price, but only when that price covers the
                    // most expensive route now exposed by the group.
                    $nativePrice=CatalogRules::salePrice($existing['product_price'] ?? null);
                    $maximumCost=ProductGroup::maxCost($storedVariants);
                    if(bccomp($nativePrice,$maximumCost,2)<0) {
                        throw new \DomainException(
                            '旧版商品当前售价 '.$nativePrice.' 低于城市组最高成本 '.$maximumCost.
                            '，请先在 IDCsmart 商品信息中调价，再重新查询导入'
                        );
                    }
                    $pricing=ProductGroup::price('fixed',$nativePrice,$storedVariants);
                } else {
                    $pricing=ProductGroup::price($options['pricing_mode'],$options['pricing_value'],$storedVariants);
                }
                foreach($storedVariants as &$storedVariant) {
                    if(!isset($pricing['variant_prices'][$storedVariant['key']])) {
                        throw new \DomainException('商品线路售价计算不完整，未导入');
                    }
                    $storedVariant['sale_price']=$pricing['variant_prices'][$storedVariant['key']];
                }
                unset($storedVariant);
                $item['resource']=[
                    'countryCode'=>CatalogRules::code((string)$item['resource']['countryCode']),
                    'cityCode'=>CatalogRules::code((string)$item['resource']['cityCode']),
                    'variants'=>$storedVariants,
                    'pricing'=>$pricing,
                ];
                $item['upstream_price']=$pricing['cost_basis'];
                $item['sale_price']=$pricing['sale_price'];
                $priceMaximum=null;
                foreach($pricing['variant_prices'] as $variantPrice) {
                    if($priceMaximum===null||bccomp($variantPrice,$priceMaximum,2)>0)$priceMaximum=$variantPrice;
                }
                $item['currency']=$currency;
                $item['prices']=[30=>$pricing['cost_basis']];
                $item['available_count']=(int)$item['available_count'];
                $item['server_id']=$this->serverId; $item['product_group_id']=(int)$groupId;
                if($existing) {
                    $this->repo->migrateMapping($legacySource,[
                        'resource_key'=>$key,
                        'server_id'=>$this->serverId,
                        'product_id'=>(int)$existing['product_id'],
                        'resource'=>$item['resource'],
                        'prices'=>$item['prices'],
                        'available_count'=>$item['available_count'],
                    ]);
                    $result[]=['key'=>$key,'product_id'=>(int)$existing['product_id'],'action'=>'migrated_preserved',
                        'price'=>$item['sale_price'],'upstream_price'=>$item['upstream_price'],'currency'=>$item['currency'],
                        'price_max'=>$priceMaximum,'variant_count'=>count($storedVariants)];
                    continue;
                }
                $productId=$this->repo->createProduct($item);
                $this->repo->saveMapping(['resource_key'=>$key,'server_id'=>$this->serverId,'product_id'=>$productId,
                    'resource'=>$item['resource'],'prices'=>$item['prices'],'available_count'=>$item['available_count']]);
                $result[]=['key'=>$key,'product_id'=>$productId,'action'=>'created_published',
                    'price'=>$item['sale_price'],'upstream_price'=>$item['upstream_price'],'currency'=>$item['currency'],
                    'price_max'=>$priceMaximum,'variant_count'=>count($storedVariants)];
            }
            $data=['items'=>$result];
            if ($menuId) { $data['client_menu']=$this->repo->attachClientMenu($this->serverId,array_column($result,'product_id'),$menuId); }
            $this->repo->completePreview($hash,['intent'=>$intent,'data'=>$data]);
            return $data;
        });
    }
}
