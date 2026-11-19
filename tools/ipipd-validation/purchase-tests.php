<?php
// Dedicated MySQL fixture only. All upstream procurement is a DB-backed fake, NEVER HTTP.
if (PHP_SAPI!=='cli' || getenv('IPIPD_LOCAL_MYSQL_TEST')!=='1') { exit(2); }
// The standalone fixture does not bootstrap IDCsmart's global helper file.
if (!function_exists('aes_password_decode')) {
    function aes_password_decode($value) { return $value; }
}
require_once __DIR__.'/native-purchase-fixtures.php';
require dirname(__DIR__,2).'/vendor/autoload.php';
spl_autoload_register(function ($class) {
    $p='server\\ipipd\\';
    if (strpos($class,$p)===0) { require dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($p))).'.php'; }
});
use think\facade\Db;
use server\ipipd\lib\CredentialVault;
use server\ipipd\lib\PurchaseApi;
use server\ipipd\lib\PurchaseGateway;
use server\ipipd\lib\LineOptions;
use server\ipipd\lib\CatalogRules;
use server\ipipd\logic\PurchaseSchema;
use server\ipipd\logic\PurchaseService;
use server\ipipd\logic\Schema;

function eqP($a,$b,$message='') { if ($a!==$b) { throw new RuntimeException($message.' expected '.json_encode($b).', got '.json_encode($a)); } }
function rejectP(callable $fn) { try { $fn(); } catch (Throwable $e) { return; } throw new RuntimeException('Expected rejection'); }
function seedP($table,array $row) {
    foreach (Db::query('SHOW COLUMNS FROM `fixture_'.$table.'`') as $c) {
        if (!array_key_exists($c['Field'],$row) && $c['Null']==='NO' && $c['Default']===null && strpos($c['Extra'],'auto_increment')===false) { $row[$c['Field']]=''; }
    }
    return Db::name($table)->insertGetId($row);
}
$worker=($argv[1] ?? '')==='--worker';
$dbName=$worker ? ($argv[2] ?? '') : 'ipipd_validation_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
if (!preg_match('/^ipipd_validation_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}$/D',$dbName)) { throw new RuntimeException('Invalid fixture namespace'); }
$pdo=new PDO('mysql:host=127.0.0.1;port=33571;charset=utf8mb4','ipipd_fixture','LocalFixtureOnly-57-NotAnApiKey',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$version=$pdo->query('SELECT VERSION()')->fetchColumn();
if (strpos($version,'5.7.')!==0) { throw new RuntimeException('Wrong MySQL version'); }
if (!$worker) { $pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4'); }
$pdo->exec('USE `'.$dbName.'`');
$manager=new think\DbManager();
$manager->setConfig(['default'=>'fixture','auto_timestamp'=>false,'connections'=>['fixture'=>[
    'type'=>'mysql','hostname'=>'127.0.0.1','hostport'=>33571,'database'=>$dbName,'username'=>'ipipd_fixture',
    'password'=>'LocalFixtureOnly-57-NotAnApiKey','charset'=>'utf8mb4','prefix'=>'fixture_','debug'=>false,'fields_strict'=>true,'break_reconnect'=>false,
]]]);
think\Container::getInstance()->instance('think\\DbManager',$manager);
if (!$worker) {
    $sql=file_get_contents(dirname(__DIR__,2).'/public/install/idcsmart.sql');
    foreach (['host','order','order_item','product','server','task','task_wait','client'] as $table) {
        if (!preg_match('/CREATE TABLE `idcsmart_'.$table.'` \(.*?\) ENGINE=[^;]+;/s',$sql,$m)) { throw new RuntimeException('Missing table DDL'); }
        Db::execute(str_replace('`idcsmart_'.$table.'`','`fixture_'.$table.'`',$m[0]));
    }
    Schema::install(); PurchaseSchema::install();
    Db::execute('CREATE TABLE fixture_fake_upstream (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, external_no VARCHAR(96) NOT NULL, response TEXT NOT NULL) ENGINE=InnoDB');
    seedP('server',['id'=>5,'module'=>'ipipd','status'=>1,'url'=>'https://api-sandbox.ipipd.com','username'=>'fixture-app','password'=>'fixture-secret']);
    Db::name('module_ipipd_source')->insert(['server_id'=>5,'fingerprint'=>hash('sha256',"https://api-sandbox.ipipd.com\nfixture-app"),'create_time'=>1800000000]);
    $id=seedP('product',['id'=>5,'name'=>'Fixture','rel_id'=>5,'type'=>'server','auto_setup'=>0,'pay_type'=>'recurring_prepayment']);
    Db::name('module_ipipd_product')->insert(['resource_key'=>str_repeat('a',64),'server_id'=>5,'product_id'=>5,
        'resource'=>json_encode(['countryCode'=>'USA','cityCode'=>'SFO','businessType'=>'RESIDENTIAL','ispType'=>2,'tag'=>'NONE']),
        'prices'=>json_encode([30=>'20.00',60=>'38.00',90=>'56.00']),'available_count'=>100,'create_time'=>1800000000]);
    putenv('IPIPD_TEST_VAULT_KEY='.base64_encode(random_bytes(32)));
}
LineOptions::setTestResolver(function ($client,array $resource,$tag,$cidr='') {
    $tag=CatalogRules::code($tag);
    if (!is_string($cidr)) throw new InvalidArgumentException('fixture CIDR');
    $cidr=trim($cidr);
    if ($cidr!=='' && !preg_match('/^(?:[0-9]{1,3}\.){3}[0-9]{1,3}\/[0-9]{1,2}$/D',$cidr)) {
        throw new InvalidArgumentException('fixture CIDR');
    }
    return ['tag'=>$tag,'line_id'=>'fixture-line-'.$tag,'cidr'=>$cidr];
});
class FakePurchaseGateway implements PurchaseGateway {
    public $writes=true,$loseReply=false,$empty=false,$mutate=null,$beforeReturn=null,$preflightFails=false,$createFailure=false;
    public $resetCalls=0,$currentCalls=0,$resetLost=false,$resetChanged=true;
    public $resetResult=['username'=>'ResetUser9','password'=>'ResetPass9'];
    public $resetCurrent=['username'=>'fixture-user','password'=>'fixture-only-proxy-password'];
    public function fingerprint() { return hash('sha256',"https://api-sandbox.ipipd.com\nfixture-app"); }
    public function canSubmit() { return $this->writes; }
    public function verifyLineSelection(array $resource,$tag,$cidr='') { return ['tag'=>CatalogRules::code($tag),'line_id'=>'fixture-line-'.CatalogRules::code($tag),'cidr'=>trim((string)$cidr)]; }
    public function preflight(array $snapshot) { if ($this->preflightFails) { throw new RuntimeException('fixture unavailable'); } }
    public function create(array $s,$external) {
        $proxy='PX'.bin2hex(random_bytes(8));
        $response=['order'=>['orderNo'=>'ORD'.bin2hex(random_bytes(8)),'externalOrderNo'=>$external,'status'=>3,'type'=>1,'quantity'=>1,
            'days'=>$s['days'],'currency'=>$s['currency'],'instances'=>[['proxyId'=>$proxy]]],
            'instance'=>['proxyId'=>$proxy,'status'=>2,'autoRenew'=>false,'countryCode'=>'USA','cityCode'=>'SFO','ispType'=>2,
                'ip'=>'192.0.2.10','port'=>1080,'username'=>'fixture-user','password'=>'fixture-only-proxy-password',
                'activatedAt'=>'1800000000000','expiresAt'=>(string)((1800000000+$s['days']*86400)*1000)]];
        Db::name('fake_upstream')->insert(['external_no'=>$external,'response'=>json_encode($response)]);
        if ($this->createFailure) {
            $response['order']['status']=4;
            Db::name('fake_upstream')->where('external_no',$external)->update(['response'=>json_encode($response)]);
            throw new RuntimeException('simulated insufficient upstream balance');
        }
        if ($this->loseReply) { throw new RuntimeException('simulated response lost'); }
        return $response['order']['orderNo'];
    }
    public function lookup(array $snapshot,$external,$orderNo) {
        if ($this->empty) { return null; }
        $rows=Db::name('fake_upstream')->where('external_no',$external)->select()->toArray();
        if (!$rows) { return null; }
        if (count($rows)!==1) { throw new UnexpectedValueException('duplicate upstream purchase'); }
        $r=json_decode($rows[0]['response'],true);
        if ($this->mutate) { $r=call_user_func($this->mutate,$r); }
        if ($this->beforeReturn) { call_user_func($this->beforeReturn); }
        return $r;
    }
    public function lookupByOrderNo(array $snapshot,$orderNo) {
        if ($this->empty) { return null; }
        $matches=[];
        foreach(Db::name('fake_upstream')->select()->toArray() as $row) {
            $r=json_decode($row['response'],true);
            if (($r['order']['orderNo'] ?? null)===$orderNo) { $matches[]=$r; }
        }
        if (!$matches) { return null; }
        if (count($matches)!==1) { throw new UnexpectedValueException('duplicate upstream order'); }
        $r=$matches[0];
        if ($this->mutate) { $r=call_user_func($this->mutate,$r); }
        if ($this->beforeReturn) { call_user_func($this->beforeReturn); }
        return $r;
    }
    public function resetCredentials($proxyId) {
        $this->resetCalls++;
        if ($this->resetChanged) { $this->resetCurrent=$this->resetResult; }
        if ($this->resetLost) { throw new RuntimeException('simulated reset response lost'); }
        return $this->resetResult;
    }
    public function currentCredentials($proxyId) {
        $this->currentCalls++;
        return $this->resetCurrent;
    }
}
$vault=new CredentialVault(getenv('IPIPD_TEST_VAULT_KEY'));
$clock=(object)['now'=>1800000000]; $gateway=new FakePurchaseGateway();
function serviceP($gateway,$vault,$clock) { return new PurchaseService(function () use ($gateway) { return $gateway; },$vault,function () use ($clock) { return $clock->now; }); }
$service=serviceP($gateway,$vault,$clock);
if ($worker) { $service->step((int)$argv[3]); echo 'worker_ok'; exit(0); }
function fixtureP($service,array $custom=[]) {
    $order=seedP('order',['client_id'=>7,'status'=>'Unpaid','amount'=>'20.00','amount_unpaid'=>'20.00']);
    $host=seedP('host',['client_id'=>7,'order_id'=>$order,'product_id'=>5,'server_id'=>5,'status'=>'Unpaid',
        'billing_cycle'=>'recurring_prepayment','billing_cycle_time'=>2592000,'first_payment_amount'=>'20.00']);
    $item=seedP('order_item',['order_id'=>$order,'client_id'=>7,'host_id'=>$host,'product_id'=>5,'type'=>'host','rel_id'=>$host,'amount'=>'20.00']);
    $service->capture($host,'CNY',$custom); return [$order,$host,$item];
}
function payP($service,$order,$host) {
    Db::name('order')->where('id',$order)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
    Db::name('host')->where('id',$host)->update(['status'=>'Pending']);
    $service->paid($order);
}
// Explicit legacy fixture: real pre-policy snapshots have no field_policy field.
function legacySnapshotP($host) {
    $data=json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$host)->value('payload'),true);
    unset($data['field_policy']);
    Db::name('module_ipipd_snapshot')->where('host_id',$host)->update(['payload'=>json_encode($data)]);
}
function stateP($host) { return Db::name('module_ipipd_operation')->where('host_id',$host)->value('state'); }
function pollsP($service,$clock,$host) { $clock->now+=200; $service->step($host); }
$passed=0; $failed=0;
$test=function ($name,callable $fn) use (&$passed,&$failed,$gateway,$clock) {
    $clock->now=1800000000;
    $gateway->writes=true; $gateway->loseReply=false; $gateway->empty=false; $gateway->mutate=null; $gateway->beforeReturn=null; $gateway->preflightFails=false; $gateway->createFailure=false;
    $gateway->resetCalls=0; $gateway->currentCalls=0; $gateway->resetLost=false; $gateway->resetChanged=true;
    $gateway->resetResult=['username'=>'ResetUser9','password'=>'ResetPass9'];
    $gateway->resetCurrent=['username'=>'fixture-user','password'=>'fixture-only-proxy-password'];
    try { $fn(); $passed++; echo 'PASS '.$name."\n"; }
    catch (Throwable $e) { $failed++; echo 'FAIL '.$name.': '.$e->getMessage()."\n"; }
};
echo 'PHP '.PHP_VERSION.'; MySQL '.$version.'; '.$dbName."; real PurchaseService/ORM, NO HTTP\n";
$test('F01: unpaid order cannot enqueue purchase',function () use ($service) {
    list($o,$h)=fixtureP($service); rejectP(function () use ($service,$o) { $service->paid($o); }); eqP(stateP($h),null);
});
$test('F02: forged client or item ownership cannot enqueue',function () use ($service) {
    list($o,$h,$i)=fixtureP($service); Db::name('order_item')->where('id',$i)->update(['client_id'=>8]);
    rejectP(function () use ($service,$o,$h) { payP($service,$o,$h); }); eqP(stateP($h),null);
});
$test('F03: purchase snapshot survives later catalog edits',function () use ($service,$clock) {
    list($o,$h)=fixtureP($service); $old=Db::name('module_ipipd_product')->where('product_id',5)->value('prices');
    Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>json_encode([30=>'99.00'])]);
    try { payP($service,$o,$h); $service->step($h); pollsP($service,$clock,$h); eqP(stateP($h),'delivered'); }
    finally { Db::name('module_ipipd_product')->where('product_id',5)->update(['prices'=>$old]); }
});
$test('F03-isp: selected broadcast IP type is frozen in the purchase snapshot',function () use ($service) {
    list($o,$h)=fixtureP($service,['ipipd_isp_type'=>'1']);
    $payload=json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);
    eqP($payload['resource']['ispType'],1);
});
$test('F03A: legacy paid order without a snapshot recovers only from matching local payment records',function () use ($service) {
    list($o,$h)=fixtureP($service);
    Db::name('module_ipipd_snapshot')->where('host_id',$h)->delete();
    Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
    Db::name('host')->where('id',$h)->update(['status'=>'Pending']);
    $service->capturePaidLegacy($h,'CNY');
    $payload=json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);
    eqP($payload['captured_after_payment'],true);
    eqP($payload['legacy_paid_recovery'],'ipipd-paid-recovery-20261119');
    eqP($payload['unit_price'],'20.00');
    $service->paid($o);eqP(stateP($h),'ready');
});
$test('F03B: payment hook recovers a legacy snapshot and queues only after local recovery',function () use ($service) {
    $GLOBALS['ipipd_native_config']['currency_code']='CNY';
    list($o,$h)=fixtureP($service);
    Db::name('module_ipipd_snapshot')->where('host_id',$h)->delete();
    Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
    Db::name('host')->where('id',$h)->update(['status'=>'Pending']);
    $before=(int)Db::name('module_ipipd_operation')->where('host_id',$h)->count();
    \server\ipipd\logic\PurchaseRuntime::paid($o);
    eqP($before,0);
    eqP((int)Db::name('module_ipipd_snapshot')->where('host_id',$h)->count(),1);
    eqP(stateP($h),'ready');
});
$test('F03C: administrator Open recovers a legacy snapshot and creates a ready task without upstream access',function () use ($service) {
    $GLOBALS['ipipd_native_config']['currency_code']='CNY';
    list($o,$h)=fixtureP($service);
    Db::name('module_ipipd_snapshot')->where('host_id',$h)->delete();
    Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
    Db::name('host')->where('id',$h)->update(['status'=>'Pending']);
    \server\ipipd\logic\PurchaseRuntime::ensurePaidSnapshot($h);
    eqP((int)Db::name('module_ipipd_snapshot')->where('host_id',$h)->count(),1);
    eqP(stateP($h),'ready');
});
$test('F04: accepted purchase stays Pending; only lookup activates and encrypts credentials',function () use ($service,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    eqP(stateP($h),'processing'); eqP(Db::name('host')->where('id',$h)->value('status'),'Pending');
    eqP((int)Db::name('host')->where('id',$h)->value('due_time'),0);
    pollsP($service,$clock,$h); eqP(stateP($h),'delivered');
    $row=Db::name('module_ipipd_delivery')->where('host_id',$h)->find(); eqP(strpos($row['credentials'],'fixture-only'),false);
    eqP($service->customer($h,7,true)['credentials']['password'],'fixture-only-proxy-password');
    eqP((int)Db::name('host')->where('id',$h)->value('due_time'),1802592000);
    eqP((int)Db::name('module_ipipd_outbox')->where('host_id',$h)->count(),1);
});
$test('F04-sync: native host pull reconciles an already-submitted order without a second purchase',function () use ($service,$clock) {
    $before=(int)Db::name('fake_upstream')->count(); list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    $clock->now+=200; $result=$service->syncExisting($h);
    eqP($result['state'],'delivered'); eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),1);
    eqP((int)Db::name('fake_upstream')->count(),$before+1); eqP((int)Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),1);
});
$test('F04-manual-sync: an upstream-console order can be linked by its order number without another purchase',function () use ($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h);
    $snapshot=json_decode(Db::name('module_ipipd_snapshot')->where('host_id',$h)->value('payload'),true);
    $number=$gateway->create($snapshot,'MANUAL-UPSTREAM-EXT-'.$h);
    $before=(int)Db::name('fake_upstream')->count();
    Db::name('module_ipipd_operation')->where('host_id',$h)->delete();
    Db::name('host')->where('id',$h)->update(['name'=>$number]);
    $clock->now+=200;
    $result=$service->syncExisting($h,'admin:1');
    eqP($result['state'],'delivered');
    eqP((int)Db::name('fake_upstream')->count(),$before);
    $op=Db::name('module_ipipd_operation')->where('host_id',$h)->find();
    eqP($op['upstream_no'],$number); eqP((int)$op['attempts'],1);
    eqP(strpos($op['external_no'],'MANUAL-'),0);
    eqP(Db::name('host')->where('id',$h)->value('status'),'Active');
    $audit=Db::name('module_ipipd_recovery')->where('host_id',$h)->find();
    eqP($audit['actor'],'admin:1');
});
$test('F05: repeated payment never resubmits; ambiguous native Pending regression is held for review',function () use ($service,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h);
    for ($i=0;$i<5;$i++) { $service->paid($o); $service->step($h); }
    pollsP($service,$clock,$h); payP($service,$o,$h); eqP(Db::name('host')->where('id',$h)->value('status'),'Pending');
    eqP($service->customer($h,7)['state'],'local_review');
    Db::name('host')->where('id',$h)->update(['status'=>'Suspended']); $service->paid($o);
    eqP(Db::name('host')->where('id',$h)->value('status'),'Suspended');
    $external=Db::name('module_ipipd_operation')->where('host_id',$h)->value('external_no');
    eqP((int)Db::name('fake_upstream')->where('external_no',$external)->count(),1);
    eqP((int)Db::name('module_ipipd_outbox')->where('host_id',$h)->count(),1);
});
$test('F06: lost create response survives service restart and reconciles WITHOUT resubmission',function () use ($service,$gateway,$vault,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $gateway->loseReply=true; $service->step($h); eqP(stateP($h),'uncertain');
    $restart=serviceP($gateway,$vault,$clock); pollsP($restart,$clock,$h); eqP(stateP($h),'delivered');
    eqP((int)Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),1);
});
$test('F07: crashed submitting claim is queried, never reset to ready',function () use ($service,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h);
    Db::name('module_ipipd_operation')->where('host_id',$h)->update(['state'=>'submitting','attempts'=>1,'submitted_at'=>$clock->now,'lease_until'=>$clock->now+120]);
    pollsP($service,$clock,$h); eqP(stateP($h),'uncertain');
    $external=Db::name('module_ipipd_operation')->where('host_id',$h)->value('external_no'); eqP((int)Db::name('fake_upstream')->where('external_no',$external)->count(),0);
});
$test('F08: missing order remains unknown then reaches bounded manual review',function () use ($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h); $gateway->empty=true;
    pollsP($service,$clock,$h); eqP(stateP($h),'uncertain');
    $clock->now+=86400; $service->step($h); eqP(stateP($h),'manual_review');
});
foreach (['external','days','currency','multiple','location','autoRenew','seconds'] as $kind) {
    $test('F09-'.$kind.': inconsistent authoritative result cannot deliver',function () use ($service,$gateway,$clock,$kind) {
        list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
        $gateway->mutate=function ($r) use ($kind) {
            if ($kind==='external') { $r['order']['externalOrderNo']='wrong'; }
            if ($kind==='days') { $r['order']['days']=90; }
            if ($kind==='currency') { $r['order']['currency']='USD'; }
            if ($kind==='multiple') { $r['order']['quantity']=2; }
            if ($kind==='location') { $r['instance']['cityCode']='NYC'; }
            if ($kind==='autoRenew') { $r['instance']['autoRenew']=true; }
            if ($kind==='seconds') { $r['instance']['expiresAt']='1802592000'; }
            return $r;
        };
        pollsP($service,$clock,$h); eqP(stateP($h),'manual_review'); eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),0);
    });
}
$test('F10: confirmed upstream failure creates no delivery or success event',function () use ($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    $gateway->mutate=function ($r) { $r['order']['status']=4; return $r; };
    pollsP($service,$clock,$h); eqP(stateP($h),'failed_confirmed'); eqP((int)Db::name('module_ipipd_outbox')->where('host_id',$h)->count(),0);
});
$test('F10-retry: confirmed failure can be retried once; native Open is idempotent while ready',function () use ($service,$gateway,$clock) {
    $beforeUpstream=(int)Db::name('fake_upstream')->count();
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $gateway->createFailure=true;
    $service->step($h); eqP(stateP($h),'uncertain');
    $clock->now+=200; $service->step($h); eqP(stateP($h),'failed_confirmed');
    $oldExternal=Db::name('module_ipipd_operation')->where('host_id',$h)->value('external_no');
    $gateway->createFailure=false; $retry=$service->retryFailed($h,'native_create');
    eqP($retry['state'],'ready'); eqP(stateP($h),'ready');
    eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->value('upstream_no'),'');
    eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->value('external_no')!==$oldExternal,true);
    $retryAgain=$service->retryFailed($h,'native_create');
    eqP($retryAgain['state'],'ready');
    eqP($retryAgain['external_no'],$retry['external_no']);
    eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->value('external_no'),$retry['external_no']);
    $service->step($h); eqP(stateP($h),'processing');
    Db::name('module_ipipd_operation')->where('host_id',$h)->update(['next_at'=>$clock->now]);
    $service->step($h); eqP(stateP($h),'delivered');
    eqP((int)Db::name('fake_upstream')->count()-$beforeUpstream,2); eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),1);
});
$test('F11: cross-client access, unauthenticated reveal and ciphertext swapping fail closed',function () use ($service,$clock,$vault) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h); pollsP($service,$clock,$h);
    rejectP(function () use ($service,$h) { $service->customer($h,8,true); });
    rejectP(function () use ($service,$h) { $service->customer($h,0,true); });
    eqP(isset($service->customer($h,7)['credentials']),false);
    $encoded=Db::name('module_ipipd_delivery')->where('host_id',$h)->value('credentials');
    rejectP(function () use ($vault,$encoded) { $vault->open($encoded,'wrong-host-context'); });
    $bytes=base64_decode(substr($encoded,3)); $bytes[30]=chr(ord($bytes[30])^1);
    Db::name('module_ipipd_delivery')->where('host_id',$h)->update(['credentials'=>'g1.'.base64_encode($bytes)]);
    rejectP(function () use ($service,$h) { $service->customer($h,7,true); });
});
$test('F12: outbox insertion failure rolls back delivery, host activation and terminal state',function () use ($service,$clock,$pdo) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    $pdo->exec("CREATE TRIGGER fixture_fail_delivery BEFORE INSERT ON fixture_module_ipipd_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected fixture failure'");
    try { pollsP($service,$clock,$h); }
    finally { $pdo->exec('DROP TRIGGER fixture_fail_delivery'); }
    eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),0);
    eqP(Db::name('host')->where('id',$h)->value('status'),'Pending'); eqP(stateP($h),'uncertain');
    $clock->now+=3600; $service->step($h); eqP(stateP($h),'delivered');
});
$test('F13: revoked lease fences a stale lookup completion',function () use ($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h);
    $gateway->beforeReturn=function () use ($h) { Db::name('module_ipipd_operation')->where('host_id',$h)->update(['lease_token'=>str_repeat('f',32)]); };
    pollsP($service,$clock,$h); eqP((int)Db::name('module_ipipd_delivery')->where('host_id',$h)->count(),0);
});
$test('F14: write gate and failed preflight do not consume the durable purchase claim',function () use ($service,$gateway,$clock) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $gateway->writes=false; $service->step($h); eqP(stateP($h),'ready');
    $gateway->writes=true; $gateway->preflightFails=true; $service->step($h); eqP(stateP($h),'ready');
    eqP((int)Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),0);
    $gateway->preflightFails=false;
    $retry=$service->retryFailed($h,'native_create');
    eqP($retry['state'],'ready');
    Db::name('module_ipipd_operation')->where('host_id',$h)->update(['next_at'=>$clock->now]);
    $service->step($h); eqP(stateP($h),'processing');
    eqP((int)Db::name('module_ipipd_operation')->where('host_id',$h)->value('attempts'),1);
});
$test('F15: refunded payment is rechecked before procurement',function () use ($service) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); Db::name('order')->where('id',$o)->update(['refund_amount'=>'20.00']);
    rejectP(function () use ($service,$h) { $service->step($h); }); eqP(stateP($h),'ready');
});
$test('F16: two PHP worker processes can send only ONE non-idempotent fake purchase',function () use ($service,$dbName) {
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $jobs=[];
    for ($i=0;$i<2;$i++) {
        $args=[PHP_BINARY,'-c',php_ini_loaded_file(),__FILE__,'--worker',$dbName,(string)$h];
        $cmd=PHP_VERSION_ID>=70400 ? $args : implode(' ',array_map('escapeshellarg',$args));
        $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
        if (!is_resource($proc)) { throw new RuntimeException('Failed to start fixture worker'); }
        fclose($pipes[0]); $jobs[]=[$proc,$pipes];
    }
    foreach ($jobs as $job) {
        $out=stream_get_contents($job[1][1]); $err=stream_get_contents($job[1][2]); fclose($job[1][1]); fclose($job[1][2]);
        eqP(proc_close($job[0]),0,'worker '.$err); eqP($out,'worker_ok');
    }
    $external=Db::name('module_ipipd_operation')->where('host_id',$h)->value('external_no');
    eqP((int)Db::name('fake_upstream')->where('external_no',$external)->count(),1);
});
$test('F17: POST signs exactly the transmitted JSON bytes and uses quantity ONE',function () {
    $calls=[]; $api=new PurchaseApi('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',true,function ($url,$headers,$body) use (&$calls) {
        $calls=[$url,$headers,$body]; return ['status'=>200,'body'=>'{"success":true,"code":"SUCCESS","data":{"orderNo":"ORD1"}}'];
    },null,function () { return 1800000000; },function () { return '12345678-1234-4123-8123-123456789abc'; });
    $api->create(['resource'=>['cityCode'=>'SFO','businessType'=>'RESIDENTIAL','ispType'=>2,'tag'=>'NONE'],'days'=>30],'EXT1');
    $json=json_decode($calls[2],true); eqP($json['quantity'],1); eqP($json['isTest'],false); eqP($json['orderNo'],'EXT1');
    eqP($calls[1][5],'X-API-Signature: '.hash_hmac('sha256','POST/openapi/v2/static/orders/create180000000012345678-1234-4123-8123-123456789abc'.$calls[2],'fixture-secret'));
});
$test('F18: default API write gate blocks transport; ambiguous pagination is rejected',function () {
    $called=0; $transport=function () use (&$called) { $called++; return ['status'=>200,'body'=>'{"success":true,"code":"SUCCESS","data":{"current":0,"size":2,"total":2,"records":[{},{}]}}']; };
    $api=new PurchaseApi('https://api-sandbox.ipipd.com','app','secret',false,$transport);
    rejectP(function () use ($api) { $api->create([],'EXT1'); }); eqP($called,0);
    rejectP(function () use ($api) { $api->lookup([],'EXT1',''); }); eqP($called,1);
});
$test('F19: notification queue acknowledgment is dispatched once; ambiguous failure is not retried',function () use ($service,$clock) {
    // Isolate this notification test from undrained events intentionally left by earlier tests.
    Db::name('module_ipipd_outbox')->where('state','pending')->update(['state'=>'fixture_skipped']);
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h); pollsP($service,$clock,$h);
    $notifier=new \server\ipipd\logic\PurchaseNotifier(); $calls=0;
    $sender=function ($event) use (&$calls,$h) { eqP($event['host_id'],(int)$h); $calls++; return true; };
    $notifier->dispatch($sender); $notifier->dispatch($sender); eqP($calls,1);
    eqP(Db::name('module_ipipd_outbox')->where('host_id',$h)->value('state'),'queued');
    list($o,$h)=fixtureP($service); payP($service,$o,$h); $service->step($h); pollsP($service,$clock,$h);
    $sender=function () use (&$calls) { $calls++; throw new RuntimeException('ack lost'); };
    $notifier->dispatch($sender); $notifier->dispatch($sender); eqP($calls,2);
    eqP(Db::name('module_ipipd_outbox')->where('host_id',$h)->value('state'),'uncertain');
});
$test('F20: default runtime and registered hooks are inert before deployment opt-in',function () {
    putenv('IPIPD_FULFILLMENT_ENABLED'); putenv('IPIPD_PURCHASE_WRITES_ENABLED'); putenv('IPIPD_CREDENTIAL_RESET_ENABLED');
    eqP(\server\ipipd\logic\PurchaseRuntime::enabled(),false);
    eqP(\server\ipipd\logic\PurchaseRuntime::resetEnabled(),false);
    $GLOBALS['ipipd_purchase_test_hooks']=[];
    if (!function_exists('add_hook')) { function add_hook($name,$callback) { $GLOBALS['ipipd_purchase_test_hooks'][$name]=$callback; } }
    require dirname(__DIR__,2).'/public/plugins/server/ipipd/hooks.php';
    eqP(count($GLOBALS['ipipd_purchase_test_hooks']),8);
    $before=(int)Db::name('module_ipipd_operation')->count();
    foreach ($GLOBALS['ipipd_purchase_test_hooks'] as $hook) { $hook(['id'=>999999,'host_id'=>999999]); }
    eqP((int)Db::name('module_ipipd_operation')->count(),$before);
});
$test('F21: REAL native processPaidOrder reaches service; replay cannot silently unsuspend a delivered host',function () use ($service,$clock) {
    require_once __DIR__.'/native-purchase-fixtures.php';
    $GLOBALS['ipipd_native_purchase_service']=$service; $GLOBALS['ipipd_native_tasks']=[];
    list($o,$h)=fixtureP($service);
    Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
    $native=new \app\common\model\OrderModel();
    eqP($native->processPaidOrder($o),true); eqP(stateP($h),'ready'); eqP($GLOBALS['ipipd_native_tasks'],[]);
    $service->step($h); pollsP($service,$clock,$h); eqP(stateP($h),'delivered');
    Db::name('host')->where('id',$h)->update(['status'=>'Suspended']);
    $native->processPaidOrder($o);
    eqP(Db::name('host')->where('id',$h)->value('status'),'Pending');
    eqP(Db::name('module_ipipd_operation')->where('host_id',$h)->value('last_code'),'NATIVE_REPLAY_REVIEW');
    eqP($service->customer($h,7)['credentials_available'],false);
    eqP($GLOBALS['ipipd_native_tasks'],['host_unsuspend']); // Captured, not executed. Module unsuspend still returns 400.
});
$test('F22: REAL ThinkPHP BeforeUpdate event prevents native replay reset BEFORE Active/Suspended is lost',function () use ($service,$clock,$manager) {
    $previous=\think\Container::getInstance();
    // Empty fixture app root: constructor only, no initialize(), configuration, provider, routes or site bootstrap.
    $app=new \think\App('D:/ipipd-local-validation-runtime/empty-fixture-app');
    $app->instance('think\\DbManager',$manager);
    $events=new \think\Event($app); $app->instance('event',$events); \think\Model::setEvent($events);
    putenv('IPIPD_FULFILLMENT_ENABLED=1');
    try {
        \server\ipipd\logic\PurchaseStateGuard::register();
        // A later true-returning listener must not override the guard veto.
        $events->listen('model.app\\common\\model\\HostModel.BeforeUpdate',function () { return true; });
        $GLOBALS['ipipd_native_purchase_service']=$service;
        list($o,$h)=fixtureP($service); Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);
        $native=new \app\common\model\OrderModel(); $native->processPaidOrder($o); eqP(stateP($h),'ready');
        $service->step($h); pollsP($service,$clock,$h); eqP(stateP($h),'delivered');
        putenv('IPIPD_FULFILLMENT_ENABLED'); putenv('IPIPD_DELIVERY_READ_ENABLED=1');
        $native->processPaidOrder($o); eqP(Db::name('host')->where('id',$h)->value('status'),'Active');
        Db::name('host')->where('id',$h)->update(['status'=>'Suspended']); $native->processPaidOrder($o);
        eqP(Db::name('host')->where('id',$h)->value('status'),'Suspended');
        eqP((int)Db::name('host')->where('id',$h)->value('due_time'),1802592000);
        rejectP(function () use ($h) { \server\ipipd\logic\PurchaseStateGuard::beforeTask(['type'=>'host_unsuspend','task_data'=>['host_id'=>$h]]); });
        eqP(\server\ipipd\logic\PurchaseStateGuard::beforeTask(['type'=>'host_unsuspend','task_data'=>['host_id'=>999999]]),null);
        // A brand-new host without any module operation is still allowed to become Pending.
        list($o2,$h2)=fixtureP($service); \app\common\model\HostModel::update(['status'=>'Pending'],['id'=>$h2]);
        eqP(Db::name('host')->where('id',$h2)->value('status'),'Pending');
    } finally { putenv('IPIPD_FULFILLMENT_ENABLED'); putenv('IPIPD_DELIVERY_READ_ENABLED'); \think\Model::setEvent(null); \think\Container::setInstance($previous); }
});
$test('F23: configured minimum profit is calculated from frozen upstream cost and malformed policy fails closed',function () {
    try {
        putenv('IPIPD_MIN_PROFIT_PERCENT=25');
        eqP(\server\ipipd\logic\PurchasePricePolicy::minimumNet('8.00'),'10.00');
        eqP(\server\ipipd\logic\PurchasePricePolicy::minimumNet('8.01'),'10.02');
        putenv('IPIPD_MIN_PROFIT_PERCENT=bad');
        rejectP(function () { \server\ipipd\logic\PurchasePricePolicy::minimumNet('8.00'); });
    } finally {
        putenv('IPIPD_MIN_PROFIT_PERCENT');
    }
});
require __DIR__.'/purchase-integration-cases.php';
require __DIR__.'/cart-integration-cases.php';
require __DIR__.'/recovery-cases.php';
require __DIR__.'/identifier-cases.php';
require __DIR__.'/renewal-cases.php';
require __DIR__.'/purchase-field-policy-cases.php';
require __DIR__.'/expiry-cases.php';
require __DIR__.'/pricing-cases.php';
require __DIR__.'/native-sync-cases.php';
require __DIR__.'/credential-reset-cases.php';
echo "PURCHASE RESULT passed=$passed failed=$failed; fake procurement only; no production configuration or secrets loaded.\n";
putenv('IPIPD_TEST_VAULT_KEY');
exit($failed ? 1 : 0);
