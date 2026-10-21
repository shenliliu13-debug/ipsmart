<?php
// Explicitly requested local installation using the UNMODIFIED official HTTP installer.
if (PHP_SAPI!=='cli' || getenv('IPIPD_INSTALL_LOCAL_SITE')!=='1') { exit(2); }
$site='D:/ipipd-local-validation-runtime/web-test-20260908';
if (str_replace('\\','/',realpath($site))!==$site || file_exists($site.'/config.php')) { throw new RuntimeException('Fresh isolated site required'); }
foreach (['public/install','public/upgrade','public/admin'] as $relative) {
    if (str_replace('\\','/',realpath($site.'/'.$relative))!==$site.'/'.$relative || is_link($site.'/'.$relative)) { throw new RuntimeException('Unsafe installer target'); }
}
$db=new PDO('mysql:host=127.0.0.1;port=33571;charset=utf8mb4','ipipd_fixture','LocalFixtureOnly-57-NotAnApiKey',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if (strpos($db->query('SELECT VERSION()')->fetchColumn(),'5.7.')!==0) { throw new RuntimeException('Wrong database server'); }
$name='ipipd_validation_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
$db->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4');
$db->exec('USE `'.$name.'`');
if ($db->query('SHOW TABLES')->fetchAll()) { throw new RuntimeException('Installer requires an empty new database'); }
$curl=curl_init('http://127.0.0.1:18731/install/install.php');
curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_COOKIEFILE=>'',CURLOPT_TIMEOUT=>120,
    CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP]);
function stepLocal($curl,$number,array $params=[]) {
    curl_setopt($curl,CURLOPT_POSTFIELDS,http_build_query(array_merge(['action'=>'step_'.$number],$params)));
    $raw=curl_exec($curl); $result=json_decode($raw,true);
    if (curl_getinfo($curl,CURLINFO_HTTP_CODE)!==200 || !is_array($result) || ($result['status'] ?? 0)!==200) {
        throw new RuntimeException('Installer step '.$number.' failed: '.(is_array($result) ? ($result['msg'] ?? 'invalid result') : 'non-JSON response'));
    }
    echo 'PASS official installer step '.$number."\n"; return $result;
}
try {
    $environment=stepLocal($curl,1);
    if (($environment['data']['error'] ?? 1)!==0) {
        $failed=array_filter(array_merge($environment['data']['envs'],$environment['data']['modules']),function ($r) { return $r['status']!==1; });
        throw new RuntimeException('Environment check failed: '.implode(',',array_column($failed,'name')));
    }
    stepLocal($curl,2,['hostname'=>'127.0.0.1','username'=>'ipipd_fixture','password'=>'LocalFixtureOnly-57-NotAnApiKey','hostport'=>33571,'dbname'=>$name]);
    // Only dummy local credentials. Empty optional license uses the official installer branch.
    stepLocal($curl,3,['sitename'=>'IPIPD 本地隔离测试','username'=>'local_admin','password'=>'LocalOnly-Test-2026!','email'=>'','license'=>'']);
    stepLocal($curl,4);
    $schema=stepLocal($curl,5);
    if (($schema['data']['done'] ?? 0)!==1 || ($schema['data']['error'] ?? 1)!==0) { throw new RuntimeException('Schema not fully installed'); }
    stepLocal($curl,6);
    $last=stepLocal($curl,7);
    echo 'LOCAL_DATABASE '.$name."\n";
    echo 'LOCAL_ADMIN_URL '.($last['data']['admin_url'] ?? 'unavailable')."\n";
    echo 'TABLE_COUNT '.count($db->query('SHOW TABLES')->fetchAll())."\n";
    echo "No live license, payment, API secret or remote database was used.\n";
} finally { curl_close($curl); }
