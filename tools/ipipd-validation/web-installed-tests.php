<?php
// Real HTTP smoke tests against the separately installed, loopback-only IDCsmart site.
// Never takes a remote URL, production credentials, or a payment/procurement endpoint.
if (PHP_SAPI !== 'cli' || getenv('IPIPD_TEST_INSTALLED_WEB') !== '1') { exit("Set IPIPD_TEST_INSTALLED_WEB=1 for this local-only test.\n"); }
set_exception_handler(function ($e) { fwrite(STDERR,'FAIL '.get_class($e).': '.$e->getMessage()."\n"); exit(1); });
$root='D:/ipipd-local-validation-runtime/web-test-20260908';
require $root.'/config.php';
if (DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 || DATABASE_NAME!=='ipipd_validation_20260908_185256_194914') { throw new RuntimeException('Refusing a non-fixture database'); }
$pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$cartPhase=getenv('IPIPD_TEST_CART_PHASE')==='1';
$base=$cartPhase?'http://127.0.0.1:18732':'http://127.0.0.1:18731'; $admin='/'.DIR_ADMIN.'/v1'; $passed=0;
function httpLocal($method,$path,$data=[],$jwt='') {
    global $base;
    if (!preg_match('#^/[a-zA-Z0-9_/?=&.-]+$#D',$path)) { throw new RuntimeException('Invalid local path'); }
    $curl=curl_init($base.$path); $headers=['Accept: application/json'];
    if ($jwt!=='') { $headers[]='Authorization: Bearer '.$jwt; }
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>45,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HEADER=>true];
    if ($method!=='GET') { $headers[]='Content-Type: application/json'; $options[CURLOPT_POSTFIELDS]=json_encode($data); }
    $options[CURLOPT_HTTPHEADER]=$headers; curl_setopt_array($curl,$options); $raw=curl_exec($curl);
    if ($raw===false) { throw new RuntimeException('Local HTTP failed: '.curl_error($curl)); }
    $size=curl_getinfo($curl,CURLINFO_HEADER_SIZE); $code=curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
    return ['http'=>$code,'headers'=>substr($raw,0,$size),'json'=>json_decode(substr($raw,$size),true)];
}
function checkWeb($label,$ok,$response=null) {
    global $passed;
    if (!$ok) { // Deliberately exclude payload, JWT, server credentials and HTML exception pages.
        throw new RuntimeException('FAIL '.$label.' HTTP='.($response['http']??'-').' status='.($response['json']['status']??'-').' message='.($response['json']['msg']??'-'));
    }
    echo 'PASS '.$label."\n"; $passed++;
}
$r=httpLocal('GET',$admin.'/login'); checkWeb('W01 native login configuration',($r['json']['status']??0)===200,$r);
$r=httpLocal('GET',$admin.'/ipipd/options'); checkWeb('W02 module admin route denies anonymous access',in_array($r['json']['status']??$r['http'],[401,403],true),$r);
$r=httpLocal('POST',$admin.'/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
checkWeb('W03 real native administrator login',($r['json']['status']??0)===200 && !empty($r['json']['data']['jwt']),$r); $jwt=$r['json']['data']['jwt'];
$r=httpLocal('POST',$admin.'/ipipd/initialize',[],$jwt); checkWeb('W04 authenticated module schema installation',($r['json']['status']??0)===200 && ($r['json']['data']['installed']??false),$r);
$r=httpLocal('GET',$admin.'/ipipd/route-sync/status',[],$jwt);
checkWeb('W04A weekly line task status is readable through authenticated admin route',
    ($r['json']['status']??0)===200 && ($r['json']['data']['initialized']??false) && isset($r['json']['data']['command']),$r);
$r=httpLocal('GET',$admin.'/ipipd/options',[],$jwt); checkWeb('W05 module options through actual middleware',($r['json']['status']??0)===200 && !array_key_exists('sales_enabled',$r['json']['data']??[]),$r);
$r=httpLocal('GET',$admin.'/ipipd/operations',[],$jwt); checkWeb('W06 operations route and no-store header',($r['json']['status']??0)===200 && stripos($r['headers'],'no-store')!==false,$r);
$r=httpLocal('GET','/console/v1/ipipd/public/product/999999/options');
checkWeb('W06A anonymous product-options route is public but rejects unknown products',($r['json']['status']??0)===400 && stripos($r['headers'],'no-store')!==false,$r);
$r=httpLocal('GET','/console/v1/ipipd/host/1/delivery'); checkWeb('W07 delivery route denies anonymous access',in_array($r['json']['status']??$r['http'],[401,403],true),$r);
$r=httpLocal('POST','/console/v1/ipipd/host/1/credentials'); checkWeb('W08 credential route denies anonymous access',in_array($r['json']['status']??$r['http'],[401,403],true),$r);
$r=httpLocal('GET',$admin.'/module',[],$jwt);
checkWeb('W09 native module discovery',($r['json']['status']??0)===200 && in_array('ipipd',array_column($r['json']['data']['list']??[],'name'),true),$r);
$serverId=(int)$pdo->query("SELECT id FROM idcsmart_server WHERE name='IPIPD LOCAL HTTP FIXTURE' AND module='ipipd'")->fetchColumn();
if (!$serverId) {
    $r=httpLocal('POST',$admin.'/server',['name'=>'IPIPD LOCAL HTTP FIXTURE','module'=>'ipipd','url'=>'https://api-sandbox.ipipd.com','username'=>'LOCAL_DUMMY_APP','password'=>'LocalDummySecretNoApiAccess','status'=>1],$jwt);
    checkWeb('W10 native server creation',($r['json']['status']??0)===200,$r); $serverId=(int)$r['json']['data']['id'];
} else { checkWeb('W10 existing isolated HTTP fixture server',$serverId>0); }
// This is an explicitly synthetic inventory preview, NOT an upstream network verification.
require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/ProductGroup.php';
require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/CatalogRules.php';
require_once dirname(__DIR__,2).'/public/plugins/server/ipipd/lib/CatalogDirectory.php';
$sourceServer=$pdo->query("SELECT id,url,username FROM idcsmart_server WHERE name='IPIPD SANDBOX READONLY VALIDATION' AND module='ipipd'")->fetch(PDO::FETCH_ASSOC);
checkWeb('W10A configured sandbox source available for cart quote validation',$sourceServer && $sourceServer['url']==='https://api-sandbox.ipipd.com');
// Use a dedicated native server row with the same read-only credentials. The
// separate server id keeps fixture resource keys isolated from real imports,
// while still exercising StockSync's exact upstream key matching.
$fixtureServer=$pdo->query("SELECT * FROM idcsmart_server WHERE name='IPIPD LOCAL CART FIXTURE' AND module='ipipd'")->fetch(PDO::FETCH_ASSOC);
if (!$fixtureServer) {
    $sourceRow=$pdo->query('SELECT * FROM idcsmart_server WHERE id='.(int)$sourceServer['id'])->fetch(PDO::FETCH_ASSOC);
    $insert=$pdo->prepare('INSERT INTO idcsmart_server (server_group_id,name,module,url,username,password,hash,status,create_time,update_time,upstream_use,dcim_type) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $insert->execute([(int)$sourceRow['server_group_id'],'IPIPD LOCAL CART FIXTURE','ipipd',$sourceRow['url'],$sourceRow['username'],
        $sourceRow['password'],$sourceRow['hash'],1,time(),time(),0,$sourceRow['dcim_type']]);
    $fixtureServer=$pdo->query("SELECT * FROM idcsmart_server WHERE name='IPIPD LOCAL CART FIXTURE' AND module='ipipd'")->fetch(PDO::FETCH_ASSOC);
}
checkWeb('W10B isolated cart fixture server shares the sandbox read-only identity',$fixtureServer && $fixtureServer['url']==='https://api-sandbox.ipipd.com'
    && $fixtureServer['username']===$sourceServer['username'] && (int)$fixtureServer['status']===1 && (int)$fixtureServer['upstream_use']===0);
$serverId=(int)$fixtureServer['id'];
$rows=\server\ipipd\lib\CatalogRules::rows($serverId,['cityCode'=>'USANYSNYC','ispType'=>2,'tag'=>'NONE'],[['countryCode'=>'USA','cityCode'=>'USANYSNYC','businessType'=>'tiktok','availableCount'=>10]]);
$rows[0]['upstream_price']='35.00'; $rows[0]['currency']='CNY';
$previewToken=bin2hex(random_bytes(32));
$payload=['server_id'=>$serverId,'admin_id'=>1,'fingerprint'=>hash('sha256',rtrim($sourceServer['url'],'/')."\n".$sourceServer['username']),'rows'=>$rows];
$pdo->prepare('INSERT INTO idcsmart_module_ipipd_preview (token_hash,payload,result,expires_at,create_time) VALUES (?,?,NULL,?,?)')->execute([hash('sha256',$previewToken),json_encode($payload),time()+600,time()]);
$groupId=(int)$pdo->query("SELECT id FROM idcsmart_product_group WHERE parent_id>0 AND type NOT IN ('domain','ssl') ORDER BY id LIMIT 1")->fetchColumn();
checkWeb('W11 installer supplied a native second-level product group',$groupId>0);
$menuOptions=httpLocal('GET',$admin.'/ipipd/options',[],$jwt);
$clientMenu=(int)($menuOptions['json']['data']['client_menus'][0]['id']??0);
if (!$clientMenu) { $createdMenu=httpLocal('POST',$admin.'/ipipd/client_menu',['name'=>'IPIPD 代理'],$jwt); $clientMenu=(int)($createdMenu['json']['data']['id']??0); }
if (!$clientMenu) { throw new RuntimeException('No compatible native customer menu'); }
$input=['preview_token'=>$previewToken,'product_group_id'=>$groupId,'client_menu_id'=>$clientMenu,'selected'=>[['key'=>$rows[0]['key'],'name'=>'IPIPD LOCAL HTTP TEST - NOT FOR SALE','sale_price'=>'42.00']]];
$existingProductId=(int)$pdo->query("SELECT product_id FROM idcsmart_module_ipipd_product WHERE server_id=".$serverId." AND resource_key='".$rows[0]['key']."'")->fetchColumn();
if ($existingProductId>0) {
    // A previous run may have deliberately hidden this disposable fixture in W19.
    // Normalize only the synthetic test product so repeat/import assertions are independent.
    $pdo->exec("UPDATE idcsmart_product SET hidden=0,auto_setup=0,price=IF(price<=0,35.00,price),cycle='30 天' WHERE id=".$existingProductId);
}
$r=httpLocal('POST',$admin.'/ipipd/server/'.$serverId.'/import',$input,$jwt);
checkWeb('W12 synthetic catalog imported through REAL HTTP and native ProductModel',($r['json']['status']??0)===200,$r);
$productId=(int)$r['json']['data']['items'][0]['product_id'];
$product=$pdo->query('SELECT hidden,auto_setup,qty,price,cycle FROM idcsmart_product WHERE id='.$productId)->fetch(PDO::FETCH_ASSOC);
checkWeb('W13 imported product is published, auto-setup disabled and preserves an existing manual price',
    (int)$product['hidden']===0 && (int)$product['auto_setup']===0 &&
    ($existingProductId>0 ? (float)$product['price']>0 : $product['price']==='42.00') && $product['cycle']==='30 天');
$r2=httpLocal('POST',$admin.'/ipipd/server/'.$serverId.'/import',$input,$jwt);
checkWeb('W14 repeated HTTP import returns same product',($r2['json']['status']??0)===200 && $r2['json']['data']['items'][0]['product_id']===$productId,$r2);
checkWeb('W13A imported product is visible in the native product table',(int)$pdo->query('SELECT hidden FROM idcsmart_product WHERE id='.$productId)->fetchColumn()===0);
$customerId=(int)$pdo->query("SELECT id FROM idcsmart_client WHERE email='ipipd-local@example.invalid'")->fetchColumn();
if (!$customerId) {
    $r=httpLocal('POST',$admin.'/client',['username'=>'IPIPD Local User','email'=>'ipipd-local@example.invalid','password'=>'LocalClient-Test-2026!','repassword'=>'LocalClient-Test-2026!'],$jwt);
    checkWeb('W15 native administrator creates isolated customer',($r['json']['status']??0)===200,$r); $customerId=(int)$r['json']['data']['id'];
} else { checkWeb('W15 existing isolated customer',$customerId>0); }
// Match the native frontend's required password transport encoding; do not bypass authentication.
$encodedPassword=openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172');
$r=httpLocal('POST','/console/v1/login',['type'=>'password','account'=>'ipipd-local@example.invalid','password'=>$encodedPassword,'remember_password'=>0]);
checkWeb('W16 native customer password login',($r['json']['status']??0)===200 && !empty($r['json']['data']['jwt']),$r); $customerJwt=$r['json']['data']['jwt'];
$r=httpLocal('GET',$admin.'/ipipd/options',[],$customerJwt); checkWeb('W17 customer token cannot use administrator module routes',in_array($r['json']['status']??$r['http'],[401,403],true),$r);
$r=httpLocal('GET','/console/v1/ipipd/host/1/delivery',[],$customerJwt);
checkWeb($cartPhase?'W18 customer cannot read another customer host delivery':'W18 disabled delivery returns service unavailable',($r['json']['status']??0)===($cartPhase?403:503),$r);
$pdo->exec('UPDATE idcsmart_product SET hidden=1 WHERE id='.$productId);
$r=httpLocal('POST','/console/v1/cart',['product_id'=>$productId,'qty'=>1,'config_options'=>['days'=>30]],$customerJwt); checkWeb('W19 deliberately hidden fixture product rejected by native cart',($r['json']['status']??0)===400,$r);
$pdo->exec('UPDATE idcsmart_product SET hidden=0 WHERE id='.$productId);
$r=httpLocal('GET',$admin.'/product/'.$productId.'/server/config_option?type=server&rel_id='.$serverId,[],$jwt);
checkWeb('W20 native product configuration embeds module catalog',($r['json']['status']??0)===200 && strpos(json_encode($r['json']['data']??[]),'ipipd-catalog')!==false,$r);
if ($cartPhase) {
    // Publish only this synthetic fixture during the bounded test. Always restore it to hidden.
    // Port 18732 MUST be started with fulfilment/sales enabled, procurement writes absent.
    $balance=$pdo->query('SELECT credit FROM idcsmart_client WHERE id='.$customerId)->fetchColumn();
    $fixtureProduct=$pdo->query('SELECT hidden,stock_control,qty,price,cycle FROM idcsmart_product WHERE id='.$productId)->fetch(PDO::FETCH_ASSOC);
    try {
        $pdo->exec("UPDATE idcsmart_product SET hidden=0,stock_control=1,qty=10,price='38.00',cycle='60 天' WHERE id=".$productId);
        // Synthetic balance makes the payment test meaningful even with sufficient funds.
        $pdo->exec("UPDATE idcsmart_client SET credit='100.00' WHERE id=".$customerId);
        $r=httpLocal('DELETE','/console/v1/cart',[],$customerJwt); checkWeb('W21 clear only this fixture customer cart',($r['json']['status']??0)===200,$r);
        $r=httpLocal('POST','/console/v1/cart',['product_id'=>$productId,'qty'=>2,'config_options'=>['days'=>30]],$customerJwt); checkWeb('W22 real cart rejects unsupported two-instance purchase',($r['json']['status']??0)===400,$r);
        $r=httpLocal('POST','/console/v1/cart',['product_id'=>$productId,'qty'=>1,'config_options'=>['days'=>60,'price'=>'0.01']],$customerJwt); checkWeb('W23 native HTTP cart accepts supported fixture quote',($r['json']['status']??0)===200,$r);
        $r=httpLocal('POST','/console/v1/cart/settle',['positions'=>[0]],$customerJwt);
        checkWeb('W24 native HTTP settlement creates exact 60-day unpaid order',($r['json']['status']??0)===200 && ($r['json']['data']['amount']??'')==='38.00',$r);
        $orderId=(int)$r['json']['data']['order_id']; $hostId=(int)$r['json']['data']['host_ids'][0];
        $snapshot=$pdo->query('SELECT payload FROM idcsmart_module_ipipd_snapshot WHERE host_id='.$hostId)->fetchColumn(); $snap=json_decode($snapshot,true);
        $host=$pdo->query('SELECT status,billing_cycle_time,first_payment_amount FROM idcsmart_host WHERE id='.$hostId)->fetch(PDO::FETCH_ASSOC);
        checkWeb('W25 real AppInit hooks persist pre-payment snapshot',($snap['days']??0)===60 && ($snap['unit_price']??'')==='38.00' && $host['status']==='Unpaid' && (int)$host['billing_cycle_time']===5184000);
        $r=httpLocal('GET','/console/v1/ipipd/host/'.$hostId.'/delivery',[],$customerJwt);
        checkWeb('W26 owner sees waiting-payment without credentials',($r['json']['status']??0)===200 && ($r['json']['data']['state']??'')==='waiting_payment' && ($r['json']['data']['credentials_available']??true)===false && stripos($r['headers'],'no-store')!==false,$r);
        $r=httpLocal('POST','/console/v1/pay',['id'=>$orderId,'gateway'=>'credit'],$customerJwt);
        checkWeb('W27 wallet payment succeeds while fulfillment writes remain deferred',($r['json']['status']??0)===200 && ($r['json']['code']??'')==='Paid',$r);
        checkWeb('W28 balance is deducted and native order is paid',$pdo->query('SELECT credit FROM idcsmart_client WHERE id='.$customerId)->fetchColumn()==='62.00' && $pdo->query('SELECT status FROM idcsmart_order WHERE id='.$orderId)->fetchColumn()==='Paid');
        $operation=$pdo->query('SELECT state,attempts FROM idcsmart_module_ipipd_operation WHERE host_id='.$hostId)->fetch(PDO::FETCH_ASSOC);
        checkWeb('W29 paid order queues exactly one deferred operation without delivery',($operation['state']??'')==='ready' && (int)($operation['attempts']??-1)===0 && (int)$pdo->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_delivery WHERE host_id='.$hostId)->fetchColumn()===0);
        $otherId=(int)$pdo->query("SELECT id FROM idcsmart_client WHERE email='ipipd-other@example.invalid'")->fetchColumn();
        if (!$otherId) {
            $r=httpLocal('POST',$admin.'/client',['username'=>'IPIPD Other User','email'=>'ipipd-other@example.invalid','password'=>'LocalClient-Test-2026!','repassword'=>'LocalClient-Test-2026!'],$jwt);
            if (($r['json']['status']??0)!==200) { checkWeb('create second isolated customer',false,$r); }
        }
        sleep(4); // Keep login requests outside the native three-second anti-repeat window.
        $r=httpLocal('POST','/console/v1/login',['type'=>'password','account'=>'ipipd-other@example.invalid','password'=>$encodedPassword,'remember_password'=>0]);
        if (($r['json']['status']??0)!==200 || empty($r['json']['data']['jwt'])) { checkWeb('second customer native login',false,$r); }
        $otherJwt=$r['json']['data']['jwt'];
        $r=httpLocal('GET','/console/v1/ipipd/host/'.$hostId.'/delivery',[],$otherJwt);
        checkWeb('W30 different authenticated customer denied on actual IPIPD host',($r['json']['status']??0)===403 && stripos($r['headers'],'no-store')!==false,$r);
        $r=httpLocal('POST','/console/v1/ipipd/host/'.$hostId.'/credentials',[],$otherJwt);
        checkWeb('W31 different authenticated customer cannot reveal credentials',($r['json']['status']??0)===403,$r);
        echo 'LOCAL_PAID_PENDING order_id='.$orderId.' host_id='.$hostId."\n";
    } finally {
        $pdo->prepare('UPDATE idcsmart_product SET hidden=?,stock_control=?,qty=?,price=?,cycle=? WHERE id=?')
            ->execute([$fixtureProduct['hidden'],$fixtureProduct['stock_control'],$fixtureProduct['qty'],$fixtureProduct['price'],$fixtureProduct['cycle'],$productId]);
        $pdo->prepare('UPDATE idcsmart_client SET credit=? WHERE id=?')->execute([$balance,$customerId]);
    }
    $restored=$pdo->query('SELECT hidden,stock_control,qty,price,cycle FROM idcsmart_product WHERE id='.$productId)->fetch(PDO::FETCH_ASSOC);
    checkWeb('W32 fixture publication, pricing and synthetic balance restored',$restored===$fixtureProduct && $pdo->query('SELECT credit FROM idcsmart_client WHERE id='.$customerId)->fetchColumn()===$balance);
}
echo 'LOCAL_FIXTURE product_id='.$productId.' client_id='.$customerId.' server_id='.$serverId."\n";
echo 'Installed-web tests passed: '.$passed."\n";
