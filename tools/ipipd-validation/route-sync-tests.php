<?php
namespace IpipdRouteSyncTests;

use server\ipipd\lib\ProductGroup;
use server\ipipd\lib\RouteSyncRepository;
use server\ipipd\logic\RouteSyncRunner;

if (PHP_SAPI!=='cli') { exit; }
spl_autoload_register(function ($class) {
    $prefix='server\\ipipd\\';
    if (strpos($class,$prefix)===0) {
        $path=dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if (is_file($path)) require $path;
    }
});
if (!defined('IDCSMART_ROOT')) define('IDCSMART_ROOT','/www/wwwroot/example-site/');

class MemoryStatusRepository implements RouteSyncRepository
{
    public $mappings=[];
    public $statusRow=null;
    public $starts=0;
    public function start($startedAt)
    {
        $this->starts++;
        $this->statusRow=['id'=>1,'state'=>'running','last_started_at'=>$startedAt,'run_count'=>$this->starts];
        return null;
    }
    public function finish(array $result,$finishedAt)
    {
        $this->statusRow=array_merge($result,['id'=>1,'last_finished_at'=>$finishedAt,'run_count'=>$this->starts]);
        return $this->statusRow;
    }
    public function activeMappings() { return $this->mappings; }
    public function status() { return $this->statusRow; }
}

class FixtureClient
{
    public $failure='';
    public function tags()
    {
        if ($this->failure!=='') throw new \DomainException($this->failure);
        return [['code'=>'NONE'],['code'=>'PREMIUM']];
    }
}

class FixtureCatalog
{
    public $row,$appendCalls=[],$previewCalls=0,$failAppend=false;
    public function __construct(array $row) { $this->row=$row; }
    public function preview(array $query)
    {
        $this->previewCalls++;
        $row=$this->row;
        $row['pricing']['mode']=$row['pricing']['mode'];
        return ['preview_token'=>str_repeat('a',64),'rows'=>[$row]];
    }
    public function append($token,array $selected)
    {
        if ($this->failAppend) throw new \DomainException('预览已过期');
        $this->appendCalls[]=$selected;
        $keys=$selected[0]['variants'];
        return ['items'=>[['key'=>$selected[0]['key'],'appended'=>count($keys)]]];
    }
}

function eq($actual,$expected,$label='')
{
    if ($actual!==$expected) throw new \RuntimeException($label.' expected '.json_encode($expected).', got '.json_encode($actual));
}

function fixture($pricingMode='profit_percent',$currentPrice=null,$newCost='12.00')
{
    $serverId=7;$country='USA';$city='USANYSNYC';
    $existingKey=ProductGroup::variantKey($serverId,$country,$city,'line',2,'NONE');
    $newKey=ProductGroup::variantKey($serverId,$country,$city,'tiktok',1,'PREMIUM');
    $groupKey=ProductGroup::key($serverId,$country,$city);
    $resource=['countryCode'=>$country,'cityCode'=>$city,'pricing'=>['mode'=>$pricingMode,'value'=>$pricingMode==='fixed'?'10.00':'20.00'],
        'variants'=>[['key'=>$existingKey,'businessType'=>'line','ispType'=>2,'tag'=>'NONE','upstream_cost'=>'10.00','available_count'=>10,'sale_price'=>'12.00']]];
    if ($currentPrice!==null) $resource['pricing']['current_product_price']=$currentPrice;
    $row=['key'=>$groupKey,'existing_product_id'=>9,'existing_product_name'=>'City group','pricing'=>$resource['pricing'],
        'new_variants'=>[['key'=>$newKey,'businessType'=>'tiktok','ispType'=>1,'tag'=>'PREMIUM',
            'upstream_price'=>$newCost,'currency'=>'CNY','available_count'=>8]],'variants'=>[]];
    $repo=new MemoryStatusRepository();
    $repo->mappings=[['resource_key'=>$groupKey,'server_id'=>$serverId,'product_id'=>9,'resource'=>json_encode($resource)]];
    $client=new FixtureClient();$service=new FixtureCatalog($row);
    $runner=new RouteSyncRunner(
        $repo,
        function () use ($client) { return $client; },
        function () use ($service) { return $service; },
        function () { return 1700000000; }
    );
    return [$runner,$repo,$client,$service,$newKey,$groupKey];
}

$passed=0;
$test=function ($name,callable $fn) use (&$passed) {
    try { $fn();$passed++;echo 'PASS '.$name."\n"; }
    catch (\Throwable $e) { echo 'FAIL '.$name.': '.$e->getMessage()."\n";exit(1); }
};

$test('R01 profit-priced city automatically appends each newly discovered route once',function () {
    list($runner,$repo,$client,$service,$newKey,$groupKey)=fixture();
    $result=$runner->run();
    eq($result['state'],'success',json_encode($result,JSON_UNESCAPED_UNICODE));eq($result['added_count'],1);eq($result['pending_count'],0);
    eq(count($service->appendCalls),1);eq($service->appendCalls[0][0]['variants'],[$newKey]);
    eq($repo->statusRow['state'],'success');eq($repo->statusRow['added_count'],1);
});

$test('R02 fixed price below a new route cost is left pending without changing price',function () {
    list($runner,$repo,$client,$service)=fixture('fixed','10.00','25.00');
    $result=$runner->run();
    eq($result['state'],'partial');eq($result['added_count'],0);eq($result['pending_count'],1);
    eq($service->appendCalls,[]);
});

$test('R03 fixed price covering the new route appends normally',function () {
    list($runner,$repo,$client,$service)=fixture('fixed','30.00','25.00');
    $result=$runner->run();
    eq($result['state'],'success');eq($result['added_count'],1);eq(count($service->appendCalls),1);
});

$test('R04 append failure is recorded as abnormal instead of silently succeeding',function () {
    list($runner,$repo,$client,$service)=fixture();
    $service->failAppend=true;
    $result=$runner->run();
    eq($result['state'],'failed');eq($result['added_count'],0);eq($result['pending_count'],1);
    eq($repo->statusRow['state'],'failed');
});

$test('R05 interface failure is visible and no status is reported as success',function () {
    list($runner,$repo,$client)=fixture();
    $client->failure='IPIPD 连接超时';
    $result=$runner->run();
    eq($result['state'],'failed');eq($result['added_count'],0);
    if (strpos($result['message'],'IPIPD 连接超时')===false) throw new \RuntimeException('failure detail missing');
});

$test('R06 no imported city products performs no upstream request',function () {
    $repo=new MemoryStatusRepository();
    $called=0;
    $runner=new RouteSyncRunner(
        $repo,
        function () use (&$called) { $called++;return new FixtureClient(); },
        function () use (&$called) { $called++;return null; },
        function () { return 1700000000; }
    );
    $result=$runner->run();
    eq($result['state'],'no_change');eq($result['request_count'],0);eq($called,0);
});

$test('R07 a checked product is counted even when no new route exists',function () {
    list($runner,$repo,$client,$service)=fixture();
    $service->row['new_variants']=[];
    $result=$runner->run();
    eq($result['state'],'no_change');eq($result['scanned_product_count'],1);eq($result['request_count'],4);
});

$cli=file_get_contents(dirname(__DIR__,2).'/public/plugins/server/ipipd/cli/route_sync.php');
$test('R08 command-line entry is CLI-only, locked and installs its status schema',function () use ($cli) {
    if (strpos($cli,"PHP_SAPI!=='cli'")===false) throw new \RuntimeException('missing CLI guard');
    if (strpos($cli,'LOCK_EX|LOCK_NB')===false) throw new \RuntimeException('missing process lock');
    if (strpos($cli,'RouteSyncSchema::install()')===false) throw new \RuntimeException('missing schema initialization');
});

$presenterStatus=function($row,$initialized=true) {
    $class=new \ReflectionClass('server\\ipipd\\logic\\RouteSyncPresenter');
    $method=$class->getMethod('payload');
    $method->setAccessible(true);
    return $method->invoke(null,$row,$initialized);
};

$test('R09 module presents one exact PHP command and a seven-day schedule',function () use ($presenterStatus) {
    $result=$presenterStatus(null,true);
    eq($result['interval_days'],7);
    eq($result['next_schedule_at'],0);
    eq(strpos($result['command'],'cd ')===false,true);
    eq(strpos($result['command'],'php /www/wwwroot/example-site/')===0,true);
    eq(strpos($result['command'],"'php'")===false,true);
    if (strpos($result['command'],'/www/wwwroot/example-site/public/plugins/server/ipipd/cli/route_sync.php')===false ||
        substr($result['command'],-4)!==' run') {
        throw new \RuntimeException('module command does not contain the exact deployed script path');
    }
    if (strpos($result['schedule_label'],'每 7 天执行一次')===false) throw new \RuntimeException('seven-day schedule label missing');
});

$test('R10 a successful run older than eight days is reported as overdue',function () use ($presenterStatus) {
    $now=time();
    $result=$presenterStatus([
        'state'=>'no_change',
        'last_started_at'=>$now-9*86400,
        'last_finished_at'=>$now-9*86400+5,
        'last_success_at'=>$now-9*86400+5,
        'run_count'=>4,
        'added_count'=>0,
        'pending_count'=>0,
        'scanned_product_count'=>2,
        'request_count'=>12,
        'message'=>'本次检查 2 个商品组，新增 0 条线路。',
    ]);
    eq($result['state'],'overdue');
    eq($result['state_label'],'异常·任务超期');
    eq($result['healthy'],false);
    if (strpos($result['message'],'超过 8 天')===false) throw new \RuntimeException('overdue explanation missing');
});

echo 'ROUTE SYNC RESULT passed='.$passed.' failed=0'."\n";
