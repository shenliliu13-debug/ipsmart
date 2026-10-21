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
        $token=bin2hex(random_bytes(32)); $expires=call_user_func($this->clock)+600;
        $payload=['server_id'=>$this->serverId,'admin_id'=>$this->adminId,'fingerprint'=>$this->api->fingerprint(),'rows'=>$rows];
        $this->repo->savePreview(hash('sha256',$token),$payload,$expires);
        return ['preview_token'=>$token,'expires_at'=>$expires,'rows'=>$rows,'sales_enabled'=>false];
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
            if (array_key_exists('prices',$item)) throw new \InvalidArgumentException('导入不再设置价格，请刷新页面；导入后到商品基本信息设置起售价');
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
                $item=$rows[$key]; $item['name']=$options['name']; $item['prices']=[];
                $item['server_id']=$this->serverId; $item['product_group_id']=(int)$groupId;
                $productId=$this->repo->createProduct($item);
                $this->repo->saveMapping(['resource_key'=>$key,'server_id'=>$this->serverId,'product_id'=>$productId,
                    'resource'=>$item['resource'],'prices'=>$item['prices'],'available_count'=>$item['available_count']]);
                $result[]=['key'=>$key,'product_id'=>$productId,'action'=>'created_hidden'];
            }
            $data=['items'=>$result,'sales_enabled'=>false];
            if ($menuId) { $data['client_menu']=$this->repo->attachClientMenu($this->serverId,array_column($result,'product_id'),$menuId); }
            $this->repo->completePreview($hash,['intent'=>$intent,'data'=>$data]);
            return $data;
        });
    }
}
