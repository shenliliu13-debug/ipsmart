<?php
if (PHP_SAPI!=='cli' || getenv('IPIPD_TEST_ROUTE_SYNC_WEB')!=='1') {
    exit("Set IPIPD_TEST_ROUTE_SYNC_WEB=1 for this local-only test.\n");
}
ini_set('display_errors','0');
$passed=0;
function routeSyncWebHttp($method,$path,$jwt='',$json=null)
{
    $curl=curl_init('http://127.0.0.1:18731'.$path);
    $headers=['Accept: application/json'];
    if ($jwt!=='') $headers[]='Authorization: Bearer '.$jwt;
    $options=[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROXY=>'',
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,
        CURLOPT_TIMEOUT=>45,
        CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_HTTPHEADER=>$headers,
    ];
    if (is_array($json)) {
        $headers[]='Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER]=$headers;
        $options[CURLOPT_POSTFIELDS]=json_encode($json);
    }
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
function routeSyncWebCheck($name,$ok)
{
    global $passed;
    if (!$ok) throw new RuntimeException($name);
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
}

try {
    $login=routeSyncWebHttp('POST','/gkctlrjs/v1/login','',[
        'name'=>'local_admin',
        'password'=>'LocalOnly-Test-2026!',
        'remember_password'=>0,
    ]);
    $jwt=(string)($login['json']['data']['jwt']??'');
    routeSyncWebCheck('native administrator login',$jwt!=='');

    $version=routeSyncWebHttp('GET','/gkctlrjs/v1/ipipd/version',$jwt);
    routeSyncWebCheck(
        'installed module is v0.3.53',
        ($version['json']['status']??0)===200 && ($version['json']['data']['version']??'')==='0.3.53'
    );

    $status=routeSyncWebHttp('GET','/gkctlrjs/v1/ipipd/route-sync/status',$jwt);
    $data=$status['json']['data']??[];
    routeSyncWebCheck('authenticated route-sync status endpoint',($status['json']['status']??0)===200);
    routeSyncWebCheck('status schema is initialized',($data['initialized']??false)===true);
    routeSyncWebCheck('task interval is exactly seven days',($data['interval_days']??0)===7);
    routeSyncWebCheck('completed task is healthy',($data['state']??'')==='no_change' && ($data['healthy']??false)===true);
    routeSyncWebCheck('real CLI counters are persisted',($data['scanned_product_count']??0)===2 && ($data['request_count']??0)===12);

    $command=(string)($data['command']??'');
    routeSyncWebCheck(
        'command contains the deployed module script',
        strpos($command,'public/plugins/server/ipipd/cli/route_sync.php')!==false &&
        preg_match('/route_sync\.php[\'\"]?\s+run$/D',$command)===1
    );
    routeSyncWebCheck(
        'command starts with php and has no quoted executable',
        strpos($command,'php ')===0 &&
        strpos($command,"'php'")===false &&
        strpos($command,'cd ')===false
    );
    routeSyncWebCheck(
        'command uses the current local deployment path',
        strpos($command,'D:/ipipd-local-validation-runtime/web-test-20260908/public/plugins/server/ipipd/cli/route_sync.php')!==false
    );
    routeSyncWebCheck('command does not depend on cd or a domain URL',strpos($command,'cd ')===false && strpos($command,'http://')===false && strpos($command,'https://')===false);

    echo 'ROUTE SYNC WEB RESULT passed='.$passed.' failed=0'.PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,'FAIL '.$e->getMessage().PHP_EOL);
    exit(1);
}
