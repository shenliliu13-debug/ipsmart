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
        if ($row) { $row['product_name']=$this->products[$row['product_id']]['name'] ?? null; }
        return $row;
    }
    public function createProduct(array $item)
    {
        if (++$this->createCalls===$this->failAt) { throw new \RuntimeException('injected platform failure'); }
        $id=$this->nextId++; $this->products[$id]=$item; return $id;
    }
    public function saveMapping(array $mapping) { $this->mappings[$mapping['resource_key']]=$mapping; }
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
function fixture($data=null,$admin=1,$server=5)
{
    $clock=(object)['now'=>1700000000]; $calls=(object)['items'=>[]]; $data=$data ?? rows();
    $api=new ApiClient('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',function ($url,$headers) use ($calls,$data) {
        $calls->items[]=[$url,$headers]; return reply($data);
    },function () use ($clock) { return $clock->now; },function () { return '12345678-1234-4123-8123-123456789abc'; });
    $repo=new MemoryRepository();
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
        $token=$service->mergePreviews([$a['preview_token'],$b['preview_token']]);$selected=array_merge(selection($a),selection($b));
        $result=$service->import($token,2,$selected,2402);eq(count($result['items']),2);eq($repo->createCalls,2);
        $clock->now+=601;eq($service->mergePreviews([$b['preview_token'],$a['preview_token']]),$token);eq($service->import($token,2,$selected,2402),$result);eq($repo->createCalls,2);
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
    $test('M32: menu compatibility excludes ordinary or unrelated navigation',function () {
        $m=['type'=>'home','menu_type'=>'module','module'=>'ipipd','is_cross_module'=>1];
        eq(\server\ipipd\logic\ClientMenu::eligible($m),true);
        foreach ([['type'=>'admin'],['is_cross_module'=>0],['module'=>'mf_cloud'],['menu_type'=>'custom']] as $change) {
            eq(\server\ipipd\logic\ClientMenu::eligible(array_merge($m,$change)),false);
        }
        eq(\server\ipipd\logic\ClientMenu::eligible(array_merge($m,['module'=>'mf_cloud,ipipd'])),true);
    });
    $test('M33: disabled customer delivery still displays safe escaped product identity',function () {
        $html=(new \server\ipipd\Ipipd())->clientArea(['host'=>['id'=>19,'order_id'=>19,'status'=>'Pending','password'=>'NOT_FOR_CLIENT'],
            'product'=>['name'=>'<script>bad</script>'],'server'=>['password'=>'SERVER_SECRET']]);
        eq(strpos($html,'&lt;script&gt;')!==false,true); eq(strpos($html,'<script>'),false);
        eq(strpos($html,'NOT_FOR_CLIENT'),false); eq(strpos($html,'SERVER_SECRET'),false);
        eq(strpos($html,'开通中')!==false,true);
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
    $test('M14: HTML, invalid UTF-8 and control characters rejected in product name',function () {
        foreach (['<img src=x>',"bad\nname",'',"\xff"] as $name) { rejects(function () use ($name) { CatalogRules::name($name); }); }
        eq(CatalogRules::name('  美国原生代理  '),'美国原生代理');
    });
    $test('M15: preview creates no products and stores no API secret',function () {
        list($service,$repo)=fixture(); $p=$service->preview(query());
        eq(count($repo->products),0); eq($p['sales_enabled'],false);
        eq(strpos(json_encode($repo->previews),'fixture-secret'),false);
        eq(isset($repo->previews[hash('sha256',$p['preview_token'])]),true);
    });
    $test('M16: selected row imported once and bound to server-held resource',function () {
        list($service,$repo,$api,$clock,$calls)=fixture(); $p=$service->preview(query()); $s=selection($p);
        $s[0]['resource']=['cityCode'=>'FORGED']; $result=$service->import($p['preview_token'],2,$s);
        eq($result['items'][0]['action'],'created_hidden'); eq(count($repo->products),1);
        eq($repo->products[100]['resource']['cityCode'],'SFO'); eq(count($calls->items),1,'import never purchases');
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
        foreach (['cartCalculatePrice','createAccount','renew','afterSettle','changePackage','changeProduct','suspendAccount','unsuspendAccount','terminateAccount','durationPrice'] as $method) {
            eq($module->$method([])['status'],400,$method);
        }
    });
    $test('M27: no generic write request exposed by API client',function () {
        $reflection=new \ReflectionClass(ApiClient::class);
        foreach (['createOrder','renew','request','post'] as $method) eq($reflection->hasMethod($method),false);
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
