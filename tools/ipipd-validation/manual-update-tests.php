<?php
namespace server\ipipd {
    class Ipipd {
        public function metaData() { return ['version'=>'0.3.55']; }
    }
}

namespace server\ipipd\logic {
    class PluginVersionSync {
        public static $calls=[];
        public static function sync($version) { self::$calls[]=$version; }
    }
}

namespace {
    if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
    $sourceRoot=dirname(__DIR__,2);
    $workspace=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ipipd-manual-update-'.bin2hex(random_bytes(5));
    if (!mkdir($workspace,0750,true)) throw new \RuntimeException('Unable to create test workspace');
    define('IDCSMART_ROOT',$workspace.DIRECTORY_SEPARATOR);
    require $sourceRoot.'/public/plugins/server/ipipd/logic/UpdateService.php';

    use server\ipipd\logic\UpdateService;

    $passed=0; $failed=0;
    $test=function($name,$fn) use (&$passed,&$failed){
        try{$fn();$passed++;echo "PASS $name\n";}
        catch(\Throwable $e){$failed++;echo "FAIL $name: ".$e->getMessage()."\n";}
    };
    $same=function($actual,$expected,$label){
        if($actual!==$expected)throw new \RuntimeException($label.' expected '.json_encode($expected).', got '.json_encode($actual));
    };
    $remove=function($path) use (&$remove) {
        if(is_link($path)||is_file($path)){@unlink($path);return;}
        if(!is_dir($path))return;
        foreach(scandir($path) as $entry){
            if($entry==='.'||$entry==='..')continue;
            $remove($path.DIRECTORY_SEPARATOR.$entry);
        }
        @rmdir($path);
    };
    $write=function($relative,$contents) use($workspace){
        $path=$workspace.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);
        if(!is_dir(dirname($path))&&!mkdir(dirname($path),0750,true))throw new \RuntimeException('mkdir failed');
        if(file_put_contents($path,$contents)===false)throw new \RuntimeException('write failed');
    };
    $serverPhp=function($version,$suffix=''){return "<?php\nnamespace server\\ipipd;\nclass Ipipd { public function metaData(){return ['version'=>'".$version."'];} }\n".$suffix;};
    $managerPhp=function($version,$suffix=''){return "<?php\nnamespace addon\\ipipd_manager;\nclass IpipdManager { public \$info=['version'=>'".$version."']; }\n".$suffix;};
    $base=function($version='0.3.55',$serverSuffix='',$managerSuffix='') use($serverPhp,$managerPhp){
        return [
            'public/plugins/server/ipipd/Ipipd.php'=>$serverPhp($version,$serverSuffix),
            'public/plugins/server/ipipd/route.php'=>"<?php\n// route\n",
            'public/plugins/server/ipipd/logic/PluginVersionSync.php'=>"<?php\nnamespace server\\ipipd\\logic;class PluginVersionSync{}\n",
            'public/plugins/server/ipipd/marker.txt'=>'server-'.$version,
            'public/plugins/addon/ipipd_manager/IpipdManager.php'=>$managerPhp($version,$managerSuffix),
            'public/plugins/addon/ipipd_manager/template/admin/index.html'=>'<div>manager</div>',
            'public/plugins/addon/ipipd_manager/marker.txt'=>'manager-'.$version
        ];
    };
    $zip=function($name,$entries) use($workspace){
        $path=$workspace.DIRECTORY_SEPARATOR.$name;
        $za=new \ZipArchive();
        if($za->open($path,\ZipArchive::CREATE|\ZipArchive::OVERWRITE)!==true)throw new \RuntimeException('zip open failed');
        foreach($entries as $entry=>$contents)$za->addFromString($entry,$contents);
        if(!$za->close())throw new \RuntimeException('zip close failed');
        return $path;
    };
    $expectFailure=function($fn,$needle){
        try{$fn();}
        catch(\DomainException $e){
            if(strpos($e->getMessage(),$needle)===false)throw new \RuntimeException('unexpected error: '.$e->getMessage());
            return;
        }
        throw new \RuntimeException('expected DomainException');
    };

    try {
        foreach([
            'public/plugins/server/ipipd/Ipipd.php'=>$serverPhp('0.3.39'),
            'public/plugins/server/ipipd/route.php'=>"<?php\n// old route\n",
            'public/plugins/server/ipipd/marker.txt'=>'live-old-server',
            'public/plugins/addon/ipipd_manager/IpipdManager.php'=>$managerPhp('0.3.39'),
            'public/plugins/addon/ipipd_manager/template/admin/index.html'=>'<div>old</div>',
            'public/plugins/addon/ipipd_manager/marker.txt'=>'live-old-manager',
            'public/site-data.txt'=>'must-stay'
        ] as $relative=>$contents)$write($relative,$contents);

        $test('M01: same-version ZIP performs a backed-up repair and leaves site data untouched',function() use($base,$zip,$workspace){
            $result=UpdateService::installUploadedPackage($zip('ipipd-0.3.55.zip',$base('0.3.55')),'ipipd-0.3.55.zip');
            if($result['version']!=='0.3.55'||$result['same_version']!==true)throw new \RuntimeException('repair result mismatch');
            $server=file_get_contents($workspace.'/public/plugins/server/ipipd/marker.txt');
            $manager=file_get_contents($workspace.'/public/plugins/addon/ipipd_manager/marker.txt');
            if($server!=='server-0.3.55'||$manager!=='manager-0.3.55')throw new \RuntimeException('module files were not replaced');
            if(\server\ipipd\logic\PluginVersionSync::$calls!==['0.3.55'])throw new \RuntimeException('database version sync was not requested');
            if(file_get_contents($workspace.'/public/site-data.txt')!=='must-stay')throw new \RuntimeException('site data changed');
            $backupPath=$workspace.DIRECTORY_SEPARATOR.ltrim(str_replace('/',DIRECTORY_SEPARATOR,$result['backup']),'\\/').DIRECTORY_SEPARATOR.'ipipd'.DIRECTORY_SEPARATOR.'marker.txt';
            if(!is_file($backupPath))throw new \RuntimeException('backup missing: '.$backupPath);
        });
        $test('M02: package outside the two module directories is rejected',function() use($base,$zip,$expectFailure){
            $entries=$base();$entries['public/index.php']='<?php';
            $expectFailure(function()use($zip,$entries){UpdateService::installUploadedPackage($zip('outside.zip',$entries),'outside.zip');},'只能包含两个模块目录');
        });
        $test('M03: path traversal is rejected',function() use($base,$zip,$expectFailure){
            $entries=$base();$entries['public/plugins/server/ipipd/../../../../shell.php']='<?php';
            $expectFailure(function()use($zip,$entries){UpdateService::installUploadedPackage($zip('traversal.zip',$entries),'traversal.zip');},'非法路径');
        });
        $test('M04: missing module file is rejected before replacing live files',function() use($base,$zip,$expectFailure,$workspace){
            $entries=$base();unset($entries['public/plugins/addon/ipipd_manager/IpipdManager.php']);
            $expectFailure(function()use($zip,$entries){UpdateService::installUploadedPackage($zip('missing.zip',$entries),'missing.zip');},'结构不完整');
            if(file_get_contents($workspace.'/public/plugins/addon/ipipd_manager/marker.txt')!=='manager-0.3.55')throw new \RuntimeException('live files changed after rejection');
        });
        $test('M05: unequal versions in the two module directories are rejected',function() use($base,$zip,$expectFailure){
            $entries=$base();$entries['public/plugins/addon/ipipd_manager/IpipdManager.php']="<"."?php\nnamespace addon\\ipipd_manager;class IpipdManager{public \$info=['version'=>'0.3.46'];}";
            $expectFailure(function()use($zip,$entries){UpdateService::installUploadedPackage($zip('versions.zip',$entries),'versions.zip');},'版本号不一致');
        });
        $test('M06: downgrade is rejected',function() use($base,$zip,$expectFailure){
            $expectFailure(function()use($base,$zip){UpdateService::installUploadedPackage($zip('older.zip',$base('0.3.39')),'older.zip');},'不能降级');
        });
        $test('M07: invalid PHP syntax is rejected by in-process parse validation',function() use($base,$zip,$expectFailure){
            $entries=$base('0.3.55','function broken( {');
            $expectFailure(function()use($zip,$entries){UpdateService::installUploadedPackage($zip('syntax.zip',$entries),'syntax.zip');},'PHP 文件语法检查失败');
        });
        $test('M08: non-ZIP upload is rejected by filename',function() use($workspace,$expectFailure){
            $path=$workspace.DIRECTORY_SEPARATOR.'package.txt';file_put_contents($path,'not zip');
            $expectFailure(function()use($path){UpdateService::installUploadedPackage($path,'package.txt');},'请选择 .zip');
        });
        $test('M09: current module files survive every failed package check',function() use($workspace,$base,$zip,$expectFailure){
            $entries=$base();$entries['public/plugins/server/ipipd/Ipipd.php']="<?php\n// no version";
            $expectFailure(function()use($zip,$entries){UpdateService::installUploadedPackage($zip('noversion.zip',$entries),'noversion.zip');},'无法读取安装包版本');
            if(file_get_contents($workspace.'/public/plugins/server/ipipd/marker.txt')!=='server-0.3.55')throw new \RuntimeException('server files changed');
            if(file_get_contents($workspace.'/public/plugins/addon/ipipd_manager/marker.txt')!=='manager-0.3.55')throw new \RuntimeException('manager files changed');
        });
        $test('M10: package without the database version synchronizer is rejected',function() use($base,$zip,$expectFailure){
            $entries=$base();unset($entries['public/plugins/server/ipipd/logic/PluginVersionSync.php']);
            $expectFailure(function()use($zip,$entries){UpdateService::installUploadedPackage($zip('missing-sync.zip',$entries),'missing-sync.zip');},'结构不完整');
        });
    } finally {
        $remove($workspace.DIRECTORY_SEPARATOR);
    }
    echo "RESULT passed=$passed failed=$failed\n";
    exit($failed>0?1:0);
}
