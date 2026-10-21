<?php
// Dedicated empty MySQL database; no main-site configuration or real API credentials loaded.
if(PHP_SAPI!=='cli'||getenv('IPIPD_SCHEDULER_FIXTURE')!=='1')exit(2);
require dirname(__DIR__,2).'/vendor/autoload.php';
spl_autoload_register(function($c){$p='server\\ipipd\\';if(strpos($c,$p)===0)require dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($c,strlen($p))).'.php';});
require __DIR__.'/scheduler-boundary.php';
use think\facade\Db;
use server\ipipd\logic\PurchaseRuntime;
$action=$argv[1]??'';$name=getenv('IPIPD_SCHEDULER_DB');
if(!preg_match('/^ipipd_validation_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}$/D',$name)||!in_array($action,['Init','Tick','Inspect','Verify'],true))exit(2);
function schedAssert($label,$ok){if(!$ok)throw new RuntimeException($label);}
function schedSeed($table,array $row){
    foreach(Db::query('SHOW COLUMNS FROM fixture_'.$table) as $c)if(!array_key_exists($c['Field'],$row)&&$c['Null']==='NO'&&$c['Default']===null&&strpos($c['Extra'],'auto_increment')===false)$row[$c['Field']]='';
    return Db::name($table)->insertGetId($row);
}
try {
    schedAssert('outbound network disabled',!function_exists('curl_exec')&&!function_exists('fsockopen')&&!ini_get('allow_url_fopen'));
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;charset=utf8mb4','ipipd_fixture','LocalFixtureOnly-57-NotAnApiKey',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    schedAssert('dedicated MySQL57',strpos($pdo->query('SELECT VERSION()')->fetchColumn(),'5.7.')===0);
    if($action==='Init')$pdo->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4');
    $manager=new think\DbManager();$manager->setConfig(['default'=>'fixture','auto_timestamp'=>false,'connections'=>['fixture'=>['type'=>'mysql','hostname'=>'127.0.0.1','hostport'=>33571,'database'=>$name,'username'=>'ipipd_fixture','password'=>'LocalFixtureOnly-57-NotAnApiKey','charset'=>'utf8mb4','prefix'=>'fixture_','debug'=>false,'fields_strict'=>true]]]);
    think\Container::getInstance()->instance('think\\DbManager',$manager);
    if($action==='Init'){
        $sql=file_get_contents(dirname(__DIR__,2).'/public/install/idcsmart.sql');
        foreach(['host','order','order_item','product','server','task','task_wait','client'] as $table){
            schedAssert('native DDL '.$table,preg_match('/CREATE TABLE `idcsmart_'.$table.'` \(.*?\) ENGINE=[^;]+;/s',$sql,$m)===1);
            Db::execute(str_replace('`idcsmart_'.$table.'`','`fixture_'.$table.'`',$m[0]));
        }
        \server\ipipd\logic\Schema::install();\server\ipipd\logic\PurchaseSchema::install();
        Db::execute('CREATE TABLE fixture_scheduler_upstream (external_no VARCHAR(96) PRIMARY KEY,payload TEXT NOT NULL,calls INT NOT NULL) ENGINE=InnoDB');
        Db::execute('CREATE TABLE fixture_scheduler_cases (host_id INT PRIMARY KEY,kind VARCHAR(24) NOT NULL) ENGINE=InnoDB');
        schedSeed('server',['id'=>5,'module'=>'ipipd','status'=>1,'url'=>'https://api-sandbox.ipipd.com','username'=>'scheduler-fixture']);
        Db::name('module_ipipd_source')->insert(['server_id'=>5,'fingerprint'=>hash('sha256',"https://api-sandbox.ipipd.com\nscheduler-fixture"),'create_time'=>time()]);
        schedSeed('product',['id'=>5,'type'=>'server','rel_id'=>5,'auto_setup'=>0,'pay_type'=>'recurring_prepayment']);
        Db::name('module_ipipd_product')->insert(['resource_key'=>str_repeat('b',64),'server_id'=>5,'product_id'=>5,'resource'=>json_encode(['countryCode'=>'USA','cityCode'=>'NYC','businessType'=>'tiktok','ispType'=>2,'tag'=>'NONE']),'prices'=>json_encode([30=>'20.00']),'available_count'=>10,'create_time'=>time()]);
        $service=PurchaseRuntime::service();
        foreach(['normal','crash','lost','conflict','unpaid'] as $kind){
            $o=schedSeed('order',['client_id'=>7,'status'=>'Unpaid','amount'=>'20.00','amount_unpaid'=>'20.00']);
            $h=schedSeed('host',['client_id'=>7,'order_id'=>$o,'product_id'=>5,'server_id'=>5,'status'=>'Unpaid','billing_cycle'=>'recurring_prepayment','billing_cycle_time'=>2592000,'first_payment_amount'=>'20.00']);
            schedSeed('order_item',['order_id'=>$o,'client_id'=>7,'host_id'=>$h,'product_id'=>5,'type'=>'host','rel_id'=>$h,'amount'=>'20.00']);
            $service->capture($h,'CNY');Db::name('scheduler_cases')->insert(['host_id'=>$h,'kind'=>$kind]);
            if($kind!=='unpaid'){Db::name('order')->where('id',$o)->update(['status'=>'Paid','amount_unpaid'=>'0.00']);Db::name('host')->where('id',$h)->update(['status'=>'Pending']);}
            // Deliberately omit every paid callback. Only Runtime::cron may discover/enqueue.
        }
        schedAssert('no task manually enqueued',Db::name('module_ipipd_operation')->count()===0);
    }
    if($action==='Tick')PurchaseRuntime::cron(); // ONLY module scheduler. Never core cron or direct step().
    $rows=Db::name('scheduler_cases')->alias('c')->leftJoin('module_ipipd_operation o','o.host_id=c.host_id')->join('host h','h.id=c.host_id')->field('c.kind,c.host_id,h.status,h.due_time,o.state,o.attempts,o.last_code,o.next_at,o.lease_until')->order('c.host_id')->select()->toArray();
    $calls=(int)Db::name('scheduler_upstream')->sum('calls');
    $done=count(array_filter($rows,function($r){return $r['state']==='delivered';}))===3&&count(array_filter($rows,function($r){return $r['state']==='manual_review';}))===1;
    $checks=[];
    if($action==='Verify'){
        schedAssert('3 automatic deliveries plus one review',$done);$checks[]='normal/crash/lost delivered, conflict held';
        schedAssert('exactly four upstream submissions',$calls===4&&(int)Db::name('scheduler_upstream')->count()===4);$checks[]='all four submits exactly once';
        foreach($rows as $r){
            if($r['kind']==='unpaid'){schedAssert('unpaid never queued',$r['state']===null&&$r['status']==='Unpaid');continue;}
            schedAssert('one attempt',(int)$r['attempts']===1);
            $delivery=Db::name('module_ipipd_delivery')->where('host_id',$r['host_id'])->find();
            if($r['kind']==='conflict')schedAssert('held conflict has no delivery',$r['state']==='manual_review'&&$r['last_code']==='RESPONSE_CONFLICT'&&$r['status']==='Pending'&&!$delivery);
            else schedAssert('complete delivery and exact expiry',$r['state']==='delivered'&&$r['status']==='Active'&&$delivery&&(int)$r['due_time']===(int)$delivery['expires_at']&&strpos($delivery['credentials'],'g1.')===0);
        }
        $checks[]='unpaid blocked, Active/expiry/encrypted delivery correct';
        schedAssert('no manual recovery',Db::name('module_ipipd_recovery')->count()===0);$checks[]='zero manual recoveries';
        $ref=new ReflectionClass(\server\ipipd\controller\admin\OperationsController::class);$result=$ref->newInstanceWithoutConstructor()->index();
        schedAssert('actual admin listing includes review',($result['status']??0)===200&&count(array_filter($result['data']['items'],function($r){return $r['state']==='manual_review'&&$r['last_code']==='RESPONSE_CONFLICT';}))===1);$checks[]='actual operations controller exposes review reason';
    }
    echo json_encode(['action'=>$action,'database'=>$name,'pid'=>getmypid(),'time'=>time(),'submits'=>$calls,'done'=>$done,'cases'=>$rows,'checks'=>$checks],JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){echo json_encode(['failed'=>true,'class'=>get_class($e),'reason'=>$e instanceof RuntimeException?$e->getMessage():'sanitized failure']).PHP_EOL;exit(1);}
