<?php
// Dedicated local MySQL fixture. Never connects to production or an upstream API.
if (PHP_SAPI!=='cli' || getenv('IPIPD_LOCAL_MYSQL_TEST')!=='1') { exit(2); }
if (!function_exists('idcsmart_cache')) {
    function idcsmart_cache($key,$value=null) { return null; }
}

$sourceRoot=dirname(__DIR__,2);
$workspace=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ipipd-version-sync-'.bin2hex(random_bytes(5));
if (!mkdir($workspace,0750,true)) throw new RuntimeException('Unable to create test workspace');
define('IDCSMART_ROOT',$workspace.DIRECTORY_SEPARATOR);

require $sourceRoot.'/vendor/autoload.php';
spl_autoload_register(function ($class) use ($sourceRoot) {
    $prefix='server\\ipipd\\';
    if (strpos($class,$prefix)===0) {
        require $sourceRoot.'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
    }
});

use think\facade\Db;
use server\ipipd\logic\PluginVersionSync;
use server\ipipd\logic\UpdateService;

function vSame($actual,$expected,$message='')
{
    if ($actual!==$expected) throw new RuntimeException($message.' expected '.json_encode($expected).', got '.json_encode($actual));
}

function vReject(callable $fn,$needle='')
{
    try { $fn(); }
    catch (Throwable $e) {
        if ($needle!=='' && strpos($e->getMessage(),$needle)===false) {
            throw new RuntimeException('unexpected error: '.$e->getMessage());
        }
        return;
    }
    throw new RuntimeException('Expected operation to fail');
}

function vWrite($root,$relative,$contents)
{
    $path=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);
    if (!is_dir(dirname($path)) && !mkdir(dirname($path),0750,true)) throw new RuntimeException('mkdir failed');
    if (file_put_contents($path,$contents)===false) throw new RuntimeException('write failed');
}

function vRemove($path)
{
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) as $entry) {
        if ($entry==='.' || $entry==='..') continue;
        vRemove($path.DIRECTORY_SEPARATOR.$entry);
    }
    @rmdir($path);
}

function vTree($root,$version)
{
    $server="<?php\nnamespace server\\ipipd;\nclass Ipipd { public function metaData(){ return ['version'=>'".$version."']; } }\n";
    $manager="<?php\nnamespace addon\\ipipd_manager;\nclass IpipdManager { public \$info=['version'=>'".$version."']; }\n";
    $entries=[
        'public/plugins/server/ipipd/Ipipd.php'=>$server,
        'public/plugins/server/ipipd/route.php'=>"<?php\n// fixture route\n",
        'public/plugins/server/ipipd/marker.txt'=>'server-'.$version,
        'public/plugins/addon/ipipd_manager/IpipdManager.php'=>$manager,
        'public/plugins/addon/ipipd_manager/template/admin/index.html'=>'<div>fixture</div>',
        'public/plugins/addon/ipipd_manager/marker.txt'=>'manager-'.$version,
    ];
    foreach ($entries as $relative=>$contents) vWrite($root,$relative,$contents);
}

function vPackage($sourceRoot,$path,$version)
{
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('zip open failed');
    $entries=[
        'public/plugins/server/ipipd/Ipipd.php'=>"<?php\nnamespace server\\ipipd;\nclass Ipipd { public function metaData(){ return ['version'=>'".$version."']; } }\n",
        'public/plugins/server/ipipd/route.php'=>"<?php\n// fixture route\n",
        'public/plugins/server/ipipd/marker.txt'=>'server-'.$version,
        'public/plugins/server/ipipd/logic/PluginVersionSync.php'=>file_get_contents($sourceRoot.'/public/plugins/server/ipipd/logic/PluginVersionSync.php'),
        'public/plugins/addon/ipipd_manager/IpipdManager.php'=>"<?php\nnamespace addon\\ipipd_manager;\nclass IpipdManager { public \$info=['version'=>'".$version."']; }\n",
        'public/plugins/addon/ipipd_manager/template/admin/index.html'=>'<div>fixture</div>',
        'public/plugins/addon/ipipd_manager/marker.txt'=>'manager-'.$version,
    ];
    foreach ($entries as $relative=>$contents) {
        if ($zip->addFromString($relative,$contents)===false) throw new RuntimeException('zip add failed');
    }
    if (!$zip->close()) throw new RuntimeException('zip close failed');
}

$dbName='ipipd_validation_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
if (!preg_match('/^ipipd_validation_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}$/D',$dbName)) throw new RuntimeException('Invalid fixture name');
$pdo=new PDO('mysql:host=127.0.0.1;port=33571;charset=utf8mb4','ipipd_fixture','LocalFixtureOnly-57-NotAnApiKey',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
]);
$mysqlVersion=$pdo->query('SELECT VERSION()')->fetchColumn();
if (strpos($mysqlVersion,'5.7.')!==0) throw new RuntimeException('Refusing non-MySQL-5.7 fixture');
$pdo->exec('CREATE DATABASE `'.$dbName.'` CHARACTER SET utf8mb4');
$pdo->exec('USE `'.$dbName.'`');

$manager=new think\DbManager();
$manager->setConfig(['default'=>'fixture','auto_timestamp'=>false,'connections'=>['fixture'=>[
    'type'=>'mysql','hostname'=>'127.0.0.1','hostport'=>33571,'database'=>$dbName,'username'=>'ipipd_fixture',
    'password'=>'LocalFixtureOnly-57-NotAnApiKey','charset'=>'utf8mb4','prefix'=>'fixture_',
    'debug'=>false,'fields_strict'=>true,'break_reconnect'=>false,
]]]);
think\Container::getInstance()->instance('think\\DbManager',$manager);

$install=file_get_contents($sourceRoot.'/public/install/idcsmart.sql');
if (!preg_match('/CREATE TABLE `idcsmart_plugin` \(.*?\) ENGINE=[^;]+;/s',$install,$match)) {
    throw new RuntimeException('Missing native plugin table DDL');
}
$pdo->exec(str_replace('`idcsmart_plugin`','`fixture_plugin`',$match[0]));
Db::name('plugin')->insertAll([
    ['id'=>1,'name'=>'Ipipd','module'=>'server','version'=>'0.2.0','title'=>'IPD'],
    ['id'=>2,'name'=>'IpipdManager','module'=>'addon','version'=>'0.1.0','title'=>'IPD Manager'],
    ['id'=>3,'name'=>'UnrelatedPlugin','module'=>'server','version'=>'9.9.9','title'=>'Unrelated'],
]);

$version='0.3.62';
vTree($workspace,$version);
$versionOf=function ($name) use ($pdo,$dbName) {
    $stmt=$pdo->prepare('SELECT version FROM `'.$dbName.'`.fixture_plugin WHERE name=?');
    $stmt->execute([$name]);
    return (string)$stmt->fetchColumn();
};
$setVersion=function ($name,$value) use ($pdo,$dbName) {
    $stmt=$pdo->prepare('UPDATE `'.$dbName.'`.fixture_plugin SET version=? WHERE name=?');
    $stmt->execute([$value,$name]);
};
$dropTrigger=function () use ($pdo) {
    $pdo->exec('DROP TRIGGER IF EXISTS fixture_plugin_version_guard');
};

$passed=0; $failed=0;
$test=function ($name,callable $fn) use (&$passed,&$failed) {
    try { $fn(); $passed++; echo 'PASS '.$name.PHP_EOL; }
    catch (Throwable $e) { $failed++; echo 'FAIL '.$name.': '.$e->getMessage().PHP_EOL; }
};

try {
    echo 'PHP '.PHP_VERSION.'; MySQL '.$mysqlVersion.'; '.$dbName."; isolated fixture, no HTTP\n";

    $test('V01: historical 0.2.0 and 0.1.0 registrations synchronize to source version',function () use ($version,$versionOf) {
        $result=PluginVersionSync::sync($version);
        vSame($result['version'],$version);
        vSame($result['changed'],['Ipipd','IpipdManager']);
        vSame($versionOf('Ipipd'),$version);
        vSame($versionOf('IpipdManager'),$version);
        vSame($versionOf('UnrelatedPlugin'),'9.9.9','unrelated plugin must stay unchanged');
    });

    $test('V02: healthy repair is read-only and never updates the plugin table',function () use ($pdo,$version,$versionOf) {
        $pdo->exec("CREATE TRIGGER fixture_plugin_version_guard BEFORE UPDATE ON fixture_plugin FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture update must not run'");
        try {
            $result=PluginVersionSync::repairOnce();
            vSame($result['version'],$version);
            vSame($result['repaired'],false);
            vSame($result['changed'],false);
        } finally { $pdo->exec('DROP TRIGGER IF EXISTS fixture_plugin_version_guard'); }
        vSame($versionOf('Ipipd'),$version);
        vSame($versionOf('IpipdManager'),$version);
    });

    $test('V03: second registration write failure rolls back the first registration',function () use ($pdo,$version,$setVersion,$versionOf,$dropTrigger) {
        $setVersion('Ipipd','0.2.0'); $setVersion('IpipdManager','0.1.0');
        $pdo->exec("CREATE TRIGGER fixture_plugin_version_guard BEFORE UPDATE ON fixture_plugin FOR EACH ROW BEGIN IF OLD.name='IpipdManager' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture manager write failed'; END IF; END");
        try {
            vReject(function () use ($version) { PluginVersionSync::sync($version); },'fixture manager write failed');
        } finally { $dropTrigger(); }
        vSame($versionOf('Ipipd'),'0.2.0','first update must roll back');
        vSame($versionOf('IpipdManager'),'0.1.0');
        vSame($versionOf('UnrelatedPlugin'),'9.9.9');
    });

    $test('V04: database failure restores both replaced module directories and old registrations',function () use ($sourceRoot,$pdo,$workspace,$version,$setVersion,$versionOf,$dropTrigger) {
        $setVersion('Ipipd','0.2.0'); $setVersion('IpipdManager','0.1.0');
        vTree($workspace,'0.3.60');
        $zipPath=$workspace.DIRECTORY_SEPARATOR.'ipipd-'.$version.'.zip';
        vPackage($sourceRoot,$zipPath,$version);
        $pdo->exec("CREATE TRIGGER fixture_plugin_version_guard BEFORE UPDATE ON fixture_plugin FOR EACH ROW BEGIN IF OLD.name='IpipdManager' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture install write failed'; END IF; END");
        try {
            vReject(function () use ($zipPath,$version) {
                UpdateService::installUploadedPackage($zipPath,'ipipd-'.$version.'.zip');
            },'fixture install write failed');
        } finally { $dropTrigger(); }
        vSame(file_get_contents($workspace.'/public/plugins/server/ipipd/marker.txt'),'server-0.3.60');
        vSame(file_get_contents($workspace.'/public/plugins/addon/ipipd_manager/marker.txt'),'manager-0.3.60');
        vSame($versionOf('Ipipd'),'0.2.0');
        vSame($versionOf('IpipdManager'),'0.1.0');
    });

    $test('V05: ZIP install and same-version repair synchronize both registrations',function () use ($pdo,$workspace,$version,$versionOf) {
        $zipPath=$workspace.DIRECTORY_SEPARATOR.'ipipd-'.$version.'.zip';
        sleep(1);
        $result=UpdateService::installUploadedPackage($zipPath,'ipipd-'.$version.'.zip');
        vSame($result['version'],$version);
        vSame($versionOf('Ipipd'),$version);
        vSame($versionOf('IpipdManager'),$version);
        vSame($versionOf('UnrelatedPlugin'),'9.9.9');

        $pdo->exec("CREATE TRIGGER fixture_plugin_version_guard BEFORE UPDATE ON fixture_plugin FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='same version must not update'");
        try {
            sleep(1);
            $again=UpdateService::installUploadedPackage($zipPath,'ipipd-'.$version.'.zip');
            vSame($again['same_version'],true);
        } finally { $pdo->exec('DROP TRIGGER IF EXISTS fixture_plugin_version_guard'); }
        vSame($versionOf('Ipipd'),$version);
        vSame($versionOf('IpipdManager'),$version);
    });

    $test('V06: old-updater file replacement is repaired once by the new code',function () use ($workspace,$version,$setVersion,$versionOf) {
        $setVersion('Ipipd','0.2.0'); $setVersion('IpipdManager','0.1.0');
        vTree($workspace,$version);
        $result=PluginVersionSync::repairOnce();
        vSame($result['repaired'],true);
        vSame($result['changed'],['Ipipd','IpipdManager']);
        vSame($versionOf('Ipipd'),$version);
        vSame($versionOf('IpipdManager'),$version);
    });

    $test('V07: missing exact registration fails before any version is written',function () use ($pdo,$version,$setVersion,$versionOf,$dbName) {
        $setVersion('Ipipd','0.2.0'); $setVersion('IpipdManager','0.1.0');
        $pdo->exec('DELETE FROM `'.$dbName.'`.fixture_plugin WHERE name=\'IpipdManager\' AND module=\'addon\'');
        try {
            vReject(function () use ($version) { PluginVersionSync::sync($version); },'缺失或重复');
        } finally {
            $stmt=$pdo->prepare('INSERT INTO `'.$dbName.'`.fixture_plugin (id,name,module,version,title) VALUES (2,?,?,?,?)');
            $stmt->execute(['IpipdManager','addon','0.1.0','IPD Manager']);
        }
        vSame($versionOf('Ipipd'),'0.2.0');
        vSame($versionOf('IpipdManager'),'0.1.0');
    });

    $test('V08: v0.3.61 updater repairs stale 0.3.1 registrations and legacy index during v0.3.62 install',function () use ($pdo,$version,$setVersion,$versionOf) {
        $setVersion('Ipipd','0.3.1'); $setVersion('IpipdManager','0.3.1');
        $pdo->exec('ALTER TABLE fixture_module_ipipd_renewal DROP INDEX bill, ADD UNIQUE KEY bill (order_id)');
        PluginVersionSync::sync($version);
        $index=$pdo->query("SHOW INDEX FROM fixture_module_ipipd_renewal WHERE Key_name='bill'")->fetchAll(PDO::FETCH_ASSOC);
        vSame(count($index),1);
        vSame((int)$index[0]['Non_unique'],1);
        vSame($versionOf('Ipipd'),$version);
        vSame($versionOf('IpipdManager'),$version);
    });
} finally {
    vRemove($workspace.DIRECTORY_SEPARATOR);
}

echo 'RESULT passed='.$passed.' failed='.$failed.PHP_EOL;
exit($failed>0?1:0);
