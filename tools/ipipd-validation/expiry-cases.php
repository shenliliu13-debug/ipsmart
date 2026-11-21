<?php
use server\ipipd\lib\ExpiryRules;
use server\ipipd\lib\ExpiryApi;
use server\ipipd\logic\ExpiryMonitor;
use think\facade\Db;

$test('E09 upstream rename refreshes display without overwriting a custom product name',function()use($service,$gateway,$clock){
    list($renew,$g,$h)=renewFixtureP($service,$gateway,$clock);
    $productId=Db::name('host')->where('id',$h)->value('product_id');
    $oldName=Db::name('product')->where('id',$productId)->value('name');
    Db::name('product')->where('id',$productId)->update(['name'=>'我的自定义商品']);
    $d=Db::name('module_ipipd_delivery')->where('host_id',$h)->find();
    $fake=new class($d){
        public $d,$label='旧城市名',$country='USA',$fail=false,$calls=0;
        public function __construct($d){$this->d=$d;}
        public function fingerprint(){return hash('sha256',"https://api-sandbox.ipipd.com\nfixture-app");}
        public function inspect($id){return ['proxyId'=>$id,'ip'=>$this->d['ip'],'port'=>(int)$this->d['port'],'expiresAt'=>(string)($this->d['expires_at']*1000)];}
        public function locations(){
            $this->calls++;if($this->fail)throw new RuntimeException('unavailable');
            return [['code'=>$this->country,'name'=>'美国','type'=>'country','children'=>[['code'=>'STATE','type'=>'province','name'=>'省','children'=>[['code'=>'SFO','name'=>$this->label,'type'=>'city']]]]]];
        }
    };
    $cache=[];$m=new ExpiryMonitor(function()use($fake){return $fake;},function($k)use(&$cache){return $cache[$k]??null;},function($k,$v)use(&$cache){$cache[$k]=$v;});
    try {
        $r=$m->check($h);eqP($r['upstream_name'],'美国-旧城市名');eqP($r['product_name'],'我的自定义商品');
        $fake->label='新城市名';$m->check($h);eqP($fake->calls,1);
        foreach($cache as &$v)$v['checked_at']=time()-61;unset($v);
        $r=$m->check($h);eqP($r['upstream_name'],'美国-新城市名');eqP($r['product_name'],'我的自定义商品');
        $cache=[];$fake->country='CAN';eqP($m->check($h)['upstream_name'],null);
        $cache=[];$fake->country='USA';$fake->label='<script>bad</script>';eqP($m->check($h)['upstream_name'],null);
        $cache=[];$fake->fail=true;$r=$m->check($h);eqP($r['upstream_name'],null);eqP($r['normal'],true);
        eqP(Db::name('product')->where('id',$productId)->value('name'),'我的自定义商品');
    }finally{Db::name('product')->where('id',$productId)->update(['name'=>$oldName]);}
});

$base=['proxy_id'=>'PX1','ip'=>'192.0.2.10','port'=>1080,'local_expiry'=>1802592000];
$inst=['proxyId'=>'PX1','ip'=>'192.0.2.10','port'=>1080,'expiresAt'=>'1802592000000'];
foreach ([0=>true,60=>true,61=>false,-60=>true,-61=>false,2592000=>false,-2592000=>false] as $difference=>$normal) {
    $test('E01 difference '.$difference.' seconds',function()use($base,$inst,$difference,$normal){$i=$inst;$i['expiresAt']=(string)(($base['local_expiry']+$difference)*1000);eqP(ExpiryRules::evaluate($base,$i,[])['normal'],$normal);});
}
$test('E02 paid pending renewal is abnormal even when both dates match',function()use($base,$inst){$r=ExpiryRules::evaluate($base,$inst,[['order_id'=>21]]);eqP(array_column($r['reasons'],'code'),['PAID_RENEWAL_PENDING']);});
$test('E03 failed query cannot be mislabeled as expiry mismatch',function()use($base){$r=ExpiryRules::evaluate($base,null,[],'QUERY_UNVERIFIED');eqP(array_column($r['reasons'],'code'),['QUERY_UNVERIFIED']);eqP($r['upstream_expiry'],null);});
$test('E04 missing and wrong instances do not trust expiry',function()use($base,$inst){eqP(ExpiryRules::evaluate($base,null,[])['reasons'][0]['code'],'INSTANCE_MISSING');$inst['proxyId']='WRONG';$r=ExpiryRules::evaluate($base,$inst,[]);eqP($r['reasons'][0]['code'],'INSTANCE_CONFLICT');eqP($r['upstream_expiry'],null);});
$test('E05 changed IP or port requires review',function()use($base,$inst){foreach(['ip'=>'192.0.2.99','port'=>1081] as $k=>$v){$i=$inst;$i[$k]=$v;eqP(ExpiryRules::evaluate($base,$i,[])['reasons'][0]['code'],'CONNECTION_CHANGED');}});
$test('E06 seconds null malformed expiry never accepted as milliseconds',function()use($base,$inst){foreach([null,1802592000,'bad',true] as $v){$inst['expiresAt']=$v;eqP(ExpiryRules::evaluate($base,$inst,[])['reasons'][0]['code'],'EXPIRY_UNVERIFIED');}});
$test('E07 read-only adapter uses instance search and rejects procurement',function()use($inst){
    $paths=[];$api=new ExpiryApi('https://api-sandbox.ipipd.com','fake-app','fake-secret',function($url,$headers,$body)use(&$paths,$inst){
        $paths[]=parse_url($url,PHP_URL_PATH);$input=json_decode($body,true);eqP($input,['proxyIds'=>['PX1'],'current'=>0,'size'=>2]);
        return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>['current'=>0,'size'=>2,'total'=>1,'records'=>[$inst]]])];
    });
    eqP($api->inspect('PX1'),$inst);eqP($api->canSubmit(),false);rejectP(function()use($api){$api->create([],'FORBIDDEN');});eqP($paths,['/openapi/v2/static/instances']);
});
$test('E07b pull failure reports safe connection and HTTP details',function(){
    $timeout=new ExpiryApi('https://api-sandbox.ipipd.com','fake-app','fake-secret',function(){
        throw new DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
    });
    try{$timeout->inspect('PX1');throw new RuntimeException('expected timeout');}
    catch(DomainException $e){eqP($e->getMessage(),'IPIPD 连接超时；请检查服务器出网或代理设置');}
    $unavailable=new ExpiryApi('https://api-sandbox.ipipd.com','fake-app','fake-secret',function(){
        return ['status'=>503,'body'=>'upstream unavailable'];
    });
    try{$unavailable->inspect('PX1');throw new RuntimeException('expected HTTP failure');}
    catch(DomainException $e){eqP($e->getMessage(),'IPIPD 服务暂时异常（HTTP 503），请稍后重试');}
});
$test('E07c transient instance query is retried once without retrying writes',function()use($inst){
    $calls=0;
    $api=new ExpiryApi('https://api-sandbox.ipipd.com','fake-app','fake-secret',function()use(&$calls,$inst){
        $calls++;
        if($calls===1)throw new DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
        return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>[
            'current'=>0,'size'=>2,'total'=>1,'records'=>[$inst]
        ]])];
    });
    eqP($api->inspect('PX1'),$inst);
    eqP($calls,2);
    eqP($api->canSubmit(),false);
});
$test('E08 real DB pending bill, cache redaction and no business mutations',function()use($service,$gateway,$clock){
    list($renew,$g,$h)=renewFixtureP($service,$gateway,$clock);$bill=$renew->create($h,7,30,renewKeyP(),'20.00');
    $instance=Db::name('module_ipipd_delivery')->where('host_id',$h)->find();
    $fake=new class($instance) {
        public $calls=0,$i;
        public function __construct($i){$this->i=$i;}
        public function fingerprint(){return hash('sha256',"https://api-sandbox.ipipd.com\nfixture-app");}
        public function inspect($id){$this->calls++;return ['proxyId'=>$id,'ip'=>$this->i['ip'],'port'=>(int)$this->i['port'],'expiresAt'=>(string)($this->i['expires_at']*1000),'username'=>'MUST_NOT_CACHE','password'=>'MUST_NOT_CACHE'];}
    };
    $cache=[];$m=new ExpiryMonitor(function()use($fake){return $fake;},function($k)use(&$cache){return $cache[$k]??null;},function($k,$v)use(&$cache){$cache[$k]=$v;});
    eqP($m->check($h)['normal'],true); // Unpaid bill must not cause an alert.
    Db::name('order')->where('id',$bill['order_id'])->update(['status'=>'Paid','amount_unpaid'=>'0.00']); // Simulate missing paid hook.
    $tables=['host','order','order_item','module_ipipd_delivery','module_ipipd_operation','module_ipipd_renewal'];
    $before=[];foreach($tables as $t)$before[$t]=Db::name($t)->order($t==='module_ipipd_delivery'||$t==='module_ipipd_operation'?'host_id':'id')->select()->toArray();
    $r=$m->check($h);eqP($r['normal'],false);eqP($r['pending_bills'][0]['order_id'],$bill['order_id']);eqP($r['reasons'][0]['code'],'PAID_RENEWAL_PENDING');eqP($fake->calls,1);eqP($r['cached'],true);
    eqP(strpos(json_encode($cache),'MUST_NOT_CACHE'),false);eqP(strpos(json_encode($r),'password'),false);
    $page=$m->inventory($h-1,$h);eqP($page['host_ids'],[(int)$h]);eqP($page['next_after'],0);
    foreach($tables as $t)eqP(Db::name($t)->order($t==='module_ipipd_delivery'||$t==='module_ipipd_operation'?'host_id':'id')->select()->toArray(),$before[$t]);
    // Binding conflict must not call upstream or use a prior good cache result.
    Db::name('module_ipipd_snapshot')->where('host_id',$h)->update(['fingerprint'=>str_repeat('0',64)]);
    eqP($m->check($h)['reasons'][1]['code'],'BINDING_INVALID');eqP($fake->calls,1);
    Db::name('host')->where('id',$h)->update(['status'=>'Deleted']);rejectP(function()use($m,$h){$m->check($h);});
});
