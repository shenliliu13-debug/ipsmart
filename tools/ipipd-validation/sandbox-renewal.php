<?php
// One fixed local Host 19, one 30-day sandbox renewal. Never production or global cron.
if(PHP_SAPI!=='cli'||getenv('IPIPD_SANDBOX_RENEWAL_TEST')!=='1')exit(2);
ini_set('display_errors','0');$stage='bootstrap';$report=['checks'=>[]];
function renewalLiveCheck($label,$ok){global $stage,$report;$stage=$label;if(!$ok)throw new RuntimeException('check failed');$report['checks'][]=$label;}
function renewalLiveHttp($method,$path,$data=[],$jwt=''){
    global $stage;$stage=$method.' '.$path;
    $allowed=['POST'=>'#^/(gkctlrjs/v1/login|console/v1/(login|pay|ipipd/host/19/renewals(/quote)?))$#D','PUT'=>'#^/gkctlrjs/v1/client/4/credit$#D','GET'=>'#^/console/v1/ipipd/host/19/renewals$#D'];
    if(!isset($allowed[$method])||!preg_match($allowed[$method],$path))throw new RuntimeException('scope');
    $headers=['Content-Type: application/json'];if($jwt!=='')$headers[]='Authorization: Bearer '.$jwt;
    $ch=curl_init('http://127.0.0.1:18734'.$path);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>55,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers]);
    if($method!=='GET')curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data));
    try{$body=curl_exec($ch);if($body===false)throw new RuntimeException('HTTP uncertain');return json_decode($body,true);}finally{curl_close($ch);}
}
function renewalLiveLogin(){
    $r=renewalLiveHttp('POST','/console/v1/login',['type'=>'password','account'=>'ipipd-purchase@example.invalid','password'=>openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172'),'remember_password'=>0]);
    renewalLiveCheck('native customer login',($r['status']??0)===200&&!empty($r['data']['jwt']));return $r['data']['jwt'];
}
try{
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';require $site.'/config.php';
    renewalLiveCheck('exact local fixture',DATABASE_HOSTNAME==='127.0.0.1'&&(int)DATABASE_PORT===33571&&DATABASE_NAME==='ipipd_validation_20260908_185256_194914'&&!APP_DEBUG);
    define('IDCSMART_ROOT',$site.'/');define('WEB_ROOT',$site.'/public/');define('UPLOAD_DEFAULT',WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_HOST']='127.0.0.1:18734';$_SERVER['REQUEST_URI']='/';$_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';$app=new \think\App($site.'/');$app->debug(false);$app->initialize();
    $db=\think\facade\Db::class;$server=$db::name('server')->where('id',7)->find();$host=$db::name('host')->where('id',19)->find();$client=$db::name('client')->where('id',4)->find();
    renewalLiveCheck('fixed sandbox host and customer',$server['url']==='https://api-sandbox.ipipd.com'&&$server['module']==='ipipd'&&(int)$host['client_id']===4&&(int)$host['server_id']===7&&(int)$host['product_id']===7&&$host['name']==='SO2026090909530000005'&&$client['email']==='ipipd-purchase@example.invalid');
    renewalLiveCheck('fixture notifications opted out',(int)$client['notice_open']===0&&(int)$client['receive_email']===0&&(int)$client['receive_sms']===0);
    $mode=$argv[1]??'Inspect';$key='20260916-0019-4030-8000-000000000001';
    $row=$db::name('module_ipipd_renewal')->where('client_id',4)->where('request_key',$key)->find();
    renewalLiveCheck('only this durable renewal intent',(int)$db::name('module_ipipd_renewal')->where('host_id',19)->count()===($row?1:0));
    $service=\server\ipipd\logic\RenewalRuntime::service();
    if($mode==='Prepare'){
        $jwt=renewalLiveLogin();
        if(!$row){
            renewalLiveCheck('original expiry and fixed price',$service->quote(19,4,30)['price']==='20.00'&&(int)$host['due_time']===1791510780);
            $r=renewalLiveHttp('POST','/console/v1/ipipd/host/19/renewals',['days'=>30,'request_key'=>$key,'expected_price'=>'20.00'],$jwt);
            renewalLiveCheck('native customer creates renewal bill',($r['status']??0)===200);
            $row=$db::name('module_ipipd_renewal')->where('client_id',4)->where('request_key',$key)->find();
        }
        $bill=$db::name('order')->where('id',$row['order_id'])->find();
        if($bill['status']==='Unpaid'){
            $service->beforePay((int)$bill['id'],'CNY');
            $credit=$db::name('client')->where('id',4)->value('credit');
            if($credit==='0.00'){
                $note='IPIPD sandbox renewal 20260916 Host19 fixture credit only';
                renewalLiveCheck('test funding not previously applied',!$db::name('client_credit')->where('client_id',4)->where('notes',$note)->find());
                $r=renewalLiveHttp('POST','/gkctlrjs/v1/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
                renewalLiveCheck('native admin login',($r['status']??0)===200);
                $fund=renewalLiveHttp('PUT','/gkctlrjs/v1/client/4/credit',['type'=>'recharge','amount'=>'20.00','notes'=>$note],$r['data']['jwt']);
                renewalLiveCheck('native audited fixture credit 20 CNY',($fund['status']??0)===200);
            }
            renewalLiveCheck('exact fixture payment budget',$db::name('client')->where('id',4)->value('credit')==='20.00'&&$bill['amount']==='20.00');
            $r=renewalLiveHttp('POST','/console/v1/pay',['id'=>(int)$bill['id'],'gateway'=>'credit'],$jwt);
            renewalLiveCheck('native credit payment succeeded',($r['status']??0)===200&&($r['code']??'')==='Paid');
        }
        renewalLiveCheck('paid callback queues without early extension',$db::name('module_ipipd_renewal')->where('id',$row['id'])->value('state')==='ready'&&(int)$db::name('host')->where('id',19)->value('due_time')===1791510780);
    }
    $row=$db::name('module_ipipd_renewal')->where('client_id',4)->where('request_key',$key)->find();
    if($row){
        $s=json_decode($row['payload'],true);
        renewalLiveCheck('frozen single renewal contract',$s['host_id']===19&&$s['client_id']===4&&$s['days']===30&&$s['price']==='20.00'&&$s['currency']==='CNY'&&$s['before_expiry']===1791510780&&$s['expected_expiry']===1794102780&&$s['field_policy']===\server\ipipd\lib\RenewalRules::FIELD_POLICY);
        if($mode==='Step'){$stage='one targeted renewal worker step';$service->step((int)$row['id']);}
        if($mode==='Verify'){
            $jwt=renewalLiveLogin();$r=renewalLiveHttp('GET','/console/v1/ipipd/host/19/renewals',[],$jwt);
            renewalLiveCheck('customer sees confirmed renewal',($r['status']??0)===200&&($r['data']['items'][0]['state']??'')==='delivered');
            $r=renewalLiveHttp('POST','/console/v1/pay',['id'=>(int)$row['order_id'],'gateway'=>'credit'],$jwt);renewalLiveCheck('repeat native payment denied',($r['status']??0)===400);
            $service->paid((int)$row['order_id']);$service->step((int)$row['id']);
        }
        $row=$db::name('module_ipipd_renewal')->where('id',$row['id'])->find();
        $report['renewal']=array_intersect_key($row,array_flip(['id','host_id','order_id','external_no','upstream_no','state','attempts','polls','last_code','next_at']));
        $report['local_due_time']=(int)$db::name('host')->where('id',19)->value('due_time');$report['delivery_expiry']=(int)$db::name('module_ipipd_delivery')->where('host_id',19)->value('expires_at');
        $report['native_bill_status']=$db::name('order')->where('id',$row['order_id'])->value('status');$report['client_credit']=$db::name('client')->where('id',4)->value('credit');
        $report['next_wait_seconds']=max(0,(int)$row['next_at']-time());
        renewalLiveCheck('at most one upstream submit',(int)$row['attempts']<=1);
        if($mode==='Verify')renewalLiveCheck('expiry and payment closed loop',$row['state']==='delivered'&&(int)$row['attempts']===1&&$report['native_bill_status']==='Paid'&&$report['client_credit']==='0.00'&&$report['local_due_time']===$s['expected_expiry']&&$report['delivery_expiry']===$s['expected_expiry']&&(int)$db::name('client_credit')->where('order_id',$row['order_id'])->where('type','Applied')->count()===1);
    }elseif($mode!=='Inspect')throw new RuntimeException('missing intent');
    $op=$db::name('module_ipipd_operation')->where('host_id',19)->find();renewalLiveCheck('original purchase stays intact',$op['state']==='delivered'&&(int)$op['attempts']===1&&$op['upstream_no']==='SO2026090909530000005');
    $report['passed']=true;
}catch(Throwable $e){$report['passed']=false;$report['failed_stage']=$stage;$report['exception_class']=get_class($e);}
echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;exit($report['passed']?0:1);
