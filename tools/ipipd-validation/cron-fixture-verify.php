<?php
// Read-only final evidence. Never reset state, invoke a worker, or contact an upstream.
if(PHP_SAPI!=='cli'||getenv('IPIPD_CRON_MAIN_AUDIT')!=='1')exit(2);
ini_set('display_errors','0');$checks=[];
function cronCheck($label,$ok){global $checks;if(!$ok)throw new RuntimeException($label);$checks[]=$label;}
try{
    $site='D:/ipipd-local-validation-runtime/web-test-20260908';$clone='D:/ipipd-local-validation-runtime/cron-test-20260916';require $site.'/config.php';
    cronCheck('fixed local source',DATABASE_HOSTNAME==='127.0.0.1'&&(int)DATABASE_PORT===33571&&DATABASE_NAME==='ipipd_validation_20260908_185256_194914');
    $db=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME,DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $f='ipipd_validation_20260916_130000_c0a001';
    $row=$db->query("SELECT * FROM `$f`.idcsmart_module_ipipd_renewal WHERE request_key='20260916-0019-4030-9000-000000000002'")->fetch(PDO::FETCH_ASSOC);
    cronCheck('fixture renewal completed after worker exit',$row&&$row['state']==='delivered'&&(int)$row['attempts']===1&&$row['upstream_no']==='CRON_FAKE_1');
    cronCheck('non-idempotent fake received one submit',(int)$db->query("SELECT SUM(calls) FROM `$f`.ipipd_cron_fake_orders")->fetchColumn()===1);
    $s=json_decode($row['payload'],true);
    cronCheck('clone expiry committed exactly once',(int)$db->query("SELECT due_time FROM `$f`.idcsmart_host WHERE id=19")->fetchColumn()===$s['expected_expiry']&&$s['expected_expiry']-$s['before_expiry']===2592000);
    $log=file_get_contents($clone.'/timer-retry-out.log');
    cronCheck('three independent scheduled invocations verified',substr_count($log,'VERIFIED round=')===3&&strpos($log,'NATIVE_CRON_TIMER_ACCEPTANCE_PASSED')!==false);
    $main=$db->query('SELECT state,attempts,upstream_no FROM idcsmart_module_ipipd_renewal WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    cronCheck('real sandbox renewal and main expiry untouched',$main['state']==='delivered'&&(int)$main['attempts']===1&&$main['upstream_no']==='SO2026091612431200001'&&(int)$db->query('SELECT due_time FROM idcsmart_host WHERE id=19')->fetchColumn()===1794102780);
    cronCheck('no additional main renewal created',(int)$db->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_renewal')->fetchColumn()===1);
    cronCheck('other supplier remains on main',(int)$db->query('SELECT COUNT(*) FROM idcsmart_supplier')->fetchColumn()===1);
    foreach(['cron/cron.php','app/command/Cron.php','app/event/AppInit.php'] as $file)cronCheck('native clone code unchanged '.$file,hash_file('sha256',$site.'/'.$file)===hash_file('sha256',$clone.'/'.$file));
    echo json_encode(['passed'=>true,'checks'=>$checks,'main_due_time'=>1794102780,'fixture_due_time'=>$s['expected_expiry']],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){echo json_encode(['passed'=>false,'checks'=>$checks,'failure'=>$e instanceof RuntimeException?$e->getMessage():get_class($e)],JSON_UNESCAPED_UNICODE).PHP_EOL;exit(1);}
