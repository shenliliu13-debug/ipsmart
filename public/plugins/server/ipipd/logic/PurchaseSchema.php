<?php
namespace server\ipipd\logic;
use think\facade\Db;

class PurchaseSchema
{
    public static function install()
    {
        $p=Db::connect()->getConfig('prefix');
        if (!is_string($p) || !preg_match('/^[A-Za-z0-9_]*$/D',$p)) { throw new \DomainException('无效表前缀'); }
        $sql=[
            "CREATE TABLE IF NOT EXISTS `{$p}module_ipipd_recovery` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                host_id INT UNSIGNED NOT NULL, actor VARCHAR(96) NOT NULL, reason VARCHAR(500) NOT NULL,
                sandbox_missing_autorenew TINYINT UNSIGNED NOT NULL DEFAULT 0,
                previous_code VARCHAR(48) NOT NULL, outcome VARCHAR(48) NOT NULL DEFAULT 'claimed',
                created_at INT UNSIGNED NOT NULL, KEY host_id(host_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}module_ipipd_snapshot` (host_id INT UNSIGNED PRIMARY KEY,
                order_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
                server_id INT UNSIGNED NOT NULL, fingerprint CHAR(64) NOT NULL, payload TEXT NOT NULL,
                create_time INT UNSIGNED NOT NULL, KEY order_id(order_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}module_ipipd_operation` (host_id INT UNSIGNED PRIMARY KEY,
                item_id INT UNSIGNED NOT NULL, external_no VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                upstream_no VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
                state VARCHAR(24) NOT NULL, attempts INT UNSIGNED NOT NULL DEFAULT 0,
                polls INT UNSIGNED NOT NULL DEFAULT 0, next_at INT UNSIGNED NOT NULL,
                lease_token CHAR(32) NOT NULL DEFAULT '', lease_until INT UNSIGNED NOT NULL DEFAULT 0,
                created_at INT UNSIGNED NOT NULL, submitted_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL, last_code VARCHAR(48) NOT NULL DEFAULT '',
                UNIQUE KEY item_id(item_id), UNIQUE KEY external_no(external_no), KEY due(state,next_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}module_ipipd_delivery` (host_id INT UNSIGNED PRIMARY KEY,
                server_id INT UNSIGNED NOT NULL, proxy_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                ip VARCHAR(45) NOT NULL, port INT UNSIGNED NOT NULL, credentials TEXT NOT NULL,
                activated_at INT UNSIGNED NOT NULL, expires_at INT UNSIGNED NOT NULL,
                UNIQUE KEY upstream_instance(server_id,proxy_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}module_ipipd_outbox` (host_id INT UNSIGNED PRIMARY KEY,
                event VARCHAR(24) NOT NULL, state VARCHAR(24) NOT NULL DEFAULT 'pending',
                created_at INT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($sql as $ddl) { Db::execute($ddl); }
    }
}
