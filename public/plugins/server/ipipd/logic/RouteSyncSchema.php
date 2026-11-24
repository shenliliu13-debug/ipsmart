<?php
namespace server\ipipd\logic;

use think\facade\Db;

class RouteSyncSchema
{
    public static function install()
    {
        $prefix=Db::connect()->getConfig('prefix');
        if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D',$prefix)) {
            throw new \RuntimeException('不支持的数据库表前缀');
        }
        Db::execute(
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_ipipd_route_sync` (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                state VARCHAR(24) NOT NULL DEFAULT 'never',
                last_started_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_finished_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_success_at INT UNSIGNED NOT NULL DEFAULT 0,
                run_count INT UNSIGNED NOT NULL DEFAULT 0,
                added_count INT UNSIGNED NOT NULL DEFAULT 0,
                pending_count INT UNSIGNED NOT NULL DEFAULT 0,
                scanned_product_count INT UNSIGNED NOT NULL DEFAULT 0,
                request_count INT UNSIGNED NOT NULL DEFAULT 0,
                error_code VARCHAR(64) NOT NULL DEFAULT '',
                message VARCHAR(500) NOT NULL DEFAULT '',
                updated_at INT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}
