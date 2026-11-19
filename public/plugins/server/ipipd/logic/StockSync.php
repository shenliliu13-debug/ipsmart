<?php
namespace server\ipipd\logic;

use server\ipipd\lib\ApiClient;
use server\ipipd\lib\CatalogRules;
use server\ipipd\lib\ProductGroup;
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
            if ($productId < 1) return self::result();
            // Availability affects fulfillment, not whether a paid order may
            // exist. Keep imported IPIPD products sellable through upstream
            // outages and allow the administrator to retry or manually attach
            // the upstream order later.
            Db::name('product')->where('id',$productId)->update(['stock_control'=>0,'sync_stock'=>0]);
            if (!self::available()) return self::result();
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
        $updated=0;$groupsChecked=0;$servers=[];$queryCache=[];
        foreach($mappings as $mapping) {
            $serverId=(int)$mapping['server_id'];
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
                $resource=json_decode($mapping['resource'] ?? '',true);
                if(!is_array($resource))throw new \DomainException('resource');
                $grouped=ProductGroup::isGrouped($resource);
                $country=CatalogRules::code((string)($resource['countryCode'] ?? ''));
                $city=CatalogRules::code((string)($resource['cityCode'] ?? ''));
                $variants=ProductGroup::variants($resource);
                $stocks=[];
                foreach($variants as &$variant) {
                    $query=self::queryForVariant($country,$city,$variant);
                    $cacheKey=hash('sha256',json_encode([$serverId,$query]));
                    if(!array_key_exists($cacheKey,$queryCache)) {
                        $queryCache[$cacheKey]=self::countsForQuery($server,$query,(bool)$force);
                    }
                    $counts=$queryCache[$cacheKey];
                    $variantKey=$variant['key'];
                    if($variantKey===null) {
                        $variantKey=ProductGroup::variantKey($serverId,$country,$city,
                            $variant['businessType'],$variant['ispType'],$variant['tag']);
                    }
                    $qty=array_key_exists($variantKey,$counts)?$counts[$variantKey]:0;
                    if(!is_int($qty)||$qty<0)throw new \DomainException('stock');
                    $variant['available_count']=$qty;
                    $stocks[]=$qty;
                }
                unset($variant);
                if(!$stocks)throw new \DomainException('empty');
                // A customer buys exactly one route variant, so the native
                // product quantity is the maximum sellable variant stock, not
                // the sum of overlapping city routes.
                $qty=max($stocks);
                $resourceChanged=false;$newResource=null;
                if($grouped) {
                    $resource['variants']=$variants;
                    $newResource=json_encode($resource);
                    $resourceChanged=$newResource!==$mapping['resource'];
                }
                if($resourceChanged) {
                    $mappingChanged=Db::name('module_ipipd_product')->where('resource_key',$mapping['resource_key'])
                        ->update(['available_count'=>$qty,'resource'=>json_encode($resource)]);
                } else {
                    $mappingChanged=Db::name('module_ipipd_product')->where('resource_key',$mapping['resource_key'])
                        ->where('available_count','<>',$qty)->update(['available_count'=>$qty]);
                }
                $productChanged=Db::name('product')->where('id',(int)$mapping['product_id'])->where('qty','<>',$qty)
                    ->update(['qty'=>$qty,'update_time'=>time()]);
                if($mappingChanged||$productChanged)$updated++;
            } catch (\Throwable $e) {
                error_log('IPIPD stock group sync failed for product #'.(int)$mapping['product_id'].'; existing stock was retained.');
            }
        }
        return ['groups'=>$groupsChecked, 'products'=>count($mappings), 'updated'=>$updated];
    }

    private static function queryForVariant($country,$city,array $variant)
    {
        $isp = $variant['ispType'] ?? null;
        if (!in_array($isp, [1,2,'1','2'], true)) throw new \InvalidArgumentException('isp');
        return [
            'cityCode'=>$city,
            'businessType'=>CatalogRules::code((string)($variant['businessType'] ?? '')),
            'ispType'=>(int)$isp,
            'tag'=>CatalogRules::code((string)($variant['tag'] ?? '')),
        ];
    }

    private static function countsForQuery(array $server, array $query, $force)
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

    private static function result()
    {
        return ['groups'=>0, 'products'=>0, 'updated'=>0];
    }
}
