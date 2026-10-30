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
        $rows=CatalogRules::rows($this->serverId,$query,$this->api->available($query));
        foreach ($rows as &$row) {
            $existing=$this->repo->findMapping($row['key']);
            $row['existing_product_id']=$existing ? (int)$existing['product_id'] : null;
            $row['existing_product_name']=$existing ? ($existing['product_name'] ?? null) : null;
        }
        unset($row);
        $rows=$this->attachUpstreamPrices($query,$rows);
        $token=bin2hex(random_bytes(32)); $expires=call_user_func($this->clock)+600;
        $payload=['server_id'=>$this->serverId,'admin_id'=>$this->adminId,'fingerprint'=>$this->api->fingerprint(),'rows'=>$rows];
        $this->repo->savePreview(hash('sha256',$token),$payload,$expires);
        return ['preview_token'=>$token,'expires_at'=>$expires,'rows'=>$rows,'sales_enabled'=>false];
    }
    /**
     * Capture the documented line price in the server-held preview. The
     * browser never supplies this value and later imports cannot alter it.
     * Existing products are skipped because their operator-set price must win.
     */
    private function attachUpstreamPrices(array $query,array $rows)
    {
        $needed=[];
        foreach($rows as $row) {
            if(($row['existing_product_id'] ?? null)===null)$needed[$row['resource']['businessType']]=true;
        }
        if(!$needed)return $rows;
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
                    $key=hash('sha256',json_encode([(int)$this->serverId,$city,$lineBusiness,(int)$isp,$tag]));
                    $price=CatalogRules::upstreamPrice($line['price'] ?? null);
                    $currency=CatalogRules::currency($line['currency'] ?? '');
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
        foreach($rows as &$row) {
            if(($row['existing_product_id'] ?? null)!==null)continue;
            $key=$row['key'];
            if(!isset($prices[$key],$currencies[$key]))throw new \DomainException('无法获取该资源的上游价格，未生成预览；请刷新后重试');
            $row['upstream_price']=$prices[$key];
            $row['currency']=$currencies[$key];
        }
        unset($row);
        return $rows;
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
                    if(isset($rows[$row['key']]))throw new \DomainException('合并预览存在重复资源，请重新查询');
                    $rows[$row['key']]=$row;
                    if(count($rows)>10000)throw new \DomainException('资源过多，请缩小筛选范围');
                }
            }
            $this->repo->savePreview(hash('sha256',$merged),[
                'server_id'=>$this->serverId,'admin_id'=>$this->adminId,'fingerprint'=>$this->api->fingerprint(),'rows'=>array_values($rows)],$expires);
            return $merged;
        });
    }
    public function import($token, $groupId, array $selected, $menuId=0)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token) || (int)$groupId<=0 || !$selected || count($selected)>100) {
            throw new \InvalidArgumentException('请选择分组和 1–100 项预览资源');
        }
        $hash=hash('sha256',$token);
        // Import only resource identity and local naming. Reject stale pricing UIs before mutation.
        $selection=[];
        foreach ($selected as $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || isset($selection[$item['key']])) { throw new \InvalidArgumentException('导入项重复或格式错误'); }
            if (array_key_exists('prices',$item)) throw new \InvalidArgumentException('导入不再接收浏览器价格，请刷新页面；首次导入会使用服务端核验的上游价格');
            $selection[$item['key']]=($item['preserve'] ?? false)===true ? ['preserve'=>true] :
                ['name'=>CatalogRules::name($item['name'] ?? '')];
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
                if (!isset($rows[$key])) { throw new \DomainException('选中资源不属于本次预览'); }
                $existing=$this->repo->findMapping($key);
                if ($existing) {
                    $result[]=['key'=>$key,'product_id'=>(int)$existing['product_id'],'action'=>'preserved'];
                    continue; // NEVER overwrite an operator's name, retail price, grouping, or publication state.
                }
                if (isset($options['preserve'])) { throw new \DomainException('该资源尚无本地商品，不能按保留模式导入'); }
                $item=$rows[$key]; $item['name']=$options['name'];
                if(!isset($item['upstream_price'],$item['currency'])) {
                    throw new \DomainException('该预览缺少上游价格，请重新查询后再导入');
                }
                $item['upstream_price']=CatalogRules::upstreamPrice($item['upstream_price']);
                $item['currency']=CatalogRules::currency($item['currency']);
                $item['prices']=[30=>$item['upstream_price']];
                $item['server_id']=$this->serverId; $item['product_group_id']=(int)$groupId;
                $productId=$this->repo->createProduct($item);
                $this->repo->saveMapping(['resource_key'=>$key,'server_id'=>$this->serverId,'product_id'=>$productId,
                    'resource'=>$item['resource'],'prices'=>$item['prices'],'available_count'=>$item['available_count']]);
                $result[]=['key'=>$key,'product_id'=>$productId,'action'=>'created_hidden',
                    'price'=>$item['upstream_price'],'currency'=>$item['currency']];
            }
            $data=['items'=>$result,'sales_enabled'=>false];
            if ($menuId) { $data['client_menu']=$this->repo->attachClientMenu($this->serverId,array_column($result,'product_id'),$menuId); }
            $this->repo->completePreview($hash,['intent'=>$intent,'data'=>$data]);
            return $data;
        });
    }
}
