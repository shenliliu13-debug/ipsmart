<?php
namespace server\ipipd\logic;
use think\facade\Db;
class RenewalSchema
{
    public static function install()
    {
        $p=Db::connect()->getConfig('prefix');
        if (!is_string($p) || !preg_match('/^[A-Za-z0-9_]*$/D',$p)) throw new \DomainException('无效表前缀');
        Db::execute("CREATE TABLE IF NOT EXISTS `{$p}module_ipipd_renewal` (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, host_id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,
            order_id INT UNSIGNED NULL, item_id INT UNSIGNED NULL, request_key CHAR(36) NOT NULL,
            payload TEXT NOT NULL, external_no VARCHAR(96) NOT NULL, upstream_no VARCHAR(96) NOT NULL DEFAULT '',
            state VARCHAR(24) NOT NULL DEFAULT 'unpaid', attempts INT UNSIGNED NOT NULL DEFAULT 0,
            polls INT UNSIGNED NOT NULL DEFAULT 0, submitted_at INT UNSIGNED NOT NULL DEFAULT 0,
            lease_token CHAR(32) NOT NULL DEFAULT '', lease_until INT UNSIGNED NOT NULL DEFAULT 0,
            next_at INT UNSIGNED NOT NULL DEFAULT 0, last_code VARCHAR(48) NOT NULL DEFAULT '',
            notice_state VARCHAR(24) NOT NULL DEFAULT 'none', create_time INT UNSIGNED NOT NULL, update_time INT UNSIGNED NOT NULL,
            UNIQUE KEY request_intent(client_id,request_key), KEY bill(order_id), UNIQUE KEY bill_item(item_id),
            UNIQUE KEY external_no(external_no), KEY host_state(host_id,state), KEY due(state,next_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $table=$p.'module_ipipd_renewal';
        $billIndex=Db::query("SHOW INDEX FROM `{$table}` WHERE Key_name = 'bill'");
        if ($billIndex && (int)($billIndex[0]['Non_unique'] ?? 1)===0) {
            // Native batch renewal can place several IPIPD hosts in one paid order.
            // Keep the index replacement in one atomic ALTER so a failed
            // migration cannot leave the table without its bill lookup key.
            Db::execute("ALTER TABLE `{$table}` DROP INDEX `bill`, ADD KEY `bill` (`order_id`)");
        }
    }
}
