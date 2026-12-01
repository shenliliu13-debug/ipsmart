<?php
if (PHP_SAPI!=='cli' || getenv('IPIPD_TEST_STOCK_SYNC_WEB')!=='1') {
    exit("Set IPIPD_TEST_STOCK_SYNC_WEB=1 for this local-only test.\n");
}
ini_set('display_errors','0');
$passed=0;
function stockSyncWebHttp($method,$path,$jwt='')
{
    $curl=curl_init('http://127.0.0.1:18731'.$path);
    $headers=['Accept: application/json'];
    if ($jwt!=='') $headers[]='Authorization: Bearer '.$jwt;
    $options=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROXY=>'',
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,
        CURLOPT_TIMEOUT=>90,
        CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_HTTPHEADER=>$headers,
    ];
    curl_setopt_array($curl,$options);
    try {
        $raw=curl_exec($curl);
        $decoded=json_decode((string)$raw,true);
        return [
            'http'=>curl_getinfo($curl,CURLINFO_HTTP_CODE),
            'json'=>is_array($decoded)?$decoded:null,
        ];
    } finally {
        curl_close($curl);
    }
}
function stockSyncWebCheck($name,$ok)
{
    global $passed;
    if (!$ok) throw new RuntimeException($name);
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
}

try {
    $anonymous=stockSyncWebHttp('GET','/gkctlrjs/v1/ipipd/stock-sync/status');
    stockSyncWebCheck('anonymous status access is denied',in_array($anonymous['json']['status']??0,[401,403],true));

    // Native login requires JSON, so use a separate curl request with a body.
    $curl=curl_init('http://127.0.0.1:18731/gkctlrjs/v1/login');
    curl_setopt_array($curl,[
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>30,CURLOPT_POST=>true,
        CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>json_encode(['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]),
    ]);
    try {
        $raw=curl_exec($curl);
        $login=json_decode((string)$raw,true);
    } finally {
        curl_close($curl);
    }
    $jwt=(string)($login['data']['jwt']??'');
    stockSyncWebCheck('native administrator login',$jwt!=='');

    $before=stockSyncWebHttp('GET','/gkctlrjs/v1/ipipd/stock-sync/status',$jwt);
    $data=$before['json']['data']??[];
    stockSyncWebCheck('authenticated stock status endpoint',($before['json']['status']??0)===200);
    stockSyncWebCheck('stock status shares the initialized task table',($data['initialized']??false)===true);
    stockSyncWebCheck('stock status exposes cron interval',($data['interval_seconds']??0)===900);
    stockSyncWebCheck('stock status generates the native cron command',preg_match('/^php .+\/think cron$/D',(string)($data['command']??''))===1);

    $run=stockSyncWebHttp('POST','/gkctlrjs/v1/ipipd/stock-sync/run',$jwt);
    $runData=$run['json']['data']??[];
    stockSyncWebCheck('administrator can run stock sync',($run['json']['status']??0)===200);
    stockSyncWebCheck('manual sync returns initialized status',($runData['initialized']??false)===true);
    stockSyncWebCheck('stock sync records a completed state',in_array($runData['state']??'',['success','partial','overdue'],true));
    stockSyncWebCheck('stock sync records checked products',isset($runData['scanned_product_count']));

    echo 'STOCK SYNC WEB RESULT passed='.$passed.' failed=0'.PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,'FAIL '.$e->getMessage().PHP_EOL);
    exit(1);
}
