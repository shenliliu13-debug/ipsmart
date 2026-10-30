<?php
namespace server\ipipd\logic;

use server\ipipd\lib\ApiClient;
use server\ipipd\lib\CatalogRules;
use think\facade\Cache;
use think\facade\Db;

/**
 * Keeps IDCsmart's native product stock fields aligned with IPIPD inventory.
 *
 * Only IPIPD mapping tables and native product stock fields are written. Product
 * names, prices, groups, publication state and IDCsmart core files are untouched.
 */
class StockSync
{
    const CACHE_SECONDS = 60;
    const FAILURE_SECONDS = 30;
    const MAX_PRODUCTS_PER_RUN = 500;

    private static $tableChecked = false;
    private static $tableExists = false;

    public static function refreshForProductList(array $param)
    {
        try {
            if (!self::available()) return self::result();
            $groupId = isset($param['id']) && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$param['id'])
                ? (int)$param['id'] : 0;
            return self::refreshMappings(self::mappings($groupId), false);
        } catch (\Throwable $e) {
            error_log('IPIPD stock sync skipped safely; existing stock was retained.');
            return self::result();
        }
    }

    public static function refreshProduct($productId)
    {
        try {
            $productId = (int)$productId;
            if ($productId < 1 || !self::available()) return self::result();
            return self::refreshMappings(self::mappings(0, $productId), false);
        } catch (\Throwable $e) {
            error_log('IPIPD product stock sync skipped safely; existing stock was retained.');
            return self::result();
        }
    }

    /** Scheduled full refresh. Errors are isolated per upstream group. */
    public static function cron()
    {
        try {
            if (!self::available()) return self::result();
            return self::refreshMappings(self::mappings(0, 0, self::MAX_PRODUCTS_PER_RUN), true);
        } catch (\Throwable $e) {
            error_log('IPIPD scheduled stock sync skipped safely; existing stock was retained.');
            return self::result();
        }
    }

    private static function available()
    {
        if (self::$tableChecked) return self::$tableExists;
        self::$tableChecked = true;
        try {
            $prefix = Db::connect()->getConfig('prefix');
            if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) return false;
            self::$tableExists = (bool)Db::query(
                'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
                [$prefix.'module_ipipd_product']
            );
        } catch (\Throwable $e) {
            self::$tableExists = false;
        }
        return self::$tableExists;
    }

    private static function mappings($groupId = 0, $productId = 0, $limit = 0)
    {
        $query = Db::name('module_ipipd_product')->alias('m')
            ->join('product p', 'p.id=m.product_id')
            ->join('server s', 's.id=m.server_id')
            ->where('s.module', 'ipipd')
            ->where('s.status', 1)
            ->where('s.upstream_use', 0)
            ->field('m.resource_key,m.server_id,m.product_id,m.resource');
        if ($groupId > 0) $query->where('p.product_group_id', $groupId);
        if ($productId > 0) $query->where('m.product_id', $productId);
        if ($limit > 0) $query->limit((int)$limit);
        return $query->order('m.product_id')->select()->toArray();
    }

    private static function refreshMappings(array $mappings, $force)
    {
        if (!$mappings) return self::result();
        $groups = [];
        foreach ($mappings as $mapping) {
            $resource = json_decode($mapping['resource'] ?? '', true);
            if (!is_array($resource)) continue;
            try {
                $query = self::queryForResource($resource);
            } catch (\Throwable $e) {
                continue;
            }
            $serverId = (int)$mapping['server_id'];
            $groupKey = hash('sha256', $serverId."\n".json_encode($query));
            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = ['server_id'=>$serverId, 'query'=>$query, 'mappings'=>[]];
            }
            $groups[$groupKey]['mappings'][] = [
                'resource_key'=>(string)$mapping['resource_key'],
                'product_id'=>(int)$mapping['product_id'],
            ];
        }

        $updated = 0;
        $groupsChecked = 0;
        $servers = [];
        foreach ($groups as $group) {
            $serverId = (int)$group['server_id'];
            if (!isset($servers[$serverId])) {
                $servers[$serverId] = Db::name('server')->where('id', $serverId)
                    ->field('id,module,url,username,password,status,upstream_use')->find();
            }
            $server = $servers[$serverId];
            if (!$server || $server['module'] !== 'ipipd' || (int)$server['status'] !== 1 || (int)$server['upstream_use'] !== 0) {
                continue;
            }
            $groupsChecked++;
            try {
                $counts = self::countsForGroup($server, $group['query'], (bool)$force);
                if (!is_array($counts)) continue;
                $updated += self::applyCounts($group['mappings'], $counts);
            } catch (\Throwable $e) {
                error_log('IPIPD stock group sync failed for server #'.$serverId.'; existing stock was retained.');
            }
        }
        return ['groups'=>$groupsChecked, 'products'=>count($mappings), 'updated'=>$updated];
    }

    private static function queryForResource(array $resource)
    {
        foreach (['countryCode','cityCode','businessType','ispType','tag'] as $field) {
            if (!array_key_exists($field, $resource)) throw new \InvalidArgumentException('resource');
        }
        $country = CatalogRules::code($resource['countryCode']);
        $isp = $resource['ispType'];
        if (!in_array($isp, [1,2,'1','2'], true)) throw new \InvalidArgumentException('isp');
        return [
            'countryCode'=>$country,
            'ispType'=>(int)$isp,
            'tag'=>CatalogRules::code($resource['tag']),
        ];
    }

    private static function countsForGroup(array $server, array $query, $force)
    {
        $fingerprint = hash('sha256', rtrim((string)$server['url'], '/')."\n".$server['username']."\n".json_encode($query));
        $cacheKey = 'ipipd_stock_v1_'.$fingerprint;
        $lockKey = 'ipipd_stock_lock_v1_'.$fingerprint;
        if (!$force) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                if (($cached['ok'] ?? false) === true && is_array($cached['counts'] ?? null)) return $cached['counts'];
                if (($cached['ok'] ?? true) === false) return null;
            }
        }
        if (Cache::get($lockKey)) return null;
        Cache::set($lockKey, 1, 20);
        try {
            $client = new ApiClient($server['url'], $server['username'], aes_password_decode($server['password']));
            $counts = CatalogRules::stockCounts((int)$server['id'], $query, $client->available($query));
            Cache::set($cacheKey, ['ok'=>true, 'counts'=>$counts, 'checked_at'=>time()], self::CACHE_SECONDS);
            return $counts;
        } catch (\Throwable $e) {
            Cache::set($cacheKey, ['ok'=>false, 'checked_at'=>time()], self::FAILURE_SECONDS);
            throw $e;
        } finally {
            Cache::delete($lockKey);
        }
    }

    private static function applyCounts(array $mappings, array $counts)
    {
        $updated = 0;
        Db::transaction(function () use ($mappings, $counts, &$updated) {
            foreach ($mappings as $mapping) {
                $key = $mapping['resource_key'];
                $productId = (int)$mapping['product_id'];
                if ($productId < 1) continue;
                // A successful country query that omits this resource means
                // that city/business/tag is no longer sellable. Fail closed.
                $qty = array_key_exists($key, $counts) ? $counts[$key] : 0;
                if (!is_int($qty) || $qty < 0) continue;
                $mappingChanged = Db::name('module_ipipd_product')->where('resource_key', $key)
                    ->where('available_count', '<>', $qty)->update(['available_count'=>$qty]);
                $productChanged = Db::name('product')->where('id', $productId)->where('qty', '<>', $qty)
                    ->update(['qty'=>$qty, 'update_time'=>time()]);
                if ($mappingChanged || $productChanged) $updated++;
            }
        });
        return $updated;
    }

    private static function result()
    {
        return ['groups'=>0, 'products'=>0, 'updated'=>0];
    }
}
