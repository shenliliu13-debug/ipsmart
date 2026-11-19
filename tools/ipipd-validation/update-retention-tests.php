<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$root=dirname(__DIR__,2);
$workspace=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ipipd-update-retention-'.bin2hex(random_bytes(5));
if(!mkdir($workspace,0750,true))throw new \RuntimeException('Unable to create test workspace');
define('IDCSMART_ROOT',$workspace.DIRECTORY_SEPARATOR);
require $root.'/public/plugins/server/ipipd/logic/UpdateService.php';

use server\ipipd\logic\UpdateService;

$passed=0; $failed=0;
$test=function($name,$fn) use (&$passed,&$failed){
    try{$fn();$passed++;echo "PASS $name\n";}
    catch(\Throwable $e){$failed++;echo "FAIL $name: ".$e->getMessage()."\n";}
};
$same=function($actual,$expected,$label){
    if($actual!==$expected)throw new \RuntimeException($label.' expected '.json_encode($expected).', got '.json_encode($actual));
};
$call=function($method,array $args){
    $reflection=new \ReflectionMethod(UpdateService::class,$method);
    $reflection->setAccessible(true);
    return $reflection->invokeArgs(null,$args);
};
$remove=function($path) {
    if(is_link($path)||is_file($path)){@unlink($path);return;}
    if(!is_dir($path))return;
    foreach(scandir($path) as $entry){
        if($entry==='.'||$entry==='..')continue;
        $child=$path.DIRECTORY_SEPARATOR.$entry;
        if(is_link($child)||is_file($child))@unlink($child);elseif(is_dir($child)){foreach(scandir($child) as $nested){if($nested!=='.'&&$nested!=='..')@unlink($child.DIRECTORY_SEPARATOR.$nested);}@rmdir($child);}
    }
    @rmdir($path);
};
try {
    $test('U01: four complete backups keep only the latest three',function() use($workspace,$call,$same){
        foreach(['20261117010101','20261118010101','20261119010101','20261119020202'] as $stamp){
            $path=$workspace.DIRECTORY_SEPARATOR.'backup-'.$stamp;
            mkdir($path.DIRECTORY_SEPARATOR.'ipipd',0750,true);
            mkdir($path.DIRECTORY_SEPARATOR.'ipipd_manager',0750,true);
        }
        $same($call('pruneBackups',[$workspace,3]),1,'removed backup count');
        $same(is_dir($workspace.DIRECTORY_SEPARATOR.'backup-20261117010101'),false,'oldest backup removed');
        foreach(['20261118010101','20261119010101','20261119020202'] as $stamp){
            $same(is_dir($workspace.DIRECTORY_SEPARATOR.'backup-'.$stamp),true,'recent backup retained '.$stamp);
        }
    });
    $test('U02: backup pruning ignores invalid names, files, and unrelated folders',function() use($workspace,$call,$same){
        foreach(['backup-keep','backup-20261119000000-copy','site-backup-20260101000000'] as $name){
            mkdir($workspace.DIRECTORY_SEPARATOR.$name,0750,true);
        }
        file_put_contents($workspace.DIRECTORY_SEPARATOR.'backup-20260101000000','not a backup directory');
        $call('pruneBackups',[$workspace,1]);
        foreach(['backup-keep','backup-20261119000000-copy','site-backup-20260101000000','backup-20260101000000'] as $name){
            $same(file_exists($workspace.DIRECTORY_SEPARATOR.$name),true,'unrelated path retained '.$name);
        }
    });
    $test('U03: temporary cleanup removes only stale updater names',function() use($workspace,$call,$same){
        $now=1700000000; $old=$now-604801; $recent=$now-100;
        $staleStage=$workspace.DIRECTORY_SEPARATOR.'stage-0.3.10-abcdef12';
        mkdir($staleStage,0750,true);file_put_contents($staleStage.DIRECTORY_SEPARATOR.'ipipd','stage');touch($staleStage,$old);
        $recentStage=$workspace.DIRECTORY_SEPARATOR.'stage-0.3.11-12345678';
        mkdir($recentStage,0750,true);touch($recentStage,$recent);
        $staleZip=$workspace.DIRECTORY_SEPARATOR.'package-0.3.10.zip';
        file_put_contents($staleZip,'zip');touch($staleZip,$old);
        $recentZip=$workspace.DIRECTORY_SEPARATOR.'package-0.3.11.zip';
        file_put_contents($recentZip,'zip');touch($recentZip,$recent);
        $unrelated=$workspace.DIRECTORY_SEPARATOR.'stage-keep';
        mkdir($unrelated,0750,true);touch($unrelated,$old);
        $stalePartial=$workspace.DIRECTORY_SEPARATOR.'backup-20261117000000';
        mkdir($stalePartial.DIRECTORY_SEPARATOR.'ipipd',0750,true);touch($stalePartial,$old);
        $recentPartial=$workspace.DIRECTORY_SEPARATOR.'backup-20261118000000';
        mkdir($recentPartial.DIRECTORY_SEPARATOR.'ipipd',0750,true);touch($recentPartial,$recent);
        file_put_contents($workspace.DIRECTORY_SEPARATOR.'notes-package-0.3.10.zip','keep');touch($workspace.DIRECTORY_SEPARATOR.'notes-package-0.3.10.zip',$old);
        $same($call('cleanupTemporary',[$workspace,604800,$now]),3,'stale temporary count');
        $same(file_exists($staleStage),false,'stale stage removed');
        $same(file_exists($staleZip),false,'stale zip removed');
        $same(file_exists($stalePartial),false,'stale partial backup removed');
        $same(is_dir($recentStage),true,'recent stage retained');
        $same(is_file($recentZip),true,'recent zip retained');
        $same(is_dir($recentPartial),true,'recent partial backup retained');
        $same(is_dir($unrelated),true,'unrelated folder retained');
        $same(is_file($workspace.DIRECTORY_SEPARATOR.'notes-package-0.3.10.zip'),true,'unrelated zip retained');
    });
    $test('U04: current-version ZIP naming is accepted only in strict form',function() use($workspace,$call,$same){
        $valid=$workspace.DIRECTORY_SEPARATOR.'package-0.3.13.zip';
        $invalid=$workspace.DIRECTORY_SEPARATOR.'package-0.3.zip';
        file_put_contents($valid,'zip');touch($valid,100);
        file_put_contents($invalid,'zip');touch($invalid,100);
        $same($call('cleanupTemporary',[$workspace,604800,1700000000]),1,'strict zip cleanup count');
        $same(file_exists($valid),false,'valid stale name removed');
        $same(file_exists($invalid),true,'invalid name retained');
    });
    $test('U05: startup maintenance converges legacy backups and stale temporary files',function() use($workspace){
        $runtime=$workspace.DIRECTORY_SEPARATOR.'runtime'.DIRECTORY_SEPARATOR.'ipipd-update';
        mkdir($runtime,0750,true);
        foreach(['20261116010101','20261117010101','20261118010101','20261119010101'] as $stamp){
            $backup=$runtime.DIRECTORY_SEPARATOR.'backup-'.$stamp;
            mkdir($backup.DIRECTORY_SEPARATOR.'ipipd',0750,true);
            mkdir($backup.DIRECTORY_SEPARATOR.'ipipd_manager',0750,true);
        }
        $stale=$runtime.DIRECTORY_SEPARATOR.'package-0.3.10.zip';
        file_put_contents($stale,'zip');touch($stale,time()-604801);
        $result=UpdateService::maintenance();
        if(!is_array($result)||$result['backups_removed']!==1||$result['temporary_removed']!==1)throw new \RuntimeException('maintenance counts mismatch: '.json_encode($result));
        if(is_dir($runtime.DIRECTORY_SEPARATOR.'backup-20261116010101'))throw new \RuntimeException('legacy backup was not pruned');
        if(is_file($stale))throw new \RuntimeException('stale package was not removed');
    });
} finally {$remove($workspace);}
echo "RESULT passed=$passed failed=$failed\n";
exit($failed>0?1:0);
