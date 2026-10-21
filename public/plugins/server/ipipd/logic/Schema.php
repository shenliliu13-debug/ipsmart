<?php
namespace server\ipipd\logic;

use think\facade\Db;

class Schema
{
    public static function install()
    {
        $prefix=Db::connect()->getConfig('prefix');
        if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D',$prefix)) { throw new \RuntimeException('不支持的数据库表前缀'); }
        // Explicit installation only. Never invoke DDL from a GET, preview, or import request.
        $sql=[
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_ipipd_source` (
                server_id INT UNSIGNED NOT NULL PRIMARY KEY, fingerprint CHAR(64) NOT NULL,
                create_time INT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_ipipd_preview` (
                token_hash CHAR(64) NOT NULL PRIMARY KEY, payload MEDIUMTEXT NOT NULL,
                result MEDIUMTEXT NULL, expires_at INT UNSIGNED NOT NULL, create_time INT UNSIGNED NOT NULL,
                KEY expires_at (expires_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$prefix}module_ipipd_product` (
                resource_key CHAR(64) NOT NULL PRIMARY KEY, server_id INT UNSIGNED NOT NULL,
                product_id INT UNSIGNED NOT NULL, resource TEXT NOT NULL, prices TEXT NOT NULL,
                available_count INT UNSIGNED NOT NULL, create_time INT UNSIGNED NOT NULL,
                UNIQUE KEY product_id (product_id), KEY server_id (server_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($sql as $statement) { Db::execute($statement); }
    }
}
