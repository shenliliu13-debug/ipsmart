<?php
if (PHP_SAPI!=='cli' || getenv('IPIPD_TEST_MANUAL_UPDATE')!=='1') { exit(2); }
ini_set('display_errors','0');
$site='D:/ipipd-local-validation-runtime/web-test-20260908';
$passed=0; $stage='bootstrap';
function manualCheck($name,$ok){global $stage,$passed;$stage=$name;if(!$ok)throw new RuntimeException('check');$passed++;echo 'PASS '.$name.PHP_EOL;}
function manualHttp($method,$path,$jwt='',$multipart=null,$json=null){
    $curl=curl_init('http://127.0.0.1:18731'.$path);
    $headers=['Accept: application/json'];
    if($jwt!=='')$headers[]='Authorization: Bearer '.$jwt;
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_TIMEOUT=>60,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers];
    if($multipart!==null){$options[CURLOPT_POSTFIELDS]=$multipart;}
    elseif($json!==null){$headers[]='Content-Type: application/json';$options[CURLOPT_HTTPHEADER]=$headers;$options[CURLOPT_POSTFIELDS]=json_encode($json);}
    curl_setopt_array($curl,$options);
    try{$raw=curl_exec($curl);$decoded=json_decode($raw,true);return ['http'=>curl_getinfo($curl,CURLINFO_HTTP_CODE),'json'=>is_array($decoded)?$decoded:null,'text'=>(string)$raw];}
    finally{curl_close($curl);}
}
function addTreeToZip($zip,$root,$relative){
    $base=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
    foreach($it as $item){
        if($item->isLink()||!$item->isFile())continue;
        $path=$item->getPathname();
        $local='public/'.str_replace(DIRECTORY_SEPARATOR,'/',substr($path,strlen($root.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR)));
        if(!$zip->addFile($path,$local))throw new RuntimeException('zip add failed');
    }
}
$providedPackage=getenv('IPIPD_TEST_PACKAGE_PATH');
$useProvidedPackage=$providedPackage && is_file($providedPackage);
$zipPath=$useProvidedPackage
    ? realpath($providedPackage)
    : sys_get_temp_dir().DIRECTORY_SEPARATOR.'ipipd-manual-web-'.bin2hex(random_bytes(5)).'.zip';
$temporaryPackage=!$useProvidedPackage;
try{
    $login=manualHttp('POST','/gkctlrjs/v1/login','',null,['name'=>'local_admin','password'=>'LocalOnly-Test-2026!','remember_password'=>0]);
    $jwt=(string)($login['json']['data']['jwt']??'');
    manualCheck('native administrator login',$jwt!=='');
    $versionResult=manualHttp('GET','/gkctlrjs/v1/ipipd/version',$jwt);
    $version=(string)($versionResult['json']['data']['version']??'');
    $expectedVersion=(string)(getenv('IPIPD_TEST_EXPECTED_VERSION') ?: $version);
    manualCheck('installed manager version is readable',preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D',$version)===1);
    if($temporaryPackage){
        $zip=new ZipArchive();
        if($zip->open($zipPath,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('zip open');
        addTreeToZip($zip,$site,'public/plugins/server/ipipd');
        addTreeToZip($zip,$site,'public/plugins/addon/ipipd_manager');
        $zip->close();
    }
    $anonymous=manualHttp('POST','/gkctlrjs/v1/ipipd/update/upload','',['package'=>new CURLFile($zipPath,'application/zip','ipipd-'.$version.'.zip')]);
    manualCheck('anonymous ZIP upload is denied',in_array($anonymous['json']['status']??0,[401,403],true));
    $upload=manualHttp('POST','/gkctlrjs/v1/ipipd/update/upload',$jwt,['package'=>new CURLFile($zipPath,'application/zip','ipipd-'.$version.'.zip')]);
    $data=$upload['json']['data']??[];
    manualCheck('ZIP installs through native admin route',($upload['json']['status']??0)===200&&($data['version']??'')===$expectedVersion);
    $backup=$site.DIRECTORY_SEPARATOR.ltrim(str_replace(['/','\\'],DIRECTORY_SEPARATOR,(string)($data['backup']??'')),DIRECTORY_SEPARATOR);
    manualCheck('installer created a complete backup',is_file($backup.DIRECTORY_SEPARATOR.'ipipd'.DIRECTORY_SEPARATOR.'Ipipd.php')&&is_file($backup.DIRECTORY_SEPARATOR.'ipipd_manager'.DIRECTORY_SEPARATOR.'IpipdManager.php'));
    $after=manualHttp('GET','/gkctlrjs/v1/ipipd/version',$jwt);
    manualCheck('installed module remains available after replacement',($after['json']['status']??0)===200&&($after['json']['data']['version']??'')===$expectedVersion);
    echo 'MANUAL UPDATE WEB RESULT passed='.$passed.' failed=0'.PHP_EOL;
}catch(Throwable $e){
    echo 'FAIL stage='.$stage.' class='.get_class($e).' message='.$e->getMessage().PHP_EOL;
    exit(1);
}finally{
    if($temporaryPackage)@unlink($zipPath);
}
