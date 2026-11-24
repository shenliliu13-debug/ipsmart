<?php
// Production module classes + in-memory platform repository. No application bootstrap or HTTP calls.
namespace IpipdModuleTests;

use server\ipipd\lib\ApiClient;
use server\ipipd\lib\CatalogRules;
use server\ipipd\lib\CatalogRepository;
use server\ipipd\lib\CatalogService;

if (PHP_SAPI!=='cli') { exit; }
spl_autoload_register(function ($class) {
    $prefix='server\\ipipd\\';
    if (strpos($class,$prefix)===0) {
        $path=dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if (is_file($path)) { require $path; }
    }
});

class MemoryRepository implements CatalogRepository
{
    public function attachClientMenu($serverId, array $productIds, $menuId) { return ['menu_id'=>$menuId,'product_ids'=>$productIds]; }
    public $previews=[], $sources=[], $mappings=[], $products=[], $nextId=100, $failAt=0, $createCalls=0;
    public function savePreview($hash,array $payload,$expires) { $this->previews[$hash]=['payload'=>$payload,'expires_at'=>$expires,'result'=>null]; }
    public function transaction(callable $callback)
    {
        $before=[$this->previews,$this->sources,$this->mappings,$this->products,$this->nextId];
        try { return $callback(); }
        catch (\Throwable $e) {
            list($this->previews,$this->sources,$this->mappings,$this->products,$this->nextId)=$before;
            throw $e;
        }
    }
    public function lockPreview($hash) { return $this->previews[$hash] ?? null; }
    public function lockSource($id,$fingerprint)
    {
        if (isset($this->sources[$id]) && $this->sources[$id]!==$fingerprint) { throw new \DomainException('source changed'); }
        $this->sources[$id]=$fingerprint;
    }
    public function findMapping($key) {
        $row=$this->mappings[$key] ?? null;
        if ($row && !isset($this->products[$row['product_id']])) {
            unset($this->mappings[$key]);
            return null;
        }
        if ($row) {
            $row['product_name']=$this->products[$row['product_id']]['name'] ?? null;
            $row['product_price']=$this->products[$row['product_id']]['sale_price'] ?? null;
        }
        return $row;
    }
    public function createProduct(array $item)
    {
        if (++$this->createCalls===$this->failAt) { throw new \RuntimeException('injected platform failure'); }
        $id=$this->nextId++; $this->products[$id]=$item; return $id;
    }
    public function saveMapping(array $mapping) { $this->mappings[$mapping['resource_key']]=$mapping; }
    public function migrateMapping($sourceKey,array $mapping)
    {
        if(!isset($this->mappings[$sourceKey])||(int)$this->mappings[$sourceKey]['product_id']!==(int)$mapping['product_id']) {
            throw new \DomainException('old mapping changed');
        }
        unset($this->mappings[$sourceKey]);
        $this->mappings[$mapping['resource_key']]=$mapping;
    }
    public function appendMapping($key,$productId,array $resource,array $prices,$availableCount)
    {
        if(!isset($this->mappings[$key])||(int)$this->mappings[$key]['product_id']!==(int)$productId) {
            throw new \DomainException('mapping changed');
        }
        $this->mappings[$key]['resource']=$resource;
        $this->mappings[$key]['prices']=$prices;
        $this->mappings[$key]['available_count']=$availableCount;
    }
    public function completePreview($hash,array $result) { $this->previews[$hash]['result']=$result; }
}
function eq($actual,$expected,$message='') {
    if ($actual!==$expected) { throw new \RuntimeException($message.' expected '.json_encode($expected).', got '.json_encode($actual)); }
}
function rejects(callable $fn,$contains='') {
    try { $fn(); }
    catch (\Throwable $e) {
        if ($contains && strpos($e->getMessage(),$contains)===false) { throw new \RuntimeException('Unexpected error: '.$e->getMessage()); }
        return;
    }
    throw new \RuntimeException('Expected rejection');
}
function rows() { return [['countryCode'=>'USA','cityCode'=>'SFO','businessType'=>'RESIDENTIAL','availableCount'=>20,'active'=>true]]; }
function query() { return ['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE']; }
function reply($data) { return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>$data])]; }
class LineFixtureClient extends ApiClient
{
    private $lineData;
    public function __construct(array $lineData) { $this->lineData=$lineData; }
    public function tags()
    {
        return [['code'=>'NONE','name'=>'普通','description'=>'普通']];
    }
    public function lines(array $query)
    {
        return ['current'=>0,'size'=>100,'total'=>count($this->lineData),'records'=>$this->lineData];
    }
}
function fixture($data=null,$admin=1,$server=5,$linePrice=35,$lineCurrency='CNY',$sharedRepo=null)
{
    $clock=(object)['now'=>1700000000]; $calls=(object)['items'=>[],'lines'=>[]]; $data=$data ?? rows();
    $api=new ApiClient('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',function ($url,$headers) use ($calls,$data) {
        $calls->items[]=[$url,$headers]; return reply($data);
    },function () use ($clock) { return $clock->now; },function () { return '12345678-1234-4123-8123-123456789abc'; },
        function ($url,$headers,$body) use ($calls,$data,$linePrice,$lineCurrency) {
            $query=json_decode($body,true);
            $records=[];
            foreach($data as $row){
                if(($row['businessType'] ?? null)!==($query['businessType'] ?? null))continue;
                if(isset($query['countryCode'])&&($row['countryCode'] ?? null)!==$query['countryCode'])continue;
                if(isset($query['cityCode'])&&($row['cityCode'] ?? null)!==$query['cityCode'])continue;
                if((int)($row['ispType'] ?? $query['ispType'] ?? 0)!==(int)$query['ispType'])continue;
                $line=['id'=>'line-'.$row['cityCode'],'countryCode'=>$row['countryCode'],'cityCode'=>$row['cityCode'],
                    'businessTypeCode'=>$row['businessType'],'ispType'=>(int)$query['ispType'],'tag'=>$query['tag'],
                    'quantity'=>(int)$row['availableCount'],'active'=>true];
                $price=is_array($linePrice)
                    ? ($linePrice[$row['businessType']] ?? $linePrice[$row['cityCode']] ?? null)
                    : $linePrice;
                if($price!==null)$line['price']=$price;
                if($lineCurrency!==null)$line['currency']=$lineCurrency;
                $records[]=$line;
            }
            $calls->lines[]=$query;
            return reply(['current'=>(int)$query['current'],'size'=>(int)$query['size'],'total'=>count($records),'records'=>$records]);
        });
    $repo=$sharedRepo ?: new MemoryRepository();
    $service=new CatalogService($api,$repo,$server,$admin,function () use ($clock) { return $clock->now; });
    return [$service,$repo,$api,$clock,$calls];
}
function selection($preview) {
    return array_map(function ($row) { return ['key'=>$row['key'],'name'=>$row['name']]; },$preview['rows']);
}
function run($test)
{
    $test('M34: upstream geography names and ancestry without hand-written code mappings',function () {
        $tree=[['code'=>'NA','name'=>'北美洲','type'=>'CONTINENT','children'=>[['code'=>'USA','name'=>'美国','type'=>'COUNTRY','children'=>[
            ['code'=>'NY','name'=>'纽约州','type'=>'STATE_PROVINCE','children'=>[['code'=>'NYC','name'=>'纽约','type'=>'CITY']]]]]]]];
        $d=\server\ipipd\lib\CatalogDirectory::locations($tree);
        eq($d['countries'],[['code'=>'USA','name'=>'美国']]);eq($d['cities'][0]['country_name'],'美国');eq($d['cities'][0]['name'],'纽约');
        eq(\server\ipipd\lib\CatalogDirectory::label('<script>bad</script>','NYC'),'NYC');
        rejects(function(){\server\ipipd\lib\CatalogDirectory::locations([['code'=>'NYC','type'=>'city']]);});
    });
    $test('M35: merged previews import atomically and replay without duplicate products',function () {
        list($service,$repo,$api,$clock)=fixture();$a=$service->preview(query());$b=$service->preview(array_merge(query(),['tag'=>'Premium']));
        $token=$service->mergePreviews([$a['preview_token'],$b['preview_token']]);$selected=selection($a);
        $result=$service->import($token,2,$selected,2402);eq(count($result['items']),1);eq($result['items'][0]['variant_count'],2);eq($repo->createCalls,1);
        eq(count($repo->products[100]['resource']['variants']),2);
        $clock->now+=601;eq($service->mergePreviews([$b['preview_token'],$a['preview_token']]),$token);eq($service->import($token,2,$selected,2402),$result);eq($repo->createCalls,1);
    });
    $test('M44: city group calculates profit from each route and uses minimum as native starting price',function () {
        $variants=[
            ['key'=>str_repeat('a',64),'businessType'=>'line','ispType'=>1,'tag'=>'NONE','upstream_cost'=>'10.00','available_count'=>18],
            ['key'=>str_repeat('b',64),'businessType'=>'line','ispType'=>2,'tag'=>'NONE','upstream_cost'=>'10.00','available_count'=>3074],
            ['key'=>str_repeat('c',64),'businessType'=>'twitter','ispType'=>2,'tag'=>'RECOMMENDED','upstream_cost'=>'8.00','available_count'=>1595],
        ];
        $profit=\server\ipipd\lib\ProductGroup::price('profit_percent','200',$variants);
        eq($profit['cost_basis'],'10.00');eq($profit['sale_price'],'24.00');
        eq($profit['variant_prices'][str_repeat('a',64)],'30.00');
        eq($profit['variant_prices'][str_repeat('c',64)],'24.00');
        rejects(function()use($variants){\server\ipipd\lib\ProductGroup::price('fixed','9.99',$variants);},'固定价格');
        eq(\server\ipipd\lib\ProductGroup::price('fixed','10.00',$variants)['sale_price'],'10.00');
    });
    $test('M44A: selected grouped route resolves its own profit sale price',function () {
        $resource=['countryCode'=>'USA','cityCode'=>'USANYSNYC','pricing'=>['mode'=>'profit_percent','value'=>'200.00','sale_price'=>'24.00'],'variants'=>[
            ['key'=>str_repeat('a',64),'businessType'=>'line','ispType'=>1,'tag'=>'NONE','upstream_cost'=>'10.00','available_count'=>18],
            ['key'=>str_repeat('c',64),'businessType'=>'twitter','ispType'=>2,'tag'=>'RECOMMENDED','upstream_cost'=>'8.00','available_count'=>1595],
        ]];
        eq(\server\ipipd\lib\ProductGroup::salePriceForVariant($resource,str_repeat('a',64),'24.00'),'30.00');
        eq(\server\ipipd\lib\ProductGroup::salePriceForVariant($resource,str_repeat('c',64),'24.00'),'24.00');
    });
    $test('M44B: native starting price may be below max cost when every route price covers its own cost',function () {
        $resource=['countryCode'=>'USA','cityCode'=>'USANYSNYC','pricing'=>['mode'=>'profit_percent','value'=>'200.00','sale_price'=>'24.00','cost_basis'=>'10.00'],'variants'=>[
            ['key'=>str_repeat('a',64),'businessType'=>'line','ispType'=>1,'tag'=>'NONE','upstream_cost'=>'10.00','sale_price'=>'30.00','available_count'=>18],
            ['key'=>str_repeat('c',64),'businessType'=>'twitter','ispType'=>2,'tag'=>'RECOMMENDED','upstream_cost'=>'8.00','sale_price'=>'24.00','available_count'=>1595],
        ]];
        $pricing=\server\ipipd\lib\ProductGroup::pricing($resource);
        eq($pricing['sale_price'],'24.00');eq($pricing['cost_basis'],'10.00');
        eq($pricing['variant_prices'][str_repeat('a',64)],'30.00');
        eq($pricing['variant_prices'][str_repeat('c',64)],'24.00');
        $resource['variants'][1]['sale_price']='23.99';
        rejects(function()use($resource){\server\ipipd\lib\ProductGroup::pricing($resource);},'售价与计价规则');
    });
    $test('M45: historical route keys remain stable after city grouping',function () {
        $legacy=hash('sha256',json_encode([5,'USANYSNYC','line',2,'NONE']));
        eq(\server\ipipd\lib\ProductGroup::variantKey(5,'USA','USANYSNYC','line',2,'NONE'),$legacy);
        eq(\server\ipipd\lib\ProductGroup::key(5,'USA','USANYSNYC')!==\server\ipipd\lib\ProductGroup::key(5,'CAN','USANYSNYC'),true);
    });
    $test('M46: customer-facing fields never expose module or upstream branding',function () {
        $legacy='IPIPD 上游实例：proxy-123；到期时间：2027-01-01 00:00:00';
        $v29='实例编号：proxy-123；到期时间：2027-01-01 00:00:00';
        $clean='实例编号：proxy-123';
        eq(\server\ipipd\logic\NativeSyncResult::normalizeBaseInfo($legacy),$clean);
        eq(\server\ipipd\logic\NativeSyncResult::normalizeBaseInfo($v29),$clean);
        eq(\server\ipipd\logic\NativeSyncResult::normalizeBaseInfo($clean),$clean);
        $result=\server\ipipd\logic\NativeSyncResult::format([
            'state'=>'delivered','delivery'=>['ip'=>'192.0.2.1','proxy_id'=>'proxy-123','expires_at'=>1798761600],
        ]);
        eq($result['status'],200);
        eq(strpos($result['data']['base_info'],'IPIPD'),false);
        eq(strpos($result['data']['base_info'],'上游'),false);
        eq(strpos($result['data']['base_info'],'到期时间'),false);
        eq(strpos($result['msg'],'IPIPD'),false);
        eq(strpos($result['msg'],'上游'),false);
    });
    $test('M46: single live legacy route is upgraded into one city group without a duplicate product',function () {
        list($service,$repo)=fixture();$p=$service->preview(query());$row=$p['rows'][0];
        $legacyKey=$row['variants'][0]['key'];
        $repo->products[88]=['name'=>'旧版单线路商品','sale_price'=>'35.00'];
        $repo->mappings[$legacyKey]=['resource_key'=>$legacyKey,'server_id'=>5,'product_id'=>88,
            'resource'=>$row['resource']+['businessType'=>$row['variants'][0]['businessType'],'ispType'=>2,'tag'=>'NONE'],
            'prices'=>[30=>'35.00'],'available_count'=>20];
        $again=$service->preview(query());eq($again['rows'][0]['existing_product_id'],88);
        eq($again['rows'][0]['legacy_migration'],true);
        $result=$service->import($again['preview_token'],2,[['key'=>$again['rows'][0]['key'],'preserve'=>true]]);
        eq($result['items'][0]['action'],'migrated_preserved');eq($repo->createCalls,0);
        eq(isset($repo->mappings[$again['rows'][0]['key']]),true);eq(isset($repo->mappings[$legacyKey]),false);
        eq($repo->mappings[$again['rows'][0]['key']]['resource']['pricing']['mode'],'fixed');
        eq($repo->mappings[$again['rows'][0]['key']]['resource']['pricing']['sale_price'],'35.00');
    });
    $test('M46A: underpriced legacy product is not migrated into a group',function () {
        list($service,$repo)=fixture();$p=$service->preview(query());$row=$p['rows'][0];
        $legacyKey=$row['variants'][0]['key'];
        $repo->products[88]=['name'=>'旧版低价商品','sale_price'=>'34.99'];
        $repo->mappings[$legacyKey]=['resource_key'=>$legacyKey,'server_id'=>5,'product_id'=>88,
            'resource'=>$row['resource']+['businessType'=>$row['variants'][0]['businessType'],'ispType'=>2,'tag'=>'NONE'],
            'prices'=>[30=>'35.00'],'available_count'=>20];
        $again=$service->preview(query());
        rejects(function()use($service,$again){
            $service->import($again['preview_token'],2,[['key'=>$again['rows'][0]['key'],'preserve'=>true]]);
        },'低于城市组最高成本');
        eq(isset($repo->mappings[$legacyKey]),true);
        eq(isset($repo->mappings[$again['rows'][0]['key']]),false);
        eq($repo->products[88]['sale_price'],'34.99');
    });
    $test('M46B: multiple live legacy route products block unsafe automatic merging',function () {
        $r=rows();$second=$r[0];$second['businessType']='tiktok';$r[]=$second;
        list($service,$repo)=fixture($r);$p=$service->preview(query());$row=$p['rows'][0];
        $repo->products[88]=['name'=>'旧一','sale_price'=>'35.00'];
        $repo->products[89]=['name'=>'旧二','sale_price'=>'35.00'];
        foreach([[88,$row['variants'][0]],[89,$row['variants'][1]]] as $legacy) {
            $key=$legacy[1]['key'];
            $repo->mappings[$key]=['resource_key'=>$key,'server_id'=>5,'product_id'=>$legacy[0],
                'resource'=>$row['resource'],'prices'=>[30=>'35.00'],'available_count'=>20];
        }
        rejects(function()use($service){$service->preview(query());},'多个旧版');
        eq($repo->createCalls,0);
    });
    $test('M46C: cross-query preview carries one legacy product into the merged city group',function () {
        list($service,$repo)=fixture();
        $normal=$service->preview(query());
        $premium=$service->preview(array_merge(query(),['tag'=>'Premium']));
        $premiumRow=$premium['rows'][0];$legacyKey=$premiumRow['variants'][0]['key'];
        $repo->products[88]=['name'=>'旧版跨查询商品','sale_price'=>'35.00'];
        $repo->mappings[$legacyKey]=['resource_key'=>$legacyKey,'server_id'=>5,'product_id'=>88,
            'resource'=>$premiumRow['resource']+['businessType'=>$premiumRow['variants'][0]['businessType'],'ispType'=>2,'tag'=>'Premium'],
            'prices'=>[30=>'35.00'],'available_count'=>20];
        $premium=$service->preview(array_merge(query(),['tag'=>'Premium']));
        $token=$service->mergePreviews([$normal['preview_token'],$premium['preview_token']]);
        $merged=$repo->previews[hash('sha256',$token)]['payload']['rows'][0];
        eq((int)$merged['existing_product_id'],88);
        eq($merged['legacy_migration'],true);
        eq(count($merged['variants']),2);
        $result=$service->import($token,2,[['key'=>$merged['key'],'preserve'=>true]]);
        eq($result['items'][0]['action'],'migrated_preserved');
        eq($result['items'][0]['variant_count'],2);
        eq($repo->createCalls,0);
    });
    $test('M47: purchase cost follows the selected grouped variant, not another route',function () {
        $selected=str_repeat('c',64);
        $mapping=['resource'=>json_encode(['countryCode'=>'USA','cityCode'=>'USANYSNYC','variants'=>[
            ['key'=>str_repeat('a',64),'businessType'=>'line','ispType'=>1,'tag'=>'NONE','upstream_cost'=>'10.00','available_count'=>18],
            ['key'=>$selected,'businessType'=>'twitter','ispType'=>2,'tag'=>'RECOMMENDED','upstream_cost'=>'8.00','available_count'=>1595],
        ]])];
        eq(\server\ipipd\logic\PurchasePricePolicy::costForOrder($mapping,30,'20.00',$selected),'8.00');
        rejects(function()use($mapping){\server\ipipd\logic\PurchasePricePolicy::costForOrder($mapping,30,'20.00',str_repeat('d',64));},'成本缺失');
    });
    $test('M48: exact grouped variant lookup keeps business, ISP and tag identity',function () {
        $resource=['countryCode'=>'USA','cityCode'=>'USANYSNYC','businessType'=>'twitter','ispType'=>2,'tag'=>'RECOMMENDED'];
        $client=new LineFixtureClient([[
            'id'=>'recommended-line','countryCode'=>'USA','cityCode'=>'USANYSNYC','businessTypeCode'=>'twitter',
            'ispType'=>2,'tag'=>'RECOMMENDED','quantity'=>9,'active'=>true,'cidrs'=>[],
        ]]);
        $options=\server\ipipd\lib\LineOptions::forVariant($client,$resource);
        eq(count($options),1);eq($options[0]['tag'],'RECOMMENDED');eq($options[0]['available_count'],9);
    });
    $test('M36: merge rejects cross-account, expired, duplicate, fabricated or too many previews',function () {
        list($service,$repo,$api,$clock)=fixture();$a=$service->preview(query());$b=$service->preview(array_merge(query(),['tag'=>'Premium']));
        $other=new CatalogService($api,$repo,5,2,function()use($clock){return $clock->now;});
        rejects(function()use($other,$a,$b){$other->mergePreviews([$a['preview_token'],$b['preview_token']]);});
        $c=$service->preview(query());rejects(function()use($service,$a,$c){$service->mergePreviews([$a['preview_token'],$c['preview_token']]);});
        rejects(function()use($service,$a){$service->mergePreviews([$a['preview_token'],str_repeat('a',64)]);});
        rejects(function()use($service,$a){$service->mergePreviews(array_fill(0,101,$a['preview_token']));});
        $clock->now+=601;rejects(function()use($service,$a,$b){$service->mergePreviews([$a['preview_token'],$b['preview_token']]);});eq($repo->createCalls,0);
    });
    $test('M31: client menu belongs to immutable import intent',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query());
        $first=$service->import($p['preview_token'],2,selection($p),2400);
        eq($first['client_menu']['menu_id'],2400);
        eq($service->import($p['preview_token'],2,selection($p),2400),$first);
        rejects(function () use ($service,$p) { $service->import($p['preview_token'],2,selection($p),2401); });
        eq($repo->createCalls,1);
    });
    $test('M43: deleted local product is treated as unimported and can be imported again',function () {
        list($service,$repo)=fixture();
        $first=$service->preview(query());
        $row=$first['rows'][0];
        $repo->mappings[$row['key']]=[
            'resource_key'=>$row['key'],'server_id'=>5,'product_id'=>999,
            'resource'=>$row['resource'],'prices'=>[30=>'35.00'],'available_count'=>20
        ];
        $again=$service->preview(query());
        eq($again['rows'][0]['existing_product_id'],null);
        eq(isset($repo->mappings[$row['key']]),false);
        $result=$service->import($again['preview_token'],2,selection($again));
        eq($result['items'][0]['action'],'created_published');
        eq($repo->mappings[$row['key']]['product_id'],$result['items'][0]['product_id']);
    });
    $test('M32: menu compatibility excludes ordinary or unrelated navigation',function () {
        $m=['type'=>'home','menu_type'=>'module','module'=>'ipipd','is_cross_module'=>1];
        eq(\server\ipipd\logic\ClientMenu::eligible($m),true);
        foreach ([['type'=>'admin'],['is_cross_module'=>0],['module'=>'mf_cloud'],['menu_type'=>'custom']] as $change) {
            eq(\server\ipipd\logic\ClientMenu::eligible(array_merge($m,$change)),false);
        }
        eq(\server\ipipd\logic\ClientMenu::eligible(array_merge($m,['module'=>'mf_cloud,ipipd'])),true);
        eq(\server\ipipd\logic\ClientMenu::withListFields('product_name,status'),'product_name,status,ip,due_time');
        eq(\server\ipipd\logic\ClientMenu::withListFields('ip,due_time'),'ip,due_time');
        $native=['type'=>'home','menu_type'=>'module','module'=>'mf_dcim','res_module'=>'[]','is_cross_module'=>0];
        eq(\server\ipipd\logic\ClientMenu::productMenu($native),true);
        eq(\server\ipipd\logic\ClientMenu::eligible($native),false);
        eq(\server\ipipd\logic\ClientMenu::productMenu(['type'=>'home','menu_type'=>'system','module'=>'','res_module'=>'[]']),false);
        eq(\server\ipipd\logic\ClientMenu::productMenu(['type'=>'home','menu_type'=>'module','module'=>'','res_module'=>'["mf_cloud"]']),true);
    });
    $test('M33: normal customer product details are available without a second deployment gate',function () {
        $area=(new \server\ipipd\Ipipd())->clientArea(['host'=>['id'=>19,'order_id'=>19,'status'=>'Pending']]);
        eq($area['template'],'template/client/delivery.html');
        eq($area['vars']['ipipd_host_id'],19);
    });
    $test('M30: product name fits native varchar(100) without SQL truncation',function () {
        eq(CatalogRules::name(str_repeat('a',100)),str_repeat('a',100));
        rejects(function () { CatalogRules::name(str_repeat('a',101)); });
        eq(CatalogRules::name(str_repeat('中',80)),str_repeat('中',80));
        rejects(function () { CatalogRules::name(str_repeat('中',81)); });
    });
    $test('M01: official HTTPS origin allowlist rejects SSRF, credentials, port and redirects as origins',function () {
        foreach (['http://api.ipipd.com','https://127.0.0.1','https://api.ipipd.com.evil.test','https://api.ipipd.com@evil.test','https://api.ipipd.com:443','https://api.ipipd.com/path','https://api.ipipd.com?x=1'] as $url) {
            rejects(function () use ($url) { new ApiClient($url,'app','secret'); });
        }
    });
    $test('M02: header injection and empty secrets rejected',function () {
        rejects(function () { new ApiClient('https://api.ipipd.com',"app\r\nInjected: value",'secret'); });
        rejects(function () { new ApiClient('https://api.ipipd.com','app',''); });
    });
    $test('M03: GET signature excludes query and has empty body',function () {
        list($service,$repo,$api,$clock,$calls)=fixture(); $api->available(query());
        $headers=$calls->items[0][1];
        eq($calls->items[0][0],'https://api-sandbox.ipipd.com/openapi/v2/static/locations/available?ispType=2&tag=NONE&countryCode=USA');
        // Independently calculated with Node.js crypto from the documented signing string.
        eq($headers[4],'X-API-Signature: b023963870898a800a0bb048fb6272c371e5e19dc21363854b707f0025adcc4a');
    });
    $test('M04: production nonce is fresh UUID v4 for every read',function () {
        $headers=[]; $api=new ApiClient('https://api.ipipd.com','app','secret',function ($url,$h) use (&$headers) { $headers[]=$h[3]; return reply([]); });
        $api->tags(); $api->tags();
        eq($headers[0]!==$headers[1],true); eq((bool)preg_match('/X-API-Nonce: [a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/',$headers[0]),true);
    });
    $test('M05: HTTP 200 with failed business envelope is not success',function () {
        $api=new ApiClient('https://api.ipipd.com','app','secret',function () { return ['status'=>200,'body'=>'{"success":false,"code":"FAIL","data":[]}']; });
        rejects(function () use ($api) { $api->tags(); });
    });
    $test('M06: invalid JSON, oversized response, wrong types and HTTP redirect rejected',function () {
        foreach ([['status'=>302,'body'=>'{}'],['status'=>200,'body'=>'invalid'],['status'=>200,'body'=>str_repeat('x',2097153)],
            ['status'=>200,'body'=>'{"success":"true","code":"SUCCESS","data":[]}'],reply(['records'=>[]])] as $response) {
            $api=new ApiClient('https://api.ipipd.com','app','secret',function () use ($response) { return $response; });
            rejects(function () use ($api) { $api->tags(); });
        }
    });
    $test('M07: transport and upstream errors do not expose payload secrets',function () {
        foreach ([function () { throw new \RuntimeException('fixture-secret SQL/password'); },
            function () { return ['status'=>200,'body'=>'{"success":false,"message":"fixture-secret","data":[]}']; }] as $transport) {
            $api=new ApiClient('https://api.ipipd.com','app','fixture-secret',$transport);
            try { $api->tags(); throw new \LogicException('expected error'); }
            catch (\DomainException $e) { eq(strpos($e->getMessage(),'fixture-secret'),false); eq($e->getPrevious(),null); }
        }
    });
    $test('M08: account result omits private contact and balance payload',function () {
        $api=new ApiClient('https://api.ipipd.com','app','secret',function () { return reply(['userId'=>'1','currency'=>'CNY','status'=>'ACTIVE','email'=>'private@example.test','balance'=>500]); });
        eq($api->account(),['currency'=>'CNY','status'=>'ACTIVE']);
    });
    $test('M09: country/city XOR and ISP validation',function () {
        foreach ([['tag'=>'NONE','ispType'=>2],['countryCode'=>'USA','cityCode'=>'SFO','tag'=>'NONE','ispType'=>2],
            ['countryCode'=>'USA','tag'=>'NONE','ispType'=>0],['countryCode'=>'USA','tag'=>'NONE','ispType'=>'2x']] as $q) { rejects(function () use ($q) { CatalogRules::query($q); }); }
        eq(CatalogRules::query(['cityCode'=>'SFO','ispType'=>'1','tag'=>'NONE'])['ispType'],1);
    });
    $test('M10: actual business type, ISP and tag retained in normalized identity',function () {
        $row=CatalogRules::rows(5,query(),rows())[0];
        eq($row['resource'],['countryCode'=>'USA','cityCode'=>'SFO','businessType'=>'RESIDENTIAL','ispType'=>2,'tag'=>'NONE']);
        $q=query(); $q['tag']='PREMIUM'; eq($row['key']!==CatalogRules::rows(5,$q,rows())[0]['key'],true);
    });
    $test('M11: malformed, duplicate and mismatched upstream rows fail closed',function () {
        $mismatch=rows(); $mismatch[0]['countryCode']='CAN';
        $stock=rows(); $stock[0]['availableCount']='20';
        $huge=rows(); $huge[0]['availableCount']=2147483648;
        foreach ([$mismatch,$stock,$huge,[rows()[0],rows()[0]],[[]]] as $data) { rejects(function () use ($data) { CatalogRules::rows(5,query(),$data); }); }
    });
    $test('M12: zero stock and inactive resources excluded',function () {
        $r=rows(); $r[0]['availableCount']=0; eq(CatalogRules::rows(5,query(),$r),[]);
        $r=rows(); $r[0]['active']=false; eq(CatalogRules::rows(5,query(),$r),[]);
    });
    $test('M13: decimal prices exact and invalid/free/unsupported cycles rejected',function () {
        eq(CatalogRules::prices([30=>'20.1',90=>'56']),[30=>'20.10',90=>'56.00']);
        foreach ([[30=>'0'],[30=>'1e2'],[30=>20.0],[30=>'1.001'],[30=>'20',31=>'20'],[60=>'30'],[30=>'-1']] as $prices) {
            rejects(function () use ($prices) { CatalogRules::prices($prices); });
        }
    });
    $test('M39: upstream line price is positive, exact to cents and paired with an ISO currency',function () {
        eq(CatalogRules::upstreamPrice(35),'35.00');
        eq(CatalogRules::upstreamPrice(35.5),'35.50');
        eq(CatalogRules::upstreamPrice('35.125'),'35.13');
        eq(CatalogRules::currency('CNY'),'CNY');
        foreach([0,-1,null,'','1e2','1.00001',1000000] as $value) {
            rejects(function()use($value){CatalogRules::upstreamPrice($value);});
        }
        foreach(['','cny','CN','CNYX',null] as $value) {
            rejects(function()use($value){CatalogRules::currency($value);});
        }
    });
    $test('M14: HTML, invalid UTF-8 and control characters rejected in product name',function () {
        foreach (['<img src=x>',"bad\nname",'',"\xff"] as $name) { rejects(function () use ($name) { CatalogRules::name($name); }); }
        eq(CatalogRules::name('  美国原生代理  '),'美国原生代理');
    });
    $test('M15: preview creates no products and stores no API secret',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query());
        eq(count($repo->products),0);
        eq(strpos(json_encode($repo->previews),'fixture-secret'),false);
        eq(isset($repo->previews[hash('sha256',$p['preview_token'])]),true);
    });
    $test('M16: selected row imported once and bound to server-held resource',function () {
        list($service,$repo,$api,$clock,$calls)=fixture(); $p=$service->preview(query()); $s=selection($p);
        $s[0]['resource']=['cityCode'=>'FORGED'];$s[0]['upstream_price']='0.01';$s[0]['currency']='USD';
        $result=$service->import($p['preview_token'],2,$s);
        eq($result['items'][0]['action'],'created_published'); eq(count($repo->products),1);
        eq($repo->products[100]['resource']['cityCode'],'SFO'); eq(count($calls->items),1,'import never purchases');
        eq($repo->products[100]['upstream_price'],'35.00'); eq($repo->products[100]['currency'],'CNY');
        eq($repo->products[100]['prices'],[30=>'35.00']);
        eq($result['items'][0]['price'],'35.00'); eq($result['items'][0]['currency'],'CNY');
    });
    $test('M40: preview omits an unpriced route instead of aborting the whole query',function () {
        list($service,$repo)=fixture(null,1,5,null); $p=$service->preview(query());
        eq($p['rows'],[]);eq($p['omitted_unpriced_variants'],1);
        eq(count($repo->previews),1); eq($repo->products,[]);
    });
    $test('M40A: preview keeps priced routes when another route has no trustworthy price',function () {
        $r=rows();$nyc=$r[0];$nyc['cityCode']='NYC';$r[]=$nyc;
        list($service,$repo)=fixture($r,1,5,['SFO'=>'35.00','NYC'=>null]);
        $p=$service->preview(query());
        eq(count($p['rows']),1);eq($p['rows'][0]['resource']['cityCode'],'SFO');
        eq($p['omitted_unpriced_variants'],1);eq($repo->products,[]);
    });
    $test('M41: one country preview asks once per actual business type, not once per city',function () {
        $r=rows();$nyc=$r[0];$nyc['cityCode']='NYC';$r[]=$nyc;
        $other=$r[0];$other['cityCode']='LAX';$other['businessType']='tiktok';$r[]=$other;
        list($service,$repo,$api,$clock,$calls)=fixture($r);$p=$service->preview(query());
        eq(count($p['rows']),3);eq(count($calls->lines),2);
        foreach($p['rows'] as $row){eq($row['upstream_price'],'35.00');eq($row['currency'],'CNY');}
    });
    $test('M42: existing products skip upstream price lookup and always retain operator edits',function () {
        list($service,$repo,$api,$clock,$calls)=fixture();$p=$service->preview(query());
        $service->import($p['preview_token'],2,selection($p));$repo->products[100]['upstream_price']='35.00';
        $repo->products[100]['prices']=[30=>'99.00'];$calls->lines=[];
        $again=$service->preview(query());
        eq(count($calls->lines),0);eq($again['rows'][0]['existing_product_id'],100);
        $result=$service->import($again['preview_token'],3,[['key'=>$again['rows'][0]['key'],'preserve'=>true]]);
        eq($result['items'][0]['action'],'preserved');eq($repo->products[100]['prices'],[30=>'99.00']);
    });
    $test('M42A: existing product ignores new active variants without a stored route cost',function () {
        $r=rows();$second=$r[0];$second['businessType']='RECOMMENDED';$r[]=$second;
        list($service,$repo)=fixture($r);
        $first=$service->preview(query());
        $service->import($first['preview_token'],2,selection($first));
        $resource=$repo->mappings[$first['rows'][0]['key']]['resource'];
        $resource['variants']=array_values(array_filter($resource['variants'],function($variant){
            return $variant['businessType']==='RESIDENTIAL';
        }));
        $repo->mappings[$first['rows'][0]['key']]['resource']=$resource;
        $again=$service->preview(query());
        eq(count($again['rows']),1);
        eq(count($again['rows'][0]['variants']),1);
        eq($again['rows'][0]['variants'][0]['businessType'],'RESIDENTIAL');
        eq($again['rows'][0]['variants'][0]['upstream_price'],'35.00');
        eq($again['rows'][0]['new_variants'][0]['businessType'],'RECOMMENDED');
        eq($again['rows'][0]['new_variants'][0]['upstream_price'],'35.00');
    });
    $test('M50: existing city exposes later upstream routes separately without changing bound routes',function () {
        $r=rows();$second=$r[0];$second['businessType']='RECOMMENDED';$r[]=$second;
        list($service,$repo)=fixture($r);$first=$service->preview(query());
        $service->import($first['preview_token'],2,selection($first));
        $resource=$repo->mappings[$first['rows'][0]['key']]['resource'];
        $resource['variants']=array_values(array_filter($resource['variants'],function($variant){
            return $variant['businessType']==='RESIDENTIAL';
        }));
        $repo->mappings[$first['rows'][0]['key']]['resource']=$resource;
        $again=$service->preview(query());
        eq(count($again['rows'][0]['variants']),1);
        eq($again['rows'][0]['variants'][0]['businessType'],'RESIDENTIAL');
        eq(count($again['rows'][0]['new_variants']),1);
        eq($again['rows'][0]['new_variants'][0]['businessType'],'RECOMMENDED');
        eq($again['rows'][0]['new_variants'][0]['upstream_price'],'35.00');
    });
    $test('M51: append adds a reviewed route, keeps existing cost and applies the original profit rule',function () {
        $r=rows();$second=$r[0];$second['businessType']='RECOMMENDED';$r[]=$second;
        list($service,$repo)=fixture($r);$first=$service->preview(query());$s=selection($first);
        $s[0]['pricing_mode']='profit_percent';$s[0]['pricing_value']='20';
        $service->import($first['preview_token'],2,$s);$key=$first['rows'][0]['key'];
        $resource=$repo->mappings[$key]['resource'];
        $existingKey=$resource['variants'][0]['key'];$existingCost=$resource['variants'][0]['upstream_cost'];
        $resource['variants']=array_values(array_filter($resource['variants'],function($variant){
            return $variant['businessType']==='RESIDENTIAL';
        }));
        $repo->mappings[$key]['resource']=$resource;
        $again=$service->preview(query());$new=$again['rows'][0]['new_variants'][0];
        $result=$service->append($again['preview_token'],[['key'=>$key,'variants'=>[$new['key']]]]);
        eq($result['items'][0]['action'],'routes_appended');eq($result['items'][0]['appended'],1);
        $saved=$repo->mappings[$key]['resource'];eq(count($saved['variants']),2);
        eq($saved['variants'][0]['key'],$existingKey);eq($saved['variants'][0]['upstream_cost'],$existingCost);
        eq($saved['variants'][0]['sale_price'],'42.00');eq($saved['variants'][1]['sale_price'],'42.00');
        eq($saved['pricing']['mode'],'profit_percent');eq($saved['pricing']['value'],'20.00');
    });
    $test('M52: fixed-price append rejects a new route whose cost exceeds the current product price',function () {
        $r=rows();$second=$r[0];$second['businessType']='RECOMMENDED';$r[]=$second;
        list($service,$repo)=fixture($r);$first=$service->preview(query());$s=selection($first);
        $s[0]['pricing_mode']='fixed';$s[0]['pricing_value']='40.00';
        $service->import($first['preview_token'],2,$s);$key=$first['rows'][0]['key'];
        $resource=$repo->mappings[$key]['resource'];
        $resource['variants']=array_values(array_filter($resource['variants'],function($variant){
            return $variant['businessType']==='RESIDENTIAL';
        }));
        $repo->mappings[$key]['resource']=$resource;
        $again=$service->preview(query());
        $previewHash=hash('sha256',$again['preview_token']);
        $repo->previews[$previewHash]['payload']['rows'][0]['new_variants'][0]['upstream_price']='60.00';
        $before=$repo->mappings[$key];
        rejects(function()use($service,$again,$key){
            $new=$again['rows'][0]['new_variants'][0];
            $service->append($again['preview_token'],[['key'=>$key,'variants'=>[$new['key']]]]);
        });
        eq($repo->mappings[$key],$before);
    });
    $test('M53: fabricated, expired and foreign append requests fail without mutation',function () {
        $r=rows();$second=$r[0];$second['businessType']='RECOMMENDED';$r[]=$second;
        list($service,$repo,$api,$clock)=fixture($r);$first=$service->preview(query());
        $service->import($first['preview_token'],2,selection($first));$key=$first['rows'][0]['key'];
        $resource=$repo->mappings[$key]['resource'];
        $resource['variants']=array_values(array_filter($resource['variants'],function($variant){
            return $variant['businessType']==='RESIDENTIAL';
        }));
        $repo->mappings[$key]['resource']=$resource;
        $again=$service->preview(query());$new=$again['rows'][0]['new_variants'][0];
        rejects(function()use($service,$again,$key){$service->append($again['preview_token'],[['key'=>$key,'variants'=>[str_repeat('f',64)]]]);});
        $other=new CatalogService($api,$repo,5,2);
        rejects(function()use($other,$again,$key,$new){$other->append($again['preview_token'],[['key'=>$key,'variants'=>[$new['key']]]]);});
        $clock->now+=601;
        rejects(function()use($service,$again,$key,$new){$service->append($again['preview_token'],[['key'=>$key,'variants'=>[$new['key']]]]);});
        eq(count($repo->mappings[$key]['resource']['variants']),1);
    });
    $test('M54: repeated append intent replays without duplicating the route',function () {
        $r=rows();$second=$r[0];$second['businessType']='RECOMMENDED';$r[]=$second;
        list($service,$repo)=fixture($r);$first=$service->preview(query());
        $service->import($first['preview_token'],2,selection($first));$key=$first['rows'][0]['key'];
        $resource=$repo->mappings[$key]['resource'];
        $resource['variants']=array_values(array_filter($resource['variants'],function($variant){
            return $variant['businessType']==='RESIDENTIAL';
        }));
        $repo->mappings[$key]['resource']=$resource;
        $again=$service->preview(query());$new=$again['rows'][0]['new_variants'][0];
        $selected=[['key'=>$key,'variants'=>[$new['key']]]];
        $one=$service->append($again['preview_token'],$selected);$two=$service->append($again['preview_token'],$selected);
        eq($two,$one);eq(count($repo->mappings[$key]['resource']['variants']),2);
        $previewsAfter=count($repo->previews);$service->append($again['preview_token'],$selected);
        eq(count($repo->previews),$previewsAfter);eq(count($repo->mappings[$key]['resource']['variants']),2);
    });
    $test('M55: a new existing-city route without a trustworthy price is omitted, not appended',function () {
        $firstRows=rows();
        list($service,$repo)=fixture($firstRows);$first=$service->preview(query());
        $service->import($first['preview_token'],2,selection($first));
        $laterRows=rows();$second=$laterRows[0];$second['businessType']='RECOMMENDED';$laterRows[]=$second;
        list($later,$sameRepo)=fixture($laterRows,1,5,['RESIDENTIAL'=>'35.00','RECOMMENDED'=>null],'CNY',$repo);
        eq($sameRepo,$repo);
        $again=$later->preview(query());
        eq($again['omitted_unpriced_variants'],1);
        eq($again['rows'][0]['new_variants'],[]);
        eq(count($again['rows'][0]['variants']),1);
        eq(count($repo->mappings[$first['rows'][0]['key']]['resource']['variants']),1);
    });
    $test('M17: exact repeated submission returns recorded result',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query()); $s=selection($p);
        $first=$service->import($p['preview_token'],2,$s); eq($service->import($p['preview_token'],2,$s),$first); eq($repo->createCalls,1);
    });
    $test('M18: consumed preview cannot be reused with changed name',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query()); $s=selection($p);
        $service->import($p['preview_token'],2,$s); $s[0]['name']='Changed name';
        rejects(function () use ($service,$p,$s) { $service->import($p['preview_token'],2,$s); }); eq(count($repo->products),1);
    });
    $test('M19: new preview of same resource preserves operator edits',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query()); $service->import($p['preview_token'],2,selection($p));
        $repo->products[100]['name']='人工修改名称'; $repo->products[100]['prices']=[30=>'123.00'];
        $again=$service->preview(query()); eq($again['rows'][0]['existing_product_id'],100);
        eq($again['rows'][0]['existing_product_name'],'人工修改名称');
        eq($service->import($again['preview_token'],3,selection($again))['items'][0]['action'],'preserved');
        eq($repo->products[100]['name'],'人工修改名称'); eq($repo->products[100]['prices'],[30=>'123.00']); eq(count($repo->products),1);
    });
    $test('M20: expired preview cannot create products',function () {
        list($service,$repo,$api,$clock)=fixture(); $p=$service->preview(query()); $clock->now+=600;
        rejects(function () use ($service,$p) { $service->import($p['preview_token'],2,selection($p)); }); eq(count($repo->products),0);
    });
    $test('M21: preview bound to administrator and server',function () {
        list($service,$repo,$api)=fixture(); $p=$service->preview(query());
        foreach ([[5,2],[6,1]] as $ids) {
            $other=new CatalogService($api,$repo,$ids[0],$ids[1]);
            rejects(function () use ($other,$p) { $other->import($p['preview_token'],2,selection($p)); });
        }
        eq(count($repo->products),0);
    });
    $test('M22: changing AppId invalidates preview',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query());
        $api=new ApiClient('https://api-sandbox.ipipd.com','other-app','secret',function () { throw new \LogicException('must not call HTTP'); });
        $other=new CatalogService($api,$repo,5,1); rejects(function () use ($other,$p) { $other->import($p['preview_token'],2,selection($p)); });
    });
    $test('M23: unselected or fabricated resource key cannot be imported',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query()); $s=selection($p); $s[0]['key']=str_repeat('f',64);
        rejects(function () use ($service,$p,$s) { $service->import($p['preview_token'],2,$s); }); eq(count($repo->products),0);
    });
    $test('M24: duplicate selection rejected before mutation',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query()); $s=selection($p); $s[]=$s[0];
        rejects(function () use ($service,$p,$s) { $service->import($p['preview_token'],2,$s); }); eq(count($repo->products),0);
    });
    $test('M25: midway platform failure rolls back products, mapping and token consumption',function () {
        $r=rows(); $second=$r[0]; $second['cityCode']='NYC'; $r[]=$second;
        list($service,$repo)=fixture($r); $p=$service->preview(query()); $repo->failAt=2;
        rejects(function () use ($service,$p) { $service->import($p['preview_token'],2,selection($p)); });
        eq($repo->products,[]); eq($repo->mappings,[]); eq($repo->sources,[]);
        eq($repo->previews[hash('sha256',$p['preview_token'])]['result'],null);
        $repo->failAt=0; $service->import($p['preview_token'],2,selection($p)); eq(count($repo->products),2);
    });
    $test('M26: every lifecycle and cart entry is explicitly closed in v0.1',function () {
        $module=new \server\ipipd\Ipipd();
        foreach (['cartCalculatePrice','createAccount','renew','changePackage','changeProduct','suspendAccount','unsuspendAccount','terminateAccount','durationPrice'] as $method) {
            eq($module->$method([])['status'],400,$method);
        }
    });
    $test('M27: no generic write request exposed by API client',function () {
        $reflection=new \ReflectionClass(ApiClient::class);
        foreach (['createOrder','renew','request'] as $method) eq($reflection->hasMethod($method),false);
        eq($reflection->hasMethod('lines'),true);
        $post=$reflection->getMethod('post');
        eq($post->isPrivate(),true);
    });
    $test('M28: existing resource can be preserved without entering dummy prices',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query()); $service->import($p['preview_token'],2,selection($p));
        $p=$service->preview(query());
        $r=$service->import($p['preview_token'],2,[['key'=>$p['rows'][0]['key'],'preserve'=>true]]);
        eq($r['items'][0]['action'],'preserved'); eq($repo->createCalls,1);
    });
    $test('M29: preserve flag cannot bypass required prices for a new resource',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query());
        rejects(function () use ($service,$p) { $service->import($p['preview_token'],2,[['key'=>$p['rows'][0]['key'],'preserve'=>true]]); });
        eq($repo->products,[]);
    });
    $test('M37: stock sync retains positive and sold-out resource identities',function () {
        $q=['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE'];
        $available=rows();
        $soldOut=rows()[0]; $soldOut['cityCode']='NYC'; $soldOut['availableCount']=0;
        $inactive=rows()[0]; $inactive['cityCode']='LAX'; $inactive['active']=false;
        $counts=CatalogRules::stockCounts(5,$q,[$available[0],$soldOut,$inactive]);
        eq(count($counts),3);
        $sf=CatalogRules::rows(5,$q,$available)[0];
        eq($counts[$sf['key']],20);
        eq(in_array(0,$counts,true),true);
        rejects(function () use ($q,$available) {
            CatalogRules::stockCounts(5,$q,[$available[0],$available[0]]);
        });
    });
    $test('M38: legacy line responses without businessTypeCode or cidrs remain selectable',function () {
        $resource=['countryCode'=>'USA','cityCode'=>'USANYSNYC','businessType'=>'tiktok','ispType'=>2,'tag'=>'NONE'];
        $client=new LineFixtureClient([[
            'active'=>true,'cityCode'=>'USANYSNYC','countryCode'=>'USA','id'=>'1466854517755744256',
            'ispType'=>2,'quantity'=>999,'tag'=>'NONE',
        ]]);
        $options=\server\ipipd\lib\LineOptions::forResource($client,$resource);
        eq(count($options),1);
        eq($options[0]['line_name'],'普通');
        eq($options[0]['available_count'],999);
        eq($options[0]['cidrs'],[]);
        $selected=\server\ipipd\lib\LineOptions::selected($client,$resource,'NONE','');
        eq($selected['line_id'],'1466854517755744256');
    });
    $test('M49: all outbound transports share a strict optional proxy policy',function () {
        $old=getenv('IPIPD_HTTP_PROXY');
        try {
            putenv('IPIPD_HTTP_PROXY');
            eq(ApiClient::outboundProxyOptions(),[]);

            putenv('IPIPD_HTTP_PROXY=http://127.0.0.1:7890');
            eq(ApiClient::outboundProxyOptions(),[
                CURLOPT_PROXY=>'http://127.0.0.1:7890',
                CURLOPT_PROXYTYPE=>CURLPROXY_HTTP,
            ]);

            foreach ([
                'https://user:pass@127.0.0.1:7890',
                'socks5://127.0.0.1:7890',
                'http://127.0.0.1:7890/path',
                'http://127.0.0.1:70000',
            ] as $invalid) {
                putenv('IPIPD_HTTP_PROXY='.$invalid);
                rejects(function () { ApiClient::outboundProxyOptions(); },'代理配置无效');
            }
        } finally {
            putenv($old===false ? 'IPIPD_HTTP_PROXY' : 'IPIPD_HTTP_PROXY='.$old);
        }
    });
}

set_error_handler(function ($level,$message,$file,$line) {
    if (error_reporting() & $level) { throw new \ErrorException($message,0,$level,$file,$line); }
    return false;
});
$passed=0; $failed=0;
run(function ($name,callable $test) use (&$passed,&$failed) {
    try { $test(); echo "PASS $name\n"; $passed++; }
    catch (\Throwable $e) { echo "FAIL $name: ".$e->getMessage()."\n"; $failed++; }
});
echo "MODULE RESULT passed=$passed failed=$failed; mock transport and in-memory repository, no live API/database\n";
exit($failed ? 1 : 0);
