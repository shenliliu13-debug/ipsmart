<?php
namespace server\ipipd\logic;

use think\facade\Db;

/**
 * Keep the two IPD module registrations in IDCsmart's plugin table in sync
 * with the installed source tree. Only the two exact name/module pairs are
 * ever modified.
 */
class PluginVersionSync
{
    const MODULES=[
        ['name'=>'Ipipd','module'=>'server','file'=>'public/plugins/server/ipipd/Ipipd.php'],
        ['name'=>'IpipdManager','module'=>'addon','file'=>'public/plugins/addon/ipipd_manager/IpipdManager.php'],
    ];

    const TABLES=[
        'module_ipipd_source',
        'module_ipipd_preview',
        'module_ipipd_product',
        'module_ipipd_recovery',
        'module_ipipd_snapshot',
        'module_ipipd_operation',
        'module_ipipd_delivery',
        'module_ipipd_outbox',
        'module_ipipd_renewal',
        'module_ipipd_route_sync',
    ];

    /**
     * Synchronize both registrations after a successful file replacement.
     * Migrations complete before a version is registered. The two version
     * writes are atomic; a database failure leaves both old registrations.
     */
    public static function sync($expectedVersion=null)
    {
        $version=self::installedVersion();
        if ($expectedVersion!==null) {
            $expected=self::validateVersion($expectedVersion);
            if ($version!==$expected) throw new \RuntimeException('已安装源码版本与升级包版本不一致');
        }

        self::migrate();
        $changed=self::writeVersions($version);
        self::clearPluginCache();
        return ['version'=>$version,'changed'=>$changed];
    }

    /**
     * One-time recovery for installations upgraded by the old updater. The
     * admin-only version and update-check endpoints call this. A healthy
     * installation only performs read-only checks, so customer product
     * requests never write.
     */
    public static function repairOnce()
    {
        $version=self::installedVersion();
        if (self::registrationsMatch($version) && self::schemaReady()) {
            return ['version'=>$version,'changed'=>false,'repaired'=>false];
        }
        $result=self::sync($version);
        return ['version'=>$result['version'],'changed'=>$result['changed'],'repaired'=>true];
    }

    public static function sourceVersion($name)
    {
        foreach (self::MODULES as $entry) {
            if ($entry['name']!==$name) continue;
            $root=self::root();
            $path=$root.str_replace('/',DIRECTORY_SEPARATOR,$entry['file']);
            $code=@file_get_contents($path);
            if (!is_string($code) || $code==='') throw new \RuntimeException('无法读取模块源码版本：'.$name);
            if (!preg_match('/[\'"]version[\'"]\s*=>\s*[\'"]([0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?)[\'"]/',$code,$match)) {
                throw new \RuntimeException('无法读取模块源码版本：'.$name);
            }
            return self::validateVersion($match[1]);
        }
        throw new \InvalidArgumentException('未知 IPD 模块：'.$name);
    }

    private static function installedVersion()
    {
        $server=self::sourceVersion('Ipipd');
        $manager=self::sourceVersion('IpipdManager');
        if ($server!==$manager) throw new \RuntimeException('两个 IPD 模块目录的版本号不一致');
        return $server;
    }

    private static function validateVersion($version)
    {
        $version=(string)$version;
        if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]+)?$/D',$version)) {
            throw new \RuntimeException('IPD 模块版本号无效');
        }
        return $version;
    }

    private static function root()
    {
        return defined('IDCSMART_ROOT') ? IDCSMART_ROOT : dirname(__DIR__,5).DIRECTORY_SEPARATOR;
    }

    private static function migrate()
    {
        Schema::install();
        PurchaseSchema::install();
        RenewalSchema::install();
        RouteSyncSchema::install();
    }

    private static function registrationsMatch($version)
    {
        foreach (self::registrations() as $entry) {
            if ((string)$entry['row']['version']!==$version) return false;
        }
        return true;
    }

    private static function registrations()
    {
        $result=[];
        foreach (self::MODULES as $entry) {
            $rows=Db::name('plugin')->where('name',$entry['name'])->where('module',$entry['module'])
                ->field('id,name,module,version')->limit(2)->select()->toArray();
            if (count($rows)!==1) {
                throw new \RuntimeException('数据库插件登记缺失或重复：'.$entry['name'].'/'.$entry['module']);
            }
            $result[]=['definition'=>$entry,'row'=>$rows[0]];
        }
        return $result;
    }

    private static function writeVersions($version)
    {
        return Db::transaction(function () use ($version) {
            $changed=[];
            foreach (self::registrations() as $entry) {
                $row=$entry['row'];
                if ((string)$row['version']===$version) continue;
                $affected=Db::name('plugin')
                    ->where('id',(int)$row['id'])
                    ->where('name',$entry['definition']['name'])
                    ->where('module',$entry['definition']['module'])
                    ->update(['version'=>$version]);
                if ((int)$affected!==1) {
                    throw new \RuntimeException('数据库插件版本更新失败：'.$entry['definition']['name'].'/'.$entry['definition']['module']);
                }
                $changed[]=$entry['definition']['name'];
            }
            return $changed;
        });
    }

    private static function schemaReady()
    {
        $prefix=Db::connect()->getConfig('prefix');
        if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D',$prefix)) {
            throw new \RuntimeException('不支持的数据库表前缀');
        }
        $present=[];
        foreach (Db::query('SHOW TABLES') as $row) {
            $values=array_values((array)$row);
            if (isset($values[0])) $present[(string)$values[0]]=true;
        }
        foreach (self::TABLES as $table) {
            if (!isset($present[$prefix.$table])) return false;
        }
        $renewal=$prefix.'module_ipipd_renewal';
        $index=Db::query("SHOW INDEX FROM `{$renewal}` WHERE Key_name = 'bill'");
        if (count($index)!==1 || (int)($index[0]['Non_unique'] ?? 0)!==1) return false;
        return true;
    }

    private static function clearPluginCache()
    {
        try {
            if (class_exists('\\app\\common\\logic\\CacheLogic')) {
                \app\common\logic\CacheLogic::clearPluginCache();
            }
        } catch (\Throwable $e) {
            error_log('IPD plugin cache refresh failed: '.$e->getMessage());
        }
    }
}
