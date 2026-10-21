<?php
// Read-only audit of native scheduler side effects on the existing local site.
if(PHP_SAPI!=='cli'||getenv('IPIPD_CRON_MAIN_AUDIT')!=='1')exit(2);
ini_set('display_errors','0');
try{
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('Scope');
    $db=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME,DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $settings=$db->query("SELECT setting,value FROM idcsmart_configuration WHERE setting LIKE 'cron_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $safe=[];foreach($settings as $k=>$v)if(strpos($k,'swhitch')!==false||strpos($k,'cron_lock')===0)$safe[$k]=$v;
    $count=function($table,$where='1=1')use($db){return (int)$db->query('SELECT COUNT(*) FROM idcsmart_'.$table.' WHERE '.$where)->fetchColumn();};$now=time();
    $result=['cron_settings'=>$safe,'other_suppliers'=>$count('supplier'),'upstream_products'=>$count('upstream_product'),
        'marked_unpaid_due_for_delete'=>$count('order',"status='Unpaid' AND unpaid_timeout>0 AND unpaid_timeout<$now AND is_recycle=0"),
        'recycled_orders_due_for_delete'=>$count('order',"is_recycle=1 AND will_delete_time>0 AND will_delete_time<=$now"),
        'hosts_due_for_auto_unsuspend'=>$count('host',"status='Suspended' AND auto_unsuspend_time>0 AND auto_unsuspend_time<$now"),
        'main_renewals'=>$db->query('SELECT id,host_id,order_id,state,attempts,upstream_no FROM idcsmart_module_ipipd_renewal')->fetchAll(PDO::FETCH_ASSOC)];
    foreach(['suspend','terminate'] as $action){$cutoff=$now-86400*(int)($settings['cron_due_'.$action.'_day']??0);$result['due_for_'.$action.'_if_enabled']=$count('host',"status IN ('Active','Suspended') AND due_time<=$cutoff AND billing_cycle NOT IN ('free','onetime','on_demand') AND is_delete=0 AND change_billing_cycle_id=0 AND is_sub=0");}
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
}catch(Throwable $e){echo 'Native scheduler audit failed: '.get_class($e).PHP_EOL;exit(1);}
