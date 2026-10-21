<?php
// Deterministic read-only summary contract tests; no bootstrap, HTTP, DB or orders.
if(PHP_SAPI!=='cli')exit;
spl_autoload_register(function($c){$p='server\\ipipd\\';if(strpos($c,$p)===0)require dirname(__DIR__,2).'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($c,strlen($p))).'.php';});
use server\ipipd\lib\ApiClient;
use server\ipipd\lib\CatalogDirectory;
$passed=0;
function check($name,$ok){global $passed;if(!$ok)throw new RuntimeException($name);$passed++;echo 'PASS '.$name.PHP_EOL;}
function rejected(callable $f){try{$f();}catch(InvalidArgumentException $e){return true;}catch(DomainException $e){return true;}return false;}
$calls=[];
$api=new ApiClient('https://api-sandbox.ipipd.com','test-app','test-secret',function($url,$headers)use(&$calls){$calls[]=$url;return ['status'=>200,'body'=>json_encode(['success'=>true,'code'=>'SUCCESS','data'=>[]])];});
$api->availableLocations(['ispType'=>'2','tag'=>'NONE','countryCode'=>'IGNORED','businessType'=>'IGNORED']);
check('S01 one summary GET with filters, no geography enumeration',count($calls)===1&&$calls[0]==='https://api-sandbox.ipipd.com/openapi/v2/static/lines/locations/available?ispType=2&tag=NONE');
$api->availableLocations(['ispType'=>'','tag'=>'']);
check('S02 all ISP/tags use one summary request',count($calls)===2&&strpos($calls[1],'?')===false);
check('S03 invalid filter rejected before request',rejected(function()use($api){$api->availableLocations(['ispType'=>3]);})&&count($calls)===2);
$dir=['countries'=>[['code'=>'USA','name'=>'美国'],['code'=>'CAN','name'=>'加拿大']], 'cities'=>[
    ['code'=>'NYC','name'=>'旧名称','country_code'=>'USA','country_name'=>'美国'],
    ['code'=>'LAX','name'=>'洛杉矶','country_code'=>'USA','country_name'=>'美国'],
    ['code'=>'TOR','name'=>'多伦多','country_code'=>'CAN','country_name'=>'加拿大']]];
$row=['code'=>'NYC','type'=>'city','name'=>'纽约','availableCount'=>5,'active'=>true,'cidrs'=>[['cidr'=>'192.0.2.0/24']]];
$result=CatalogDirectory::available($dir,[$row,['code'=>'LAX','type'=>'city','availableCount'=>0],['code'=>'TOR','type'=>'city','availableCount'=>10,'active'=>false]]);
check('S04 zero/disabled/directory-only locations excluded',array_column($result['countries'],'code')===['USA']&&array_column($result['cities'],'code')===['NYC']);
check('S05 latest label and explicit tree ancestry used',$result['cities'][0]['name']==='纽约'&&$result['cities'][0]['country_code']==='USA');
check('S06 metadata cannot carry order parameters/CIDRs',!isset($result['cities'][0]['cidrs'])&&!isset($result['cities'][0]['businessType'])&&!isset($result['cities'][0]['availableCount']));
check('S07 unknown ancestry fails closed',rejected(function()use($dir,$row){$row['code']='UNKNOWN';CatalogDirectory::available($dir,[$row]);}));
check('S08 missing inventory never assumed available',rejected(function()use($dir,$row){unset($row['availableCount']);CatalogDirectory::available($dir,[$row]);}));
check('S09 empty summary has no geographic fallback',CatalogDirectory::available($dir,[])===['countries'=>[],'cities'=>[]]);
check('S10 duplicate summary locations deduplicate',count(CatalogDirectory::available($dir,[$row,$row])['cities'])===1);
echo 'SUMMARY RESULT passed='.$passed.' failed=0'.PHP_EOL;
