<?php
// Opt-in REAL sandbox GET via the installed local site. Local published-product import only.
// Never include this CLI script in public/ or put credentials into the source.
if (PHP_SAPI!=='cli' || getenv('IPIPD_TEST_WEB_SANDBOX')!=='1') { exit(2); }
ini_set('display_errors','0');
$appId=getenv('IPIPD_SANDBOX_APP_ID'); $secret=getenv('IPIPD_SANDBOX_APP_SECRET');
putenv('IPIPD_SANDBOX_APP_ID'); putenv('IPIPD_SANDBOX_APP_SECRET');
$report=['scope'=>'real sandbox GET through local HTTP; published import only; no procurement/payment','checks'=>[]];
$stage='local preflight';
function sandboxCheck($label,$condition) {
    global $report,$stage; $stage=$label;
    if (!$condition) { throw new RuntimeException('Check failed'); }
    $report['checks'][]=['name'=>$label,'passed'=>true];
}
function sandboxLocalHttp($method,$path,$data=[],$jwt='') {
    // Fixed loopback target, strict route/method allowlist. No arbitrary API or procurement route.
    global $stage;
    $stage=$method.' '.$path;
    $allowed=[
        'POST'=>['#^/gkctlrjs/v1/(login|server|ipipd/server/[1-9][0-9]*/(preview|import))$#D'],
        'PUT'=>['#^/gkctlrjs/v1/server/[1-9][0-9]*$#D'],
        'GET'=>['#^/gkctlrjs/v1/(server/[1-9][0-9]*/status|ipipd/(options|server/[1-9][0-9]*/dictionaries))$#D'],
    ];
    $ok=false; foreach ($allowed[$method]??[] as $pattern) { if (preg_match($pattern,$path)) { $ok=true; } }
    if (!$ok) { throw new RuntimeException('Route outside scope'); }
    $ch=curl_init('http://127.0.0.1:18731'.$path);
    $headers=['Accept: application/json']; if ($jwt!=='') { $headers[]='Authorization: Bearer '.$jwt; }
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>55,CURLOPT_CUSTOMREQUEST=>$method];
    if ($method!=='GET') { $headers[]='Content-Type: application/json'; $options[CURLOPT_POSTFIELDS]=json_encode($data); }
    $options[CURLOPT_HTTPHEADER]=$headers; curl_setopt_array($ch,$options);
    try {
        $raw=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE);
        if ($raw===false || $code!==200) { throw new RuntimeException('Local HTTP not successful'); }
        $json=json_decode($raw,true);
        if (!is_array($json) || ($json['status']??0)!==200) { throw new RuntimeException('Application response not successful'); }
        return $json['data']??[];
    } finally { curl_close($ch); }
}
function sandboxCounts($pdo) {
    $counts=[];
    foreach (['order','host','transaction','module_ipipd_snapshot','module_ipipd_operation','module_ipipd_delivery'] as $name) {
        $counts[$name]=(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_'.$name)->fetchColumn();
    }
    return $counts;
}
try {
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';
    require $site.'/config.php';
    sandboxCheck('S01 exact local database and debug disabled',DATABASE_HOSTNAME==='127.0.0.1' && (int)DATABASE_PORT===33571 && DATABASE_NAME==='ipipd_validation_20260908_185256_194914' && DIR_ADMIN==='gkctlrjs' && APP_DEBUG===false);
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $before=sandboxCounts($pdo);
    $data=sandboxLocalHttp('POST','/gkctlrjs/v1/login',['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
    sandboxCheck('S02 actual native administrator login',!empty($data['jwt'])); $jwt=$data['jwt'];
    $options=sandboxLocalHttp('GET','/gkctlrjs/v1/ipipd/options',[],$jwt);
    sandboxCheck('S03 native module options available',isset($options['groups']) && !array_key_exists('sales_enabled',$options));
    $q=$pdo->prepare('SELECT id,url,username,password FROM idcsmart_server WHERE module=? AND name=?');
    $q->execute(['ipipd','IPIPD SANDBOX READONLY VALIDATION']); $existing=$q->fetch(PDO::FETCH_ASSOC);
    if ($existing && ($existing['url']!=='https://api-sandbox.ipipd.com' || ($appId && $existing['username']!==$appId))) { throw new RuntimeException('Existing source identity differs'); }
    if ($appId && $secret) {
        $config=['name'=>'IPIPD SANDBOX READONLY VALIDATION','module'=>'ipipd','url'=>'https://api-sandbox.ipipd.com','username'=>$appId,'password'=>$secret,'status'=>1];
        $data=sandboxLocalHttp($existing?'PUT':'POST','/gkctlrjs/v1/server'.($existing?'/'.$existing['id']:''),$config,$jwt);
        $serverId=$existing?(int)$existing['id']:(int)$data['id']; unset($config);
    } elseif ($existing && !$appId && !$secret) { $serverId=(int)$existing['id']; }
    else { throw new RuntimeException('Temporary credentials missing'); }
    $report['server_id']=$serverId;
    $stored=$pdo->query('SELECT password FROM idcsmart_server WHERE id='.$serverId)->fetchColumn();
    sandboxCheck('S04 dedicated sandbox credentials stored through native encryption',is_string($stored) && $stored!=='' && (!$secret || $stored!==$secret)); unset($stored,$existing);
    $account=sandboxLocalHttp('GET','/gkctlrjs/v1/server/'.$serverId.'/status',[],$jwt);
    sandboxCheck('S05 real account GET succeeds with stored credentials',true);
    // The native ModuleLogic may suppress the account payload; do not infer balance or currency.
    $dictionaries=sandboxLocalHttp('GET','/gkctlrjs/v1/ipipd/server/'.$serverId.'/dictionaries',[],$jwt);
    $codes=array_column($dictionaries['tags']??[],'code');
    sandboxCheck('S06 real tags and business types returned',count($codes)>0 && count($dictionaries['business_types']??[])>0);
    $report['dictionary_counts']=['tags'=>count($codes),'business_types'=>count($dictionaries['business_types'])];
    $tag=in_array('NONE',$codes,true)?'NONE':$codes[0];
    $query=['countryCode'=>'USA','ispType'=>2,'tag'=>$tag]; $report['query']=$query;
    $productCount=(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_product')->fetchColumn();
    $preview=sandboxLocalHttp('POST','/gkctlrjs/v1/ipipd/server/'.$serverId.'/preview',$query,$jwt);
    sandboxCheck('S07 real inventory preview creates no local products',(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_product')->fetchColumn()===$productCount && !empty($preview['preview_token']));
    $rows=$preview['rows']??[]; $report['returned_in_stock_rows']=count($rows);
    if (!$rows) { throw new RuntimeException('No current inventory; no import attempted'); }
    $groupId=(int)($options['groups'][0]['id']??0); sandboxCheck('S08 ordinary second-level group available',$groupId>0);
    $selected=[];
    foreach (array_slice($rows,0,2) as $row) {
        $selected[]=['key'=>$row['key'],'name'=>'IPIPD SANDBOX TEST '.$row['resource']['cityCode'].' '.$row['resource']['businessType']];
    }
    $clientMenu=(int)($options['client_menus'][0]['id']??0);
    if (!$clientMenu) { throw new RuntimeException('Configure an IPIPD-compatible customer menu before sandbox import'); }
    $input=['preview_token'=>$preview['preview_token'],'product_group_id'=>$groupId,'client_menu_id'=>$clientMenu,'selected'=>$selected];
    $import=sandboxLocalHttp('POST','/gkctlrjs/v1/ipipd/server/'.$serverId.'/import',$input,$jwt);
    sandboxCheck('S09 REAL inventory imported via native HTTP product workflow',count($import['items']??[])===count($selected));
    $report['currency_code']=$options['currency_code']; $report['upstream_prices']=array_map(function($row){return ['price'=>$row['upstream_price']??null,'currency'=>$row['currency']??null];},$rows); $report['products']=[];
    foreach ($import['items'] as $item) {
        $id=(int)$item['product_id'];
        $product=$pdo->query('SELECT id,name,hidden,stock_control,qty,auto_setup,rel_id,price,cycle FROM idcsmart_product WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
        sandboxCheck('S10 imported product '.$id.' is published, upstream-stocked, priced and nonautomatic',$product && (int)$product['hidden']===0 && (int)$product['qty']>0 && (int)$product['stock_control']===1 && (int)$product['auto_setup']===0 && (int)$product['rel_id']===$serverId && (float)$product['price']>0 && $product['cycle']==='30 天');
        $mapping=$pdo->query('SELECT resource,prices,available_count FROM idcsmart_module_ipipd_product WHERE product_id='.$id)->fetch(PDO::FETCH_ASSOC);
        $report['products'][]=['id'=>$id,'name'=>$product['name'],'action'=>$item['action'],'price'=>$product['price'],'cycle'=>$product['cycle'],'resource'=>json_decode($mapping['resource'],true),'upstream_inventory_snapshot'=>(int)$mapping['available_count'],'hidden'=>false];
    }
    $again=sandboxLocalHttp('POST','/gkctlrjs/v1/ipipd/server/'.$serverId.'/import',$input,$jwt);
    sandboxCheck('S11 exact repeated import returns same products',$again===$import);
    sandboxCheck('S12 order host transaction procurement and delivery counts unchanged',sandboxCounts($pdo)===$before);
    if ($secret) {
        // Only a match count is exposed, never raw file contents or the search pattern.
        $matches=0;
        foreach (['runtime','sessions'] as $folder) {
            $dir=$site.'/'.$folder; if (!is_dir($dir)) { continue; }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && strpos(file_get_contents($file->getPathname()),$secret)!==false) { $matches++; }
            }
        }
        foreach (glob($site.'/*.log') as $log) { if (strpos(file_get_contents($log),$secret)!==false) { $matches++; } }
        sandboxCheck('S13 no plaintext secret in local runtime sessions or logs',$matches===0);
    }
    $report['passed']=true;
} catch (Throwable $e) {
    $report['passed']=false; $report['failed_stage']=$stage;
    $report['error']='Verification incomplete; raw exceptions and responses suppressed. No procurement request is implemented in this script.';
}
unset($secret,$appId,$jwt,$config,$data,$account,$preview,$input);
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL;
exit($report['passed']?0:1);
