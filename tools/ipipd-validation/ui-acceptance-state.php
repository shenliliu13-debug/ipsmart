<?php
// Read-only local evidence for a browser acceptance run. Never prints credentials or tokens.
if (PHP_SAPI!=='cli' || getenv('IPIPD_TEST_MANAGER')!=='1') exit(2);
ini_set('display_errors','0');
try {
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1' || (int)DATABASE_PORT!==33571 || DATABASE_NAME!=='ipipd_validation_20260908_185256_194914') throw new RuntimeException('scope');
    $pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $result=['tables'=>[]];
    foreach(['product','host','menu','server','order','transaction','module_ipipd_product','module_ipipd_operation','module_ipipd_delivery'] as $table) {
        $rows=$pdo->query('SELECT * FROM idcsmart_'.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
        $result['tables'][$table]=['count'=>count($rows),'sha256'=>hash('sha256',json_encode($rows))];
    }
    $result['product']=$pdo->query('SELECT id,name,product_group_id,hidden,auto_setup FROM idcsmart_product WHERE id=7')->fetch(PDO::FETCH_ASSOC);
    $result['host']=$pdo->query('SELECT id,name,client_id,product_id,status FROM idcsmart_host WHERE id=19')->fetch(PDO::FETCH_ASSOC);
    $row=$pdo->query('SELECT result FROM idcsmart_module_ipipd_preview ORDER BY create_time DESC LIMIT 1')->fetchColumn();
    $result['latest_preview_consumed']=$row!==false && $row!==null && $row!=='';
    $result['recovery_audit_count']=(int)$pdo->query('SELECT COUNT(*) FROM idcsmart_module_ipipd_recovery')->fetchColumn();
    $result['recovery_web_log_count']=(int)$pdo->query("SELECT COUNT(*) FROM idcsmart_system_log WHERE description LIKE 'IPIPD 恢复交付%' AND rel_id=19")->fetchColumn();
    echo json_encode($result,JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch(Throwable $e) { echo 'Local read-only evidence failed'.PHP_EOL; exit(1); }
