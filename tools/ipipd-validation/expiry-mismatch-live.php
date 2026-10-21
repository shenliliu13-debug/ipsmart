<?php
// Explicitly bounded live-local acceptance: temporarily changes one local due_time, then restores it in finally.
if(PHP_SAPI!=='cli'||getenv('IPIPD_TEST_MANAGER')!=='1')exit(2);
ini_set('display_errors','0');
require 'D:/ipipd-local-validation-runtime/web-test-20260908/config.php';
if(DATABASE_HOSTNAME!=='127.0.0.1'||(int)DATABASE_PORT!==33571||DATABASE_NAME!=='ipipd_validation_20260908_185256_194914')throw new RuntimeException('wrong local fixture');
$pdo=new PDO('mysql:host=127.0.0.1;port=33571;dbname='.DATABASE_NAME.';charset=utf8mb4',DATABASE_USERNAME,DATABASE_PASSWORD,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$hostId=21;
$original=(int)$pdo->query('SELECT due_time FROM idcsmart_host WHERE id='.$hostId)->fetchColumn();
$upstream=(int)$pdo->query('SELECT expires_at FROM idcsmart_module_ipipd_delivery WHERE host_id='.$hostId)->fetchColumn();
if(!$original||!$upstream)throw new RuntimeException('fixture host missing');
$scope=$pdo->query('SELECT h.client_id,h.server_id,s.url,s.module FROM idcsmart_host h JOIN idcsmart_server s ON s.id=h.server_id WHERE h.id=21')->fetch(PDO::FETCH_ASSOC);
if(!$scope||(int)$scope['client_id']!==5||(int)$scope['server_id']!==7||$scope['module']!=='ipipd'||$scope['url']!=='https://api-sandbox.ipipd.com')throw new RuntimeException('not the authorized sandbox host');
$changed=false;
function mmHttp($path,$jwt='',$login=false){
    $ch=curl_init('http://127.0.0.1:18731'.$path);$h=['Accept: application/json'];$o=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>$h];
    if($login){$h[]='Content-Type: application/json';$o[CURLOPT_HTTPHEADER]=$h;$o[CURLOPT_POST]=true;$o[CURLOPT_POSTFIELDS]=json_encode(['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);}
    elseif($jwt)$h[]='Authorization: Bearer '.$jwt;
    $o[CURLOPT_HTTPHEADER]=$h;curl_setopt_array($ch,$o);try{$raw=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);return [$code,json_decode($raw,true)];}finally{curl_close($ch);}
}
try{
    [$code,$login]=mmHttp('/gkctlrjs/v1/login','',true);$jwt=$login['data']['jwt']??'';if($code!==200||$jwt==='')throw new RuntimeException('login');
    [$code,$baseline]=mmHttp('/gkctlrjs/v1/ipipd/expiry/host/'.$hostId,$jwt);
    if($code!==200||($baseline['data']['normal']??false)!==true||($baseline['data']['upstream_expiry']??0)!==$upstream||$original!==$upstream)throw new RuntimeException('baseline already abnormal; no changes made');
    $fakeLocal=(new DateTimeImmutable('2026-11-21 11:20:26',new DateTimeZone('Asia/Shanghai')))->getTimestamp();
    if($pdo->exec('UPDATE idcsmart_host SET due_time='.$fakeLocal.' WHERE id='.$hostId.' AND due_time='.$original)!==1)throw new RuntimeException('local expiry changed concurrently');
    $changed=true;
    [$code,$r]=mmHttp('/gkctlrjs/v1/ipipd/expiry/host/'.$hostId,$jwt);$data=$r['data']??[];
    $codes=array_column($data['reasons']??[],'code');
    $mismatch=$code===200&&in_array('EXPIRY_MISMATCH',$codes,true)&&$data['normal']===false&&$data['upstream_expiry']===$upstream&&$data['local_expiry']===$fakeLocal;
    echo ($mismatch?'PASS ':'FAIL ').'temporary local November versus upstream October: '.json_encode(['host_id'=>$hostId,'local_expiry'=>$fakeLocal,'upstream_expiry'=>$upstream,'reasons'=>$codes],JSON_UNESCAPED_UNICODE).PHP_EOL;
    if(!$mismatch)throw new RuntimeException('mismatch not detected');
}finally{
    if($changed && $pdo->exec('UPDATE idcsmart_host SET due_time='.$original.' WHERE id='.$hostId.' AND due_time='.$fakeLocal)!==1)throw new RuntimeException('restore needs review; concurrent expiry change not overwritten');
}
[$code,$r]=mmHttp('/gkctlrjs/v1/ipipd/expiry/host/'.$hostId,$jwt??'');$data=$r['data']??[];
$restored=$code===200&&$data['normal']===true&&$data['local_expiry']===$original&&$data['upstream_expiry']===$upstream;
echo ($restored?'PASS ':'FAIL ').'restored original local expiry: '.json_encode(['local_expiry'=>$data['local_expiry']??null,'upstream_expiry'=>$data['upstream_expiry']??null,'normal'=>$data['normal']??null],JSON_UNESCAPED_UNICODE).PHP_EOL;
if(!$restored)exit(1);
echo "EXPIRY MISMATCH LIVE RESULT passed=2 failed=0; Host #$hostId restored; no order, payment, upstream write or core change\n";
