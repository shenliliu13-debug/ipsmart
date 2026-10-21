<?php
// User-visible acceptance fixture. Deliberately leaves Host #21 mismatched until the user confirms they saw it.
if(PHP_SAPI!=='cli'||getenv('IPIPD_TEST_MANAGER')!=='1')exit(2);
ini_set('display_errors','0');require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('wrong local fixture');
$pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$host=21;$scope=$pdo->query('SELECT h.client_id,h.server_id,h.due_time,d.expires_at,s.url,s.module FROM idcsmart_host h JOIN idcsmart_server s ON s.id=h.server_id JOIN idcsmart_module_ipipd_delivery d ON d.host_id=h.id WHERE h.id='.$host)->fetch(PDO::FETCH_ASSOC);
if(!$scope||(int)$scope['client_id']!==5||(int)$scope['server_id']!==7||$scope['module']!=='ipipd'||$scope['url']!=='https://api-sandbox.ipipd.com')throw new RuntimeException('not the authorized sandbox host');
if((int)$scope['due_time']!==(int)$scope['expires_at'])throw new RuntimeException('host already mismatched; refusing overwrite');
$november=(new DateTimeImmutable('2026-11-21 11:20:26',new DateTimeZone('Asia/Shanghai')))->getTimestamp();
if($pdo->exec('UPDATE idcsmart_host SET due_time='.$november.' WHERE id='.$host.' AND due_time='.(int)$scope['due_time'])!==1)throw new RuntimeException('concurrent change; no fixture applied');
echo json_encode(['host_id'=>$host,'local_due_time'=>$november,'upstream_due_time'=>(int)$scope['expires_at'],'restore_sql'=>'UPDATE idcsmart_host SET due_time='.(int)$scope['due_time'].' WHERE id=21 AND due_time='.$november],JSON_UNESCAPED_UNICODE).PHP_EOL;
