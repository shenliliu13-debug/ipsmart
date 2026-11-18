<?php
// CLI-only integration harness: real bundled ORM/models and MySQL, no app bootstrap/config.
// External hooks, cache, configuration and audit services are isolated fixtures.
namespace app\common\model {
    function app($service) {
        if ($service!=='http') { throw new \RuntimeException('Unexpected fixture app service'); }
        return new class { public function getName() { return 'admin'; } };
    }
    function configuration($key) {
        $values=['auto_renew_in_advance_unit'=>'minute','auto_renew_in_advance_num'=>5,'currency_code'=>'CNY'];
        if (is_array($key)) { return array_fill_keys($key,0); }
        return $values[$key] ?? 0;
    }
    function idcsmart_cache($key,$value=null) { return null; }
    function get_admin_id() { return 1; }
    function request() { return (object)['admin_name'=>'isolated-fixture']; }
    function lang($key,$vars=[]) { return $key; }
    function log_description($before,$after,$type) { return ''; }
    function active_log($message,$type,$id) { $GLOBALS['ipipd_fixture_audit'][]=$id; }
    function hook($name,$params=[]) {
        $GLOBALS['ipipd_fixture_hooks'][]=$name;
        if ($name==='after_product_edit' && !empty($GLOBALS['ipipd_fixture_fail_edit'])) {
            if (--$GLOBALS['ipipd_fixture_fail_edit']===0) { throw new \RuntimeException('injected second product hook failure'); }
        }
        return [];
    }
}
namespace {
    if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
    if (getenv('IPIPD_LOCAL_MYSQL_TEST')!=='1') { fwrite(STDERR,"Set IPIPD_LOCAL_MYSQL_TEST=1 for the isolated local fixture only.\n"); exit(2); }
    function configuration($key) { return \app\common\model\configuration($key); }
    require dirname(__DIR__,2).'/vendor/autoload.php';
    define('WEB_ROOT',dirname(__DIR__,2).'/public/');
    spl_autoload_register(function ($class) {
        $prefix='server\\ipipd\\';
        if (strpos($class,$prefix)===0) {
            require WEB_ROOT.'plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        }
    });
    if (!function_exists('parse_name')) {
        function parse_name($name,$type=0) { return $type ? \think\helper\Str::studly($name) : \think\helper\Str::snake($name); }
    }
    use think\facade\Db;
    use server\ipipd\logic\Schema;
    use server\ipipd\logic\ThinkCatalogRepository;
    use server\ipipd\lib\ApiClient;
    use server\ipipd\lib\CatalogService;

    function sameDb($actual,$expected,$message='') {
        if ($actual!==$expected) { throw new \RuntimeException($message.' expected '.json_encode($expected).', got '.json_encode($actual)); }
    }
    function rejectedDb(callable $fn) {
        try { $fn(); } catch (\Throwable $e) { return; }
        throw new \RuntimeException('Expected operation to be rejected');
    }
    function selectDb($preview) {
        return array_map(function ($row) { return ['key'=>$row['key'],'name'=>'Local fixture '.$row['resource']['cityCode'],'sale_price'=>'42.00']; },$preview['rows']);
    }
    $worker=($argv[1] ?? '')==='--worker';
    $dbName=$worker ? ($argv[2] ?? '') : 'ipipd_validation_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
    if (!preg_match('/^ipipd_validation_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}$/D',$dbName)) { throw new \RuntimeException('Invalid isolated fixture database name'); }
    $pdo=new \PDO('mysql:host=127.0.0.1;port=33571;charset=utf8mb4','ipipd_fixture','LocalFixtureOnly-57-NotAnApiKey',[
        \PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $version=$pdo->query('SELECT VERSION()')->fetchColumn();
    if (strpos($version,'5.7.')!==0) { throw new \RuntimeException('Refusing non-MySQL-5.7 fixture'); }
    // Fresh, dedicated namespace only. No existing DB is selected or dropped.
    if (!$worker) { $pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4'); }
    $pdo->exec('USE `'.$dbName.'`');
    $manager=new \think\DbManager();
    $manager->setConfig(['default'=>'fixture','auto_timestamp'=>false,'connections'=>['fixture'=>[
        'type'=>'mysql','hostname'=>'127.0.0.1','hostport'=>33571,'database'=>$dbName,'username'=>'ipipd_fixture',
        'password'=>'LocalFixtureOnly-57-NotAnApiKey','charset'=>'utf8mb4','prefix'=>'fixture_',
        'debug'=>false,'fields_strict'=>true,'break_reconnect'=>false,
    ]]]);
    \think\Container::getInstance()->instance('think\\DbManager',$manager);
    if ($worker) {
        $token=$argv[3] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/D',$token)) { throw new \RuntimeException('Invalid fixture preview token'); }
        $record=Db::name('module_ipipd_preview')->where('token_hash',hash('sha256',$token))->find();
        $payload=json_decode($record['payload'],true);
        $api=new ApiClient('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',function () { throw new \RuntimeException('Import must not request upstream'); });
        $service=new CatalogService($api,new ThinkCatalogRepository(),5,1);
        $result=$service->import($token,2,selectDb($payload));
        echo json_encode($result);
        exit(0);
    }
    // Extract ONLY allowlisted CREATE TABLE statements. Never execute installer seed/DROP/upgrade SQL.
    $sql=file_get_contents(dirname(__DIR__,2).'/public/install/idcsmart.sql');
    $tables=['product','product_group','server','product_notice_group','product_notice_group_product','menu','product_upgrade_product','upstream_product','product_duration_ratio'];
    foreach ($tables as $table) {
        if (!preg_match('/CREATE TABLE `idcsmart_'.preg_quote($table,'/').'` \(.*?\) ENGINE=[^;]+;/s',$sql,$match)) { throw new \RuntimeException('Missing fixture schema '.$table); }
        $ddl=str_replace('`idcsmart_'.$table.'`','`fixture_'.$table.'`',$match[0]);
        $pdo->exec($ddl);
    }
    unset($sql);
    Schema::install();
    Db::name('product_group')->insertAll([['id'=>1,'name'=>'Fixture root','parent_id'=>0,'description'=>''],['id'=>2,'name'=>'Fixture child','parent_id'=>1,'description'=>'']]);
    Db::name('server')->insert(['id'=>5,'name'=>'Local fixture','module'=>'ipipd','status'=>1,'upstream_use'=>0,
        'url'=>'https://api-sandbox.ipipd.com','username'=>'fixture-app','password'=>'not-a-real-key','hash'=>'']);
    Db::name('product_notice_group')->insert(['id'=>1,'name'=>'Fixture notice','type'=>'email','is_default'=>1,'notice_setting'=>'{}']);
    $rows=[['countryCode'=>'USA','cityCode'=>'SFO','businessType'=>'RESIDENTIAL','availableCount'=>20,'active'=>true]];
    $transportCalls=0;
    $api=new ApiClient('https://api-sandbox.ipipd.com','fixture-app','fixture-secret',function () use (&$rows,&$transportCalls) {
        $transportCalls++;
        return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>$rows])];
    },null,null,function ($url,$headers,$body) use (&$rows,&$transportCalls) {
        $transportCalls++;
        $query=json_decode($body,true);$records=[];
        foreach($rows as $row){
            if(($row['businessType'] ?? null)!==($query['businessType'] ?? null))continue;
            if(isset($query['countryCode'])&&($row['countryCode'] ?? null)!==$query['countryCode'])continue;
            if(isset($query['cityCode'])&&($row['cityCode'] ?? null)!==$query['cityCode'])continue;
            $records[]=['id'=>'line-'.$row['cityCode'],'countryCode'=>$row['countryCode'],'cityCode'=>$row['cityCode'],
                'businessTypeCode'=>$row['businessType'],'ispType'=>(int)$query['ispType'],'tag'=>$query['tag'],
                'price'=>35,'currency'=>'CNY','quantity'=>(int)$row['availableCount'],'active'=>true];
        }
        return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>[
            'current'=>(int)$query['current'],'size'=>(int)$query['size'],'total'=>count($records),'records'=>$records,
        ]])];
    });
    $repo=new ThinkCatalogRepository(); $service=new CatalogService($api,$repo,5,1);
    $query=['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE'];
    $passed=0; $failed=0;
    $test=function ($name,callable $fn) use (&$passed,&$failed) {
        try { $fn(); ++$passed; echo 'PASS '.$name."\n"; }
        catch (\Throwable $e) { ++$failed; echo 'FAIL '.$name.': '.$e->getMessage()."\n"; }
    };
    echo 'PHP '.PHP_VERSION.'; MySQL '.$version.'; database '.$dbName."\n";
    echo "Real ThinkCatalogRepository, ORM, ProductModel and native table DDL; mock HTTP/config/hooks/cache/audit.\n";
    $test('D01: module schema is InnoDB, repeat installation preserves data',function () {
        Schema::install();
        $engines=Db::query("SHOW TABLE STATUS WHERE Name LIKE 'fixture_module_ipipd_%'");
        sameDb(count($engines),3);
        foreach ($engines as $table) { sameDb($table['Engine'],'InnoDB'); }
    });
    $preview=null; $result=null;
    $test('D02: preview persists token hash but creates no product',function () use ($service,$query,&$preview) {
        $preview=$service->preview($query);
        sameDb((int)Db::name('product')->count(),0);
        sameDb((int)Db::name('module_ipipd_preview')->count(),1);
        sameDb(Db::name('module_ipipd_preview')->value('token_hash'),hash('sha256',$preview['preview_token']));
        Schema::install();
        sameDb((int)Db::name('module_ipipd_preview')->count(),1,'DDL reinstall preserves preview');
    });
    $test('D02A: sale price below upstream cost is rejected before creating a product',function () use ($service,&$preview) {
        $selection=selectDb($preview); $selection[0]['sale_price']='34.99';
        rejectedDb(function () use ($service,$preview,$selection) { $service->import($preview['preview_token'],2,$selection); });
        sameDb((int)Db::name('product')->count(),0);
        sameDb(Db::name('module_ipipd_preview')->where('token_hash',hash('sha256',$preview['preview_token']))->value('result'),null);
    });
    $test('D03: actual native model creates a published sale-priced stock nonautomatic product and notice link',function () use ($service,&$preview,&$result,$pdo,&$transportCalls) {
        $before=$transportCalls;
        $result=$service->import($preview['preview_token'],2,selectDb($preview));
        sameDb($transportCalls,$before,'import must never request upstream');
        $product=$pdo->query('SELECT * FROM fixture_product')->fetch(\PDO::FETCH_ASSOC);
        foreach (['hidden'=>0,'stock_control'=>1,'qty'=>20,'auto_setup'=>0,'rel_id'=>5,'natural_month_prepaid'=>0,'sync_stock'=>0] as $key=>$value) { sameDb((int)$product[$key],$value,$key); }
        sameDb($product['price'],'42.00'); sameDb($product['cycle'],'30 天');
        sameDb((int)Db::name('module_ipipd_product')->count(),1);
        sameDb(json_decode(Db::name('module_ipipd_product')->value('prices'),true),[30=>'35.00']);
        sameDb((int)Db::name('product_notice_group_product')->count(),1);
    });
    $test('D04: exact repeat import is idempotent; changed intent rejected',function () use ($service,&$preview,&$result) {
        sameDb($service->import($preview['preview_token'],2,selectDb($preview)),$result);
        $selection=selectDb($preview); $selection[0]['name']='Changed import intent';
        rejectedDb(function () use ($service,$preview,$selection) { $service->import($preview['preview_token'],2,$selection); });
        sameDb((int)Db::name('product')->count(),1);
    });
    $test('D14: upstream currency mismatch fails before creating a native product',function () use ($repo,$preview) {
        $before=(int)Db::name('product')->count();
        $item=$preview['rows'][0];$item['product_group_id']=2;$item['server_id']=5;$item['currency']='USD';
        rejectedDb(function()use($repo,$item){$repo->createProduct($item);});
        sameDb((int)Db::name('product')->count(),$before);
    });
    $test('D05: new preview preserves existing manual retail price and name',function () use ($service,$query) {
        Db::name('product')->where('rel_id',5)->update(['name'=>'Operator name','price'=>'87.65']);
        $p=$service->preview($query);
        $r=$service->import($p['preview_token'],2,[['key'=>$p['rows'][0]['key'],'preserve'=>true]]);
        sameDb($r['items'][0]['action'],'preserved');
        sameDb(Db::name('product')->value('name'),'Operator name');
        sameDb(Db::name('product')->value('price'),'87.65');
    });
    $test('D06: failure after second native model edit rolls back BOTH products, notice links, mappings and token',function () use ($service,$query,&$rows,$pdo) {
        $rows=[['countryCode'=>'USA','cityCode'=>'LAX','businessType'=>'RESIDENTIAL','availableCount'=>2],['countryCode'=>'USA','cityCode'=>'NYC','businessType'=>'RESIDENTIAL','availableCount'=>3]];
        $p=$service->preview($query);
        $before=[];
        foreach (['product','product_notice_group_product','module_ipipd_product'] as $t) { $before[$t]=(int)Db::name($t)->count(); }
        $GLOBALS['ipipd_fixture_fail_edit']=2;
        try {
            rejectedDb(function () use ($service,$p) { $service->import($p['preview_token'],2,selectDb($p)); });
            sameDb($GLOBALS['ipipd_fixture_fail_edit'],0,'must reach the SECOND native after-edit hook');
        }
        finally { $GLOBALS['ipipd_fixture_fail_edit']=0; }
        foreach ($before as $t=>$count) { sameDb((int)$pdo->query('SELECT COUNT(*) FROM fixture_'.$t)->fetchColumn(),$count,$t.' outer rollback'); }
        sameDb(Db::name('module_ipipd_preview')->where('token_hash',hash('sha256',$p['preview_token']))->value('result'),null);
        $retry=$service->import($p['preview_token'],2,selectDb($p));
        sameDb(count($retry['items']),2,'same unconsumed token can retry after known rollback');
    });
    $test('D07: disabled upstream server rejects import without creating products',function () use ($service,$query,&$rows) {
        $rows=[['countryCode'=>'USA','cityCode'=>'SEA','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $p=$service->preview($query); $before=(int)Db::name('product')->count();
        Db::name('server')->where('id',5)->update(['status'=>0]);
        try { rejectedDb(function () use ($service,$p) { $service->import($p['preview_token'],2,selectDb($p)); }); }
        finally { Db::name('server')->where('id',5)->update(['status'=>1]); }
        sameDb((int)Db::name('product')->count(),$before);
    });
    $test('D08: FOR UPDATE holds a real row lock against an independent connection',function () use ($repo,$pdo) {
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
        $repo->transaction(function () use ($repo,$pdo) {
            $repo->lockSource(5,hash('sha256',"https://api-sandbox.ipipd.com\nfixture-app"));
            try { $pdo->exec('UPDATE fixture_server SET status=0 WHERE id=5'); }
            catch (\PDOException $e) { sameDb((int)$e->errorInfo[1],1205,'lock wait timeout'); return; }
            throw new \RuntimeException('Competing update unexpectedly bypassed source row lock');
        });
        sameDb((int)Db::name('server')->where('id',5)->value('status'),1);
    });
    function competingImports($dbName,array $tokens) {
        $jobs=[];
        foreach ($tokens as $token) {
            $args=[PHP_BINARY];
            if (php_ini_loaded_file()) { $args[]='-c'; $args[]=php_ini_loaded_file(); }
            $args[]=__FILE__; $args[]='--worker'; $args[]=$dbName; $args[]=$token;
            $cmd=PHP_VERSION_ID>=70400 ? $args : implode(' ',array_map('escapeshellarg',$args));
            $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
            if (!is_resource($proc)) { throw new \RuntimeException('Cannot launch MySQL fixture worker'); }
            fclose($pipes[0]); $jobs[]=[$proc,$pipes];
        }
        $results=[];
        foreach ($jobs as $job) {
            $out=stream_get_contents($job[1][1]); $err=stream_get_contents($job[1][2]);
            fclose($job[1][1]); fclose($job[1][2]); $exitCode=proc_close($job[0]);
            sameDb($exitCode,0,'worker '.$err);
            $r=json_decode($out,true);
            if (!is_array($r) || !isset($r['items'])) { throw new \RuntimeException('Invalid worker output: '.$out); }
            $results[]=$r;
        }
        return $results;
    }
    $test('D09: two PHP processes using SAME token create only one native product',function () use ($service,$query,&$rows,$dbName) {
        $rows=[['countryCode'=>'USA','cityCode'=>'BOS','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $p=$service->preview($query); $before=(int)Db::name('product')->count();
        $results=competingImports($dbName,[$p['preview_token'],$p['preview_token']]);
        sameDb($results[0],$results[1]);
        sameDb((int)Db::name('product')->count(),$before+1);
    });
    $test('D10: two PHP processes using DIFFERENT tokens preserve one resource mapping',function () use ($service,$query,&$rows,$dbName) {
        $rows=[['countryCode'=>'USA','cityCode'=>'DFW','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $p=$service->preview($query); $q=$service->preview($query); $before=(int)Db::name('product')->count();
        $results=competingImports($dbName,[$p['preview_token'],$q['preview_token']]);
        sameDb($results[0]['items'][0]['product_id'],$results[1]['items'][0]['product_id']);
        $actions=[$results[0]['items'][0]['action'],$results[1]['items'][0]['action']]; sort($actions);
        sameDb($actions,['created_published','preserved']);
        sameDb((int)Db::name('product')->count(),$before+1);
    });
    $test('D11: overlong native product name is rejected before creating records',function () use ($service,$query,&$rows) {
        $rows=[['countryCode'=>'USA','cityCode'=>'MIA','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $p=$service->preview($query); $selection=selectDb($p); $selection[0]['name']=str_repeat('A',101);
        $before=(int)Db::name('product')->count();
        rejectedDb(function () use ($service,$p,$selection) { $service->import($p['preview_token'],2,$selection); });
        sameDb((int)Db::name('product')->count(),$before);
        sameDb(Db::name('module_ipipd_preview')->where('token_hash',hash('sha256',$p['preview_token']))->value('result'),null);
    });
    $test('D12: detached native product mapping fails closed instead of duplicating product',function () use ($service,$query,&$rows) {
        $rows=[['countryCode'=>'USA','cityCode'=>'SFO','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $id=Db::name('product')->where('name','Operator name')->value('id');
        Db::name('product')->where('id',$id)->update(['rel_id'=>0]);
        try { rejectedDb(function () use ($service,$query) { $service->preview($query); }); }
        finally { Db::name('product')->where('id',$id)->update(['rel_id'=>5]); }
    });
    $test('D15: deleted native product leaves discovery usable and can be imported again',function () use ($service,$query,&$rows) {
        $rows=[['countryCode'=>'USA','cityCode'=>'DELETED','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $first=$service->preview($query);$row=$first['rows'][0];
        Db::name('module_ipipd_product')->insert([
            'resource_key'=>$row['key'],'server_id'=>5,'product_id'=>9000000,
            'resource'=>json_encode($row['resource']),'prices'=>json_encode([30=>'35.00']),
            'available_count'=>2,'create_time'=>time()
        ]);
        $again=$service->preview($query);
        sameDb($again['rows'][0]['existing_product_id'],null);
        $result=$service->import($again['preview_token'],2,selectDb($again));
        sameDb($result['items'][0]['action'],'created_published');
        sameDb((int)Db::name('module_ipipd_product')->where('resource_key',$row['key'])->value('product_id'),(int)$result['items'][0]['product_id']);
    });
    $test('D16: one legacy route mapping upgrades in place to a priced city group',function () use ($service,$query,&$rows,$repo) {
        $rows=[['countryCode'=>'USA','cityCode'=>'OLDMIGRATE','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $p=$service->preview($query);$row=$p['rows'][0];$variant=$row['variants'][0];
        $item=$row;$item['product_group_id']=2;$item['server_id']=5;$item['currency']='CNY';
        $item['sale_price']='42.00';$item['upstream_price']=$variant['upstream_price'];
        $id=$repo->createProduct($item);
        $nativeBefore=Db::name('product')->where('id',$id)->find();
        Db::name('module_ipipd_product')->insert([
            'resource_key'=>$variant['key'],'server_id'=>5,'product_id'=>$id,
            'resource'=>json_encode(array_merge($row['resource'],[
                'businessType'=>$variant['businessType'],'ispType'=>$variant['ispType'],'tag'=>$variant['tag'],
            ])),
            'prices'=>json_encode([30=>$variant['upstream_price']]),'available_count'=>2,'create_time'=>time(),
        ]);
        $productCount=(int)Db::name('product')->count();
        $again=$service->preview($query);
        sameDb($again['rows'][0]['legacy_migration'],true);
        sameDb((int)$again['rows'][0]['existing_product_id'],(int)$id);
        $result=$service->import($again['preview_token'],2,[['key'=>$again['rows'][0]['key'],'preserve'=>true]]);
        sameDb($result['items'][0]['action'],'migrated_preserved');
        sameDb($result['items'][0]['price'],'42.00');
        sameDb((int)Db::name('product')->count(),$productCount);
        sameDb(Db::name('product')->where('id',$id)->find(),$nativeBefore);
        sameDb(Db::name('module_ipipd_product')->where('resource_key',$variant['key'])->find(),null);
        $mapping=Db::name('module_ipipd_product')->where('resource_key',$again['rows'][0]['key'])->find();
        sameDb((int)$mapping['product_id'],(int)$id);
        $resource=json_decode($mapping['resource'],true);
        sameDb(count($resource['variants']),1);
        sameDb($resource['pricing']['mode'],'fixed');
        sameDb($resource['pricing']['sale_price'],'42.00');
    });
    $test('D17: legacy product priced below the group maximum cost is not migrated',function () use ($service,$query,&$rows,$repo) {
        $rows=[['countryCode'=>'USA','cityCode'=>'OLDLOW','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $p=$service->preview($query);$row=$p['rows'][0];$variant=$row['variants'][0];
        $item=$row;$item['product_group_id']=2;$item['server_id']=5;$item['currency']='CNY';
        $item['sale_price']='42.00';$item['upstream_price']=$variant['upstream_price'];
        $id=$repo->createProduct($item);
        Db::name('product')->where('id',$id)->update(['price'=>'34.99']);
        Db::name('module_ipipd_product')->insert([
            'resource_key'=>$variant['key'],'server_id'=>5,'product_id'=>$id,
            'resource'=>json_encode(array_merge($row['resource'],[
                'businessType'=>$variant['businessType'],'ispType'=>$variant['ispType'],'tag'=>$variant['tag'],
            ])),
            'prices'=>json_encode([30=>$variant['upstream_price']]),'available_count'=>2,'create_time'=>time(),
        ]);
        $again=$service->preview($query);
        rejectedDb(function () use ($service,$again) {
            $service->import($again['preview_token'],2,[['key'=>$again['rows'][0]['key'],'preserve'=>true]]);
        });
        sameDb(Db::name('product')->where('id',$id)->value('price'),'34.99');
        sameDb((int)Db::name('module_ipipd_product')->where('resource_key',$variant['key'])->value('product_id'),(int)$id);
        sameDb(Db::name('module_ipipd_product')->where('resource_key',$again['rows'][0]['key'])->find(),null);
    });
    $test('D18: multiple legacy products in one city are rejected before migration',function () use ($service,$query,&$rows,$repo) {
        $rows=[
            ['countryCode'=>'USA','cityCode'=>'OLDMULTI','businessType'=>'RESIDENTIAL','availableCount'=>2],
            ['countryCode'=>'USA','cityCode'=>'OLDMULTI','businessType'=>'BUSINESS2','availableCount'=>3],
        ];
        $p=$service->preview($query);$row=$p['rows'][0];
        sameDb(count($row['variants']),2);
        $ids=[];
        foreach($row['variants'] as $index=>$variant) {
            $item=$row;$item['name']='Legacy multi '.$index;$item['product_group_id']=2;$item['server_id']=5;$item['currency']='CNY';
            $item['sale_price']='42.00';$item['upstream_price']=$variant['upstream_price'];
            $id=$repo->createProduct($item);$ids[]=$id;
            Db::name('module_ipipd_product')->insert([
                'resource_key'=>$variant['key'],'server_id'=>5,'product_id'=>$id,
                'resource'=>json_encode(array_merge($row['resource'],[
                    'businessType'=>$variant['businessType'],'ispType'=>$variant['ispType'],'tag'=>$variant['tag'],
                ])),
                'prices'=>json_encode([30=>$variant['upstream_price']]),'available_count'=>$variant['available_count'],'create_time'=>time(),
            ]);
        }
        rejectedDb(function () use ($service,$query) { $service->preview($query); });
        foreach($ids as $id)sameDb((int)Db::name('product')->where('id',$id)->count(),1);
        sameDb((int)Db::name('module_ipipd_product')->where('product_id','in',$ids)->count(),2);
    });
    $test('D19: multi-query preview merge retains one legacy product for city-group migration',function () use ($service,$query,&$rows,$repo) {
        $rows=[['countryCode'=>'USA','cityCode'=>'CROSSQUERY','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $first=$service->preview($query);$row=$first['rows'][0];$variant=$row['variants'][0];
        $item=$row;$item['product_group_id']=2;$item['server_id']=5;$item['currency']='CNY';
        $item['sale_price']='42.00';$item['upstream_price']=$variant['upstream_price'];
        $id=$repo->createProduct($item);
        Db::name('module_ipipd_product')->insert([
            'resource_key'=>$variant['key'],'server_id'=>5,'product_id'=>$id,
            'resource'=>json_encode(array_merge($row['resource'],[
                'businessType'=>$variant['businessType'],'ispType'=>$variant['ispType'],'tag'=>$variant['tag'],
            ])),
            'prices'=>json_encode([30=>$variant['upstream_price']]),'available_count'=>2,'create_time'=>time(),
        ]);
        $normal=$service->preview($query);
        $premium=$service->preview(array_merge($query,['tag'=>'Premium']));
        $productCount=(int)Db::name('product')->count();
        $token=$service->mergePreviews([$premium['preview_token'],$normal['preview_token']]);
        $merged=$repo->lockPreview(hash('sha256',$token));
        sameDb((int)$merged['payload']['rows'][0]['existing_product_id'],(int)$id);
        sameDb(count($merged['payload']['rows'][0]['variants']),2);
        $result=$service->import($token,2,[['key'=>$merged['payload']['rows'][0]['key'],'preserve'=>true]]);
        sameDb($result['items'][0]['action'],'migrated_preserved');
        sameDb($result['items'][0]['variant_count'],2);
        sameDb((int)Db::name('product')->count(),$productCount);
        sameDb((int)Db::name('module_ipipd_product')->where('product_id',$id)->count(),1);
    });
    $test('D13: merged multi-query previews are atomic, published and idempotent in real MySQL',function () use ($service,$query,&$rows,$pdo) {
        $rows=[['countryCode'=>'USA','cityCode'=>'TESTA','name'=>'测试城市甲','businessType'=>'RESIDENTIAL','availableCount'=>2]];
        $a=$service->preview($query);
        $rows=[['countryCode'=>'USA','cityCode'=>'TESTB','name'=>'测试城市乙','businessType'=>'RESIDENTIAL','availableCount'=>3]];
        $b=$service->preview($query);$tokens=[$a['preview_token'],$b['preview_token']];
        $token=$service->mergePreviews($tokens);$selected=array_merge(selectDb($a),selectDb($b));
        $selected[0]['name']='美国 → 测试城市甲';$selected[1]['name']='美国 → 测试城市乙';
        $before=[];foreach(['product','product_notice_group_product','module_ipipd_product'] as $t)$before[$t]=(int)Db::name($t)->count();
        $GLOBALS['ipipd_fixture_fail_edit']=2;
        try {rejectedDb(function()use($service,$token,$selected){$service->import($token,2,$selected);});sameDb($GLOBALS['ipipd_fixture_fail_edit'],0);}
        finally {$GLOBALS['ipipd_fixture_fail_edit']=0;}
        foreach($before as $t=>$count)sameDb((int)$pdo->query('SELECT COUNT(*) FROM fixture_'.$t)->fetchColumn(),$count);
        $result=$service->import($token,2,$selected);sameDb(count($result['items']),2);
        sameDb($service->mergePreviews(array_reverse($tokens)),$token);sameDb($service->import($token,2,$selected),$result);
        sameDb((int)Db::name('product')->count(),$before['product']+2);
        foreach($result['items'] as $item){$p=Db::name('product')->where('id',$item['product_id'])->find();sameDb((int)$p['hidden'],0);sameDb(in_array((int)$p['qty'],[2,3],true),true);sameDb((int)$p['auto_setup'],0);sameDb($p['price'],'42.00');}
    });
    echo "MYSQL RESULT passed=$passed failed=$failed; isolated fixture database retained; no site changes or real upstream writes.\n";
    exit($failed ? 1 : 0);
}
