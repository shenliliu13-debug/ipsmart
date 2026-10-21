<?php
// One durable NYC / 30-day sandbox purchase through native HTTP. No global cron or production origin.
if (PHP_SAPI!=='cli' || getenv('IPIPD_CITY_PURCHASE_TEST')!=='1') exit(2);
ini_set('display_errors','0');
$stage='bootstrap'; $report=['checks'=>[]]; $mode=$argv[1]??'Inspect';
$automatic=getenv('IPIPD_CITY_AUTO_TEST')==='1';
function cityCheck($label,$ok) { global $stage,$report; $stage=$label; if(!$ok)throw new RuntimeException('check failed'); $report['checks'][]=$label; }
function cityHttp($method,$path,$data=[],$jwt='',$port=18735) {
    global $stage; $stage=$method.' '.$path;
    $routes=[
        'POST'=>'#^/(gkctlrjs/v1/(login|client|ipipd/server/7/(preview|import))|console/v1/(login|cart|cart/settle|pay|ipipd/host/[1-9][0-9]*/credentials))$#D',
        'PUT'=>'#^/gkctlrjs/v1/client/[1-9][0-9]*/credit$#D',
        'GET'=>'#^/(gkctlrjs/v1/ipipd/(options|server/7/directory)|console/v1/(menu|home/host\?m=[1-9][0-9]*|host/[1-9][0-9]*(/view)?|ipipd/host/[1-9][0-9]*/delivery))$#D'
    ];
    if(!isset($routes[$method])||!preg_match($routes[$method],$path)||!in_array($port,[18731,18735],true))throw new RuntimeException('HTTP scope');
    $headers=['Accept: application/json']; if($jwt!=='')$headers[]='Authorization: Bearer '.$jwt;
    $c=curl_init('http://127.0.0.1:'.$port.$path);
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>55,CURLOPT_CUSTOMREQUEST=>$method];
    if($method!=='GET'){$headers[]='Content-Type: application/json';$opts[CURLOPT_POSTFIELDS]=json_encode($data);}
    $opts[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($c,$opts);
    try{$raw=curl_exec($c);if($raw===false)throw new RuntimeException('HTTP uncertain');$size=curl_getinfo($c,CURLINFO_HEADER_SIZE);return ['http'=>curl_getinfo($c,CURLINFO_HTTP_CODE),'headers'=>substr($raw,0,$size),'json'=>json_decode(substr($raw,$size),true)];}
    finally{curl_close($c);}
}
function cityLogin($email,$port=18735) {
    $r=cityHttp('POST','/console/v1/login',['type'=>'password','account'=>$email,'password'=>openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172'),'remember_password'=>0],'',$port);
    cityCheck('native customer login',($r['json']['status']??0)===200&&!empty($r['json']['data']['jwt']));return $r['json']['data']['jwt'];
}
function cityAdmin() {
    $r=cityHttp('POST','/gkctlrjs/v1/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
    cityCheck('native administrator login',($r['json']['status']??0)===200&&!empty($r['json']['data']['jwt']));return $r['json']['data']['jwt'];
}
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';require $site.'/config.php';
    cityCheck('exact dedicated local database',DATABASE_HOSTNAME==='127.0.0.1'&&(int)DATABASE_PORT===33571&&DATABASE_NAME==='ipipd_validation_20260908_185256_194914'&&!APP_DEBUG);
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1:18735';$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->debug(false);$app->initialize();
    $db=\think\facade\Db::class;
    $server=$db::name('server')->where('id',7)->find();
    cityCheck('only fixed sandbox source',$server&&$server['module']==='ipipd'&&$server['url']==='https://api-sandbox.ipipd.com'&&(int)$server['status']===1);
    $product=$db::name('product')->where('id',8)->find();$mapping=$db::name('module_ipipd_product')->where('product_id',8)->find();
    $resource=json_decode($mapping['resource']??'',true);$prices=json_decode($mapping['prices']??'',true);
    cityCheck('existing NYC product and exact source',$product&&$mapping&&(int)$product['rel_id']===7&&(int)$mapping['server_id']===7&&$product['type']==='server'&&(int)$product['auto_setup']===0&&($resource['cityCode']??'')==='USANYSNYC'&&($resource['ispType']??0)===2&&($resource['tag']??'')==='NONE');
    cityCheck('bounded existing test retail price',isset($prices[30])&&preg_match('/^[0-9]+\.[0-9]{2}$/D',$prices[30])&&(float)$prices[30]>0&&(float)$prices[30]<=100&&configuration('currency_code')==='CNY');
    $menu=null;
    foreach($db::name('menu')->where('type','home')->select()->toArray() as $m) {
        if(\server\ipipd\logic\ClientMenu::eligible($m)&&in_array(8,array_map('intval',json_decode($m['product_id'],true)?:[]),true)){
            cityCheck('unique customer menu',$menu===null);$menu=$m;
        }
    }
    cityCheck('existing explicit customer menu preserved',$menu!==null);
    $email=$automatic?'ipipd-auto-20260921@example.invalid':'ipipd-city-20260918@example.invalid';$client=$db::name('client')->where('email',$email)->find();
    $report['product']=['id'=>8,'name'=>$product['name'],'group_id'=>(int)$product['product_group_id'],'menu_id'=>(int)$menu['id'],'menu_name'=>$menu['name'],'days'=>30,'price'=>$prices[30],'resource'=>$resource];
    $original=$db::name('module_ipipd_operation')->where('host_id',19)->find();
    $protected21=[];
    if($automatic)foreach(['module_ipipd_operation','module_ipipd_snapshot','module_ipipd_delivery','module_ipipd_recovery'] as $table)$protected21[$table]=$db::name($table)->where('host_id',21)->select()->toArray();
    if($mode==='Catalog') {
        $admin=cityAdmin();$r=cityHttp('GET','/gkctlrjs/v1/ipipd/server/7/directory',[],$admin);
        cityCheck('deployed directory no longer loads business types',($r['json']['status']??0)===200&&!array_key_exists('business_types',$r['json']['data']??[]));
        $r=cityHttp('POST','/gkctlrjs/v1/ipipd/server/7/preview',['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE'],$admin);
        cityCheck('one unfiltered USA query returns two stock-backed cities',($r['json']['status']??0)===200&&count($r['json']['data']['rows']??[])===2);
        $data=$r['json']['data'];$chosen=null;
        foreach($data['rows'] as $row){if($row['resource']['cityCode']==='USANYSNYC')$chosen=$row;}
        cityCheck('upstream selected actual business matches existing NYC mapping',$chosen&&(int)$chosen['existing_product_id']===8&&$chosen['resource']===$resource);
        $input=['preview_tokens'=>[$data['preview_token']],'product_group_id'=>(int)$product['product_group_id'],'client_menu_id'=>(int)$menu['id'],'selected'=>[['key'=>$chosen['key'],'preserve'=>true]]];
        $count=$db::name('product')->count();
        for($n=0;$n<2;$n++){
            $r=cityHttp('POST','/gkctlrjs/v1/ipipd/server/7/import',$input,$admin);
            cityCheck('native catalog import/replay preserves product #8',($r['json']['status']??0)===200&&($r['json']['data']['items'][0]['action']??'')==='preserved'&&(int)($r['json']['data']['items'][0]['product_id']??0)===8);
        }
        cityCheck('no duplicate product or edits',$db::name('product')->count()===$count&&$db::name('product')->where('id',8)->find()===$product&&$db::name('module_ipipd_product')->where('product_id',8)->find()===$mapping&&$db::name('menu')->where('id',$menu['id'])->find()===$menu);
    }
    if($mode==='Prepare') {
        // Fresh inventory/account check before any local funding or payment.
        $getTransport=function($url,$headers)use(&$report){
            $reply=\server\ipipd\lib\ApiClient::curlGet($url,$headers);
            $json=json_decode($reply['body'],true);$code=$json['code']??null;
            $report['readonly_http'][]=['path'=>parse_url($url,PHP_URL_PATH),'status'=>$reply['status'],'code'=>is_string($code)&&preg_match('/^[A-Z0-9_]{1,60}$/D',$code)?$code:null];
            return $reply;
        };
        $api=new \server\ipipd\lib\PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),false,null,$getTransport);
        $stage='read-only sandbox account/inventory preflight';
        $api->preflight(['currency'=>'CNY','resource'=>$resource]);cityCheck('sandbox currency and exact returned resource preflight',true);
        $admin=cityAdmin();
        if(!$client){
            $r=cityHttp('POST','/gkctlrjs/v1/client',['username'=>$automatic?'IPIPD Auto 20260921':'IPIPD City 20260918','email'=>$email,'password'=>'LocalClient-Test-2026!','repassword'=>'LocalClient-Test-2026!'],$admin);
            cityCheck('dedicated native test customer created',($r['json']['status']??0)===200);
            $client=$db::name('client')->where('email',$email)->find();
            $db::name('client')->where('id',$client['id'])->update(['notice_open'=>0,'receive_email'=>0,'receive_sms'=>0]);
            $client=$db::name('client')->where('id',$client['id'])->find();
        }
        cityCheck('dedicated test customer notifications off',(int)$client['notice_open']===0&&(int)$client['receive_email']===0&&(int)$client['receive_sms']===0);
        $jwt=cityLogin($email);$hosts=$db::name('host')->where('client_id',$client['id'])->select()->toArray();
        cityCheck('at most one durable acceptance host',count($hosts)<=1);
        if(!$hosts){
            cityCheck('no uncertain earlier settlement',$db::name('order')->where('client_id',$client['id'])->count()===0);
            $cart=$db::name('cart')->where('client_id',$client['id'])->find();
            cityCheck('test customer cart starts empty',!$cart||json_decode($cart['data'],true)===[]);
            try {
                $db::name('product')->where('id',8)->update(['hidden'=>0,'qty'=>1]);
                $r=cityHttp('POST','/console/v1/cart',['product_id'=>8,'qty'=>1,'config_options'=>['days'=>30]],$jwt);
                cityCheck('native cart one NYC instance 30 days',($r['json']['status']??0)===200);
                $r=cityHttp('POST','/console/v1/cart/settle',['positions'=>[0]],$jwt);
                cityCheck('native settlement uses unchanged retail price',($r['json']['status']??0)===200&&($r['json']['data']['amount']??'')===$prices[30]);
            } finally {$db::name('product')->where('id',8)->update(['hidden'=>$product['hidden'],'qty'=>$product['qty']]);}
        }
        $hosts=$db::name('host')->where('client_id',$client['id'])->select()->toArray();
        cityCheck('one durable native host',count($hosts)===1&&(int)$hosts[0]['product_id']===8);$host=$hosts[0];
        $snap=$db::name('module_ipipd_snapshot')->where('host_id',$host['id'])->find();$payload=json_decode($snap['payload']??'',true);
        cityCheck('frozen actual business type from new catalog path',($payload['resource']??[])===$resource&&($payload['days']??0)===30);
        if($automatic)cityCheck('new purchase policy frozen before payment',($payload['field_policy']??null)===\server\ipipd\logic\PurchaseService::FIELD_POLICY);
        $bill=$db::name('order')->where('id',$host['order_id'])->find();
        cityCheck('bounded single native bill',$bill['amount']===$prices[30]);
        if($bill['status']==='Unpaid') {
            $note=$automatic?'IPIPD automatic delivery 20260921 single sandbox order fixture credit':'IPIPD city catalog 20260918 single sandbox order fixture credit';
            $credit=$db::name('client')->where('id',$client['id'])->value('credit');
            if($credit==='0.00') {
                cityCheck('no repeated fixture funding',!$db::name('client_credit')->where('client_id',$client['id'])->where('notes',$note)->find());
                $r=cityHttp('PUT','/gkctlrjs/v1/client/'.$client['id'].'/credit',['type'=>'recharge','amount'=>$prices[30],'notes'=>$note],$admin);
                cityCheck('native audited local fixture credit',($r['json']['status']??0)===200);
            }
            cityCheck('exact local test payment budget',$db::name('client')->where('id',$client['id'])->value('credit')===$prices[30]);
            $r=cityHttp('POST','/console/v1/pay',['id'=>(int)$bill['id'],'gateway'=>'credit'],$jwt);
            cityCheck('native credit payment succeeds',($r['json']['status']??0)===200&&($r['json']['code']??'')==='Paid');
        }
        cityCheck('native payment debited once',$db::name('client')->where('id',$client['id'])->value('credit')==='0.00'&&(int)$db::name('client_credit')->where('order_id',$bill['id'])->where('type','Applied')->count()===1);
    }
    $client=$db::name('client')->where('email',$email)->find();
    if($client){
        $hosts=$db::name('host')->where('client_id',$client['id'])->select()->toArray();
        cityCheck('target has at most one host',count($hosts)<=1);
        $report['client_id']=(int)$client['id'];
        if($hosts){
            $host=$hosts[0];$id=(int)$host['id'];$order=(int)$host['order_id'];
            cityCheck('single target source and product',(int)$host['product_id']===8&&(int)$host['server_id']===7);
            $op=$db::name('module_ipipd_operation')->where('host_id',$id)->find();cityCheck('paid callback persisted operation',(bool)$op);
            $report['order_id']=$order;$report['host_id']=$id;
            $report['operation']=array_intersect_key($op,array_flip(['state','attempts','polls','last_code','upstream_no','external_no','next_at']));
            if(in_array($mode,['Lookup','Recover'],true)) {
                cityCheck('legacy recovery tools forbidden in automatic acceptance',!$automatic);
                cityCheck('fixed new sandbox order recovery scope',$id===21&&$order===22&&(int)$client['id']===5&&$op['upstream_no']==='SO2026092111202601172'&&$op['external_no']==='I2Cbb9f39075e683cf83c2726e9f496c833'&&(int)$op['attempts']===1&&getenv('IPIPD_PURCHASE_WRITES_ENABLED')!=='1');
                $transport=function($url,$headers,$body){
                    if(!in_array($url,['https://api-sandbox.ipipd.com/openapi/v2/static/orders','https://api-sandbox.ipipd.com/openapi/v2/static/instances'],true))throw new RuntimeException('Existing order lookup only');
                    return \server\ipipd\lib\PurchaseApi::curlPost($url,$headers,$body);
                };
                $api=new \server\ipipd\lib\PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),false,$transport);
                $snapshot=json_decode($db::name('module_ipipd_snapshot')->where('host_id',$id)->value('payload'),true);
                $found=$api->lookup($snapshot,$op['external_no'],$op['upstream_no']);
                cityCheck('one matching upstream order and completed single instance',$found&&($found['order']['status']??null)===3&&($found['order']['quantity']??null)===1&&($found['order']['days']??null)===30&&($found['order']['currency']??null)==='CNY'&&is_array($found['instance']));
                $instance=$found['instance'];$embedded=$found['order']['instances'][0]??[];
                $report['upstream_evidence']=['order_no'=>$found['order']['orderNo'],'order_status'=>$found['order']['status'],'quantity'=>$found['order']['quantity'],'days'=>$found['order']['days'],'instance'=>array_intersect_key($instance,array_flip(['proxyId','countryCode','cityCode','ispType','status','ip','port','activatedAt','expiresAt','autoRenew'])),'embedded_isp'=>$embedded['ispType']??null,'instance_autorenew_present'=>array_key_exists('autoRenew',$instance),'embedded_autorenew_present'=>array_key_exists('autoRenew',$embedded)];
                if($mode==='Recover') {
                    cityCheck('only documented missing-auto-renew sandbox hold',$op['state']==='manual_review'&&$op['last_code']==='AUTORENEW_UNVERIFIED'&&!array_key_exists('autoRenew',$instance)&&!array_key_exists('autoRenew',$embedded));
                    $service=new \server\ipipd\logic\PurchaseService(function($source)use($api){if($source!==7)throw new RuntimeException('source');return $api;},new \server\ipipd\lib\CredentialVault(getenv('IPIPD_CREDENTIAL_KEY')));
                    $result=$service->recoverExisting($id,'local-cli:city-acceptance','2026-09-21 user authorized one NYC sandbox purchase and delivery verification; user previously confirmed auto-renew unavailable/default off. Existing sandbox order only; missing autoRenew exception is audited, not production policy.',true);
                    cityCheck('audited sandbox recovery delivered without resubmission',$result==='delivered');
                }
            }
            if($mode==='Step') { $stage='one targeted sandbox worker step';\server\ipipd\logic\PurchaseRuntime::service()->step($id); }
            if($mode==='Verify') {
                cityCheck('verify only terminal submitted order',(int)$op['attempts']===1&&in_array($op['state'],['delivered','manual_review'],true));
                $creditBefore=$db::name('client')->where('id',$client['id'])->value('credit');
                $debitsBefore=$db::name('client_credit')->where('order_id',$order)->where('type','Applied')->select()->toArray();
                $ordersBefore=$db::name('order')->where('client_id',$client['id'])->count();
                $operationsBefore=$db::name('module_ipipd_operation')->where('host_id',$id)->count();
                $jwt=cityLogin($email,18731);
                $r=cityHttp('GET','/console/v1/home/host?m='.$menu['id'],[],$jwt,18731);
                $listed=array_values(array_filter($r['json']['data']['list']??[],function($h)use($id){return (int)$h['id']===$id;}));
                cityCheck('customer sees own host in existing IPIPD menu',($r['json']['status']??0)===200&&count($listed)===1);
                $r=cityHttp('GET','/console/v1/ipipd/host/'.$id.'/delivery',[],$jwt,18731);$d=$r['json']['data']??[];
                $report['customer_delivery']=array_intersect_key($d,array_flip(['state','ip','port','expires_at','credentials_available']));
                $r=cityHttp('POST','/console/v1/pay',['id'=>$order,'gateway'=>'credit'],$jwt);
                cityCheck('repeated payment rejected while payment gates enabled',($r['json']['status']??0)===400&&getenv('IPIPD_SALES_ENABLED')==='1'&&getenv('IPIPD_PURCHASE_WRITES_ENABLED')==='1');
                \server\ipipd\logic\PurchaseRuntime::paid($order);\server\ipipd\logic\PurchaseRuntime::service()->step($id);
                cityCheck('replay keeps one attempt and debit',(int)$db::name('module_ipipd_operation')->where('host_id',$id)->value('attempts')===1&&(int)$db::name('client_credit')->where('order_id',$order)->where('type','Applied')->count()===1);
                cityCheck('replay leaves balance ledger and order counts unchanged',$db::name('client')->where('id',$client['id'])->value('credit')===$creditBefore&&$db::name('client_credit')->where('order_id',$order)->where('type','Applied')->select()->toArray()===$debitsBefore&&$db::name('order')->where('client_id',$client['id'])->count()===$ordersBefore&&$db::name('module_ipipd_operation')->where('host_id',$id)->count()===$operationsBefore);
                $report['payment']=['status'=>$db::name('order')->where('id',$order)->value('status'),'local_credit'=>$creditBefore,'debit_count'=>count($debitsBefore),'repeat_payment_status'=>$r['json']['status']??null];
                $other=cityLogin('ipipd-other@example.invalid',18731);
                $r=cityHttp('POST','/console/v1/ipipd/host/'.$id.'/credentials',[],$other,18731);
                cityCheck('other customer denied credentials',($r['json']['status']??0)===403&&!isset($r['json']['data']['credentials']));
                $report['sandbox_recovery_audits']=(int)$db::name('module_ipipd_recovery')->where('host_id',$id)->count();
                if($automatic){
                    cityCheck('automatic delivery used no manual recovery',$report['sandbox_recovery_audits']===0);
                    $s=json_decode($db::name('module_ipipd_snapshot')->where('host_id',$id)->value('payload'),true);
                    cityCheck('automatic delivery retained frozen field policy',($s['field_policy']??null)===\server\ipipd\logic\PurchaseService::FIELD_POLICY);
                    $report['field_policy']=$s['field_policy'];
                }
                cityCheck('customer delivery completed',($d['state']??'')==='delivered'&&($d['credentials_available']??false)===true);
                $r=cityHttp('POST','/console/v1/ipipd/host/'.$id.'/credentials',[],$jwt,18731);
                cityCheck('owner decrypts credentials with no-store',($r['json']['status']??0)===200&&!empty($r['json']['data']['credentials']['password'])&&!empty($r['json']['data']['credentials']['username'])&&stripos($r['headers'],'no-store')!==false);
                unset($r);
                $delivery=$db::name('module_ipipd_delivery')->where('host_id',$id)->find();$host=$db::name('host')->where('id',$id)->find();
                cityCheck('native Active identifier and expiry consistent',$host['status']==='Active'&&$host['name']===$op['upstream_no']&&(int)$host['due_time']===(int)$delivery['expires_at']&&strpos($delivery['credentials'],'g1.')===0);
                $r=cityHttp('GET','/console/v1/host/'.$id,[],$jwt,18731);
                cityCheck('native customer product detail Active',($r['json']['data']['host']['status']??'')==='Active');
                $r=cityHttp('GET','/console/v1/host/'.$id.'/view',[],$jwt,18731);
                cityCheck('native product view loads IPIPD delivery template',($r['json']['status']??0)===200&&strpos(json_encode($r['json']['data']??[]),'ipipd-delivery')!==false);
                $readApi=new \server\ipipd\lib\PurchaseApi($server['url'],$server['username'],aes_password_decode($server['password']),false);
                $snapshot=json_decode($db::name('module_ipipd_snapshot')->where('host_id',$id)->value('payload'),true);
                $found=$readApi->lookup($snapshot,$op['external_no'],$op['upstream_no']);
                cityCheck('post-replay upstream lookup still uniquely identifies one purchased instance',$found&&$found['order']['orderNo']===$op['upstream_no']&&$found['order']['quantity']===1&&$found['order']['status']===3&&$found['instance']['proxyId']===$delivery['proxy_id']);
                cityCheck('upstream IP port and expiry exactly match delivered local values',$found['instance']['ip']===$delivery['ip']&&(int)$found['instance']['port']===(int)$delivery['port']&&(int)floor((int)$found['instance']['expiresAt']/1000)===(int)$delivery['expires_at']);
                $report['upstream_autorenew_evidence']=['instance_field_present'=>array_key_exists('autoRenew',$found['instance']),'embedded_field_present'=>array_key_exists('autoRenew',$found['order']['instances'][0])];
                $report['verified_delivery']=['ip'=>$delivery['ip'],'port'=>$delivery['port'],'expires_at'=>(int)$delivery['expires_at'],'expires_shanghai'=>date('Y-m-d H:i:s',(int)$delivery['expires_at']),'identifier'=>$host['name']];
            }
            $op=$db::name('module_ipipd_operation')->where('host_id',$id)->find();
            $report['order_id']=$order;$report['host_id']=$id;$report['operation']=array_intersect_key($op,array_flip(['state','attempts','polls','last_code','upstream_no','external_no','next_at']));
            $report['host_status']=$db::name('host')->where('id',$id)->value('status');$report['next_wait_seconds']=max(0,(int)$op['next_at']-time());
            cityCheck('at most one upstream submit',(int)$op['attempts']<=1);
        }
    } elseif(in_array($mode,['Step','Verify'],true))throw new RuntimeException('missing durable target');
    cityCheck('old Host19 procurement unchanged',$db::name('module_ipipd_operation')->where('host_id',19)->find()===$original);
    if($automatic)foreach($protected21 as $table=>$before)cityCheck('protected Host21 '.$table.' unchanged',$db::name($table)->where('host_id',21)->select()->toArray()===$before);
    cityCheck('existing product configuration restored',$db::name('product')->where('id',8)->find()===$product);
    $report['passed']=true;
}catch(Throwable $e){
    $report['passed']=false;$report['failed_stage']=$stage;$report['exception_class']=get_class($e);
    $safe=['IPIPD 连接失败；请检查网络、证书和接口设置','IPIPD HTTP 请求未成功；没有获取有效目录','IPIPD 业务响应未成功；请核对 AppId、AppSecret、时间和请求条件','账户状态或币种不匹配','指定资源暂无可用库存'];
    if(in_array($e->getMessage(),$safe,true))$report['reason']=$e->getMessage();
}
echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;exit($report['passed']?0:1);
