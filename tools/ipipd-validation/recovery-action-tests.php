<?php
require dirname(__DIR__,2).'/public/plugins/server/ipipd/logic/RecoveryAction.php';
require dirname(__DIR__,2).'/public/plugins/server/ipipd/logic/PurchaseRuntime.php';
use server\ipipd\logic\RecoveryAction;
$passed=0;
function checkR($name,$ok) { global $passed; if(!$ok) throw new RuntimeException($name); echo 'PASS '.$name.PHP_EOL; $passed++; }
$calls=[]; $state='delivered';
$service=new class($calls,$state) {
    private $calls,$state;
    public function __construct(&$calls,&$state) { $this->calls=&$calls; $this->state=&$state; }
    public function recoverExisting(...$args) { $this->calls[]=$args; return $this->state; }
};
$factory=function()use($service){return $service;};
$valid=['reason'=>'Checked upstream order','confirm'=>true];
$oldGate=getenv('IPIPD_RECOVERY_ENABLED'); putenv('IPIPD_RECOVERY_ENABLED');
try {
    $closed=false; try { \server\ipipd\logic\PurchaseRuntime::recoveryService(); } catch(DomainException $e) { $closed=true; }
    checkR('independent runtime gate defaults closed before framework or key access',$closed);
} finally { $oldGate===false ? putenv('IPIPD_RECOVERY_ENABLED') : putenv('IPIPD_RECOVERY_ENABLED='.$oldGate); }
foreach ([['admin',2,19,$valid],['zero',1,0,$valid],['array',1,[], $valid],['overflow',1,'9999999999',$valid],
    ['confirm',1,19,['reason'=>'test','confirm'=>'true']],['empty',1,19,['reason'=>' ','confirm'=>true]],
    ['long',1,19,['reason'=>str_repeat('a',501),'confirm'=>true]],['control',1,19,['reason'=>"x\ny",'confirm'=>true]],
    ['identity',1,19,$valid+['upstream_no'=>'OTHER']],['exception',1,19,$valid+['sandboxMissing'=>true]]] as $case) {
    $rejected=false; try { RecoveryAction::execute($case[1],$case[2],$case[3],$factory); } catch(Throwable $e) { $rejected=true; }
    checkR('reject '.$case[0].' before service',$rejected && !$calls);
}
$r=RecoveryAction::execute(1,'19',$valid,$factory);
checkR('trusted actor and strict recovery arguments',$calls===[[19,'admin:1','Checked upstream order',false]]);
checkR('replay result explains no new lookup',strpos($r['message'],'不会重新查询')!==false);
foreach(['manual_review','processing','uncertain','failed_confirmed'] as $state) {
    $r=RecoveryAction::execute(1,19,$valid,$factory);
    checkR('safe non-delivery result '.$state,$r['state']===$state && strpos($r['message'],'已交付')===false);
}
echo 'RECOVERY ACTION RESULT passed='.$passed.' failed=0; no network/database'.PHP_EOL;
