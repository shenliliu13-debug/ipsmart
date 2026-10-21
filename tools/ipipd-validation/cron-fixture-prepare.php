<?php
if(PHP_SAPI!=='cli'||getenv('IPIPD_CRON_FIXTURE')!=='1')exit(2);
ini_set('display_errors','0');
try{
    require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
    if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('Scope');
    $db=new PDO('mysql:host=127.0.0.1;port=33571;charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $target='ipipd_validation_20260916_130000_c0a001';
    // CREATE without IF NOT EXISTS deliberately refuses to overwrite earlier evidence.
    $db->exec('CREATE DATABASE `'.$target.'` CHARACTER SET utf8mb4');
    $tables=$db->query('SHOW TABLES FROM `'.DATABASE_NAME.'`')->fetchAll(PDO::FETCH_COLUMN);
    foreach($tables as $table){if(!preg_match('/^[a-zA-Z0-9_]+$/D',$table))throw new RuntimeException('Table scope');
        $db->exec("CREATE TABLE `$target`.`$table` LIKE `".DATABASE_NAME."`.`$table`");
        $db->exec("INSERT INTO `$target`.`$table` SELECT * FROM `".DATABASE_NAME."`.`$table`");
    }
    $db->exec('USE `'.$target.'`');
    // Fixture-only settings avoid unrelated native daily/15-minute jobs during this bounded test.
    $update=$db->prepare('UPDATE idcsmart_configuration SET value=? WHERE setting=?');
    foreach(['cron_lock'=>0,'cron_lock_last_time'=>1,'cron_lock_five_minute_last_time'=>1,'cron_lock_day_last_time'=>time(),'cron_lock_fifteen_minute_last_time'=>time(),'cron_due_suspend_swhitch'=>0,'cron_due_terminate_swhitch'=>0,'oss_mail_plugin_admin'=>'','oss_sms_plugin_admin'=>''] as $k=>$v)$update->execute([(string)$v,$k]);
    $db->exec('CREATE TABLE ipipd_cron_fake_orders (external_no VARCHAR(96) PRIMARY KEY, payload TEXT NOT NULL, calls INT NOT NULL DEFAULT 1, created_at INT NOT NULL) ENGINE=InnoDB');
    echo 'Copied '.count($tables).' tables to isolated cron fixture; main database unchanged'.PHP_EOL;
}catch(Throwable $e){echo 'Cron fixture preparation stopped: '.get_class($e).' code='.$e->getCode().' errno='.($e instanceof PDOException?($e->errorInfo[1]??''):'').PHP_EOL;exit(1);}
