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
    const STATUS_ID = 2;
    const RUN_LOCK = 'ipipd_stock_full_sync_lock_v1';

    private static $tableChecked = false;
    private static $tableExists = false;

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
        return self::refreshAll('定时任务');
    }

    /** Administrator-triggered full refresh. */
    public static function manual()
    {
        if (Cache::get(self::RUN_LOCK)) {
            throw new \DomainException('库存同步正在执行，请稍后刷新状态');
        }
        return self::refreshAll('手动同步');
    }

    private static function refreshAll($source)
    {
        if (Cache::get(self::RUN_LOCK)) return self::result(0, 0, 0, 0, 'running');
        Cache::set(self::RUN_LOCK, 1, 1800);
        try {
            // The status table is shared with the weekly route task. A manual
            // stock sync must initialize it without requiring Baota/Native cron
            // to run once first. Status persistence remains best-effort so a
            // schema permission issue never blocks the actual stock refresh.
            RouteSyncSchema::install();
        } catch (\Throwable $e) {
            error_log('IPIPD stock sync status table initialization failed; stock refresh will continue.');
        }
        $started = time();
        self::markRunning($started, $source);
        try {
            if (!self::available()) {
                $result = self::result(0, 0, 0, 0, 'success', '尚未导入可同步的 IPIPD 商品');
            } else {
                $result = self::refreshMappings(self::mappings(0, 0, self::MAX_PRODUCTS_PER_RUN), true);
            }
            self::markFinished($result, $started);
            return $result;
        } catch (\Throwable $e) {
            error_log('IPIPD scheduled stock sync skipped safely; existing stock was retained.');
            $result = self::result(0, 0, 0, 1, 'failed', '库存同步失败，原有库存已保留');
            self::markFinished($result, $started);
            return $result;
        } finally {
            Cache::delete(self::RUN_LOCK);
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
        if (!$mappings) return self::result(0, 0, 0, 0, 'success', '暂无可同步的 IPIPD 商品');
        $updated=0;$groupsChecked=0;$servers=[];$queryCache=[];$failures=0;
        foreach($mappings as $mapping) {
            $serverId=(int)$mapping['server_id'];
            if (!isset($servers[$serverId])) {
                $servers[$serverId] = Db::name('server')->where('id', $serverId)
                    ->field('id,module,url,username,password,status,upstream_use')->find();
            }
            $server = $servers[$serverId];
            if (!$server || $server['module'] !== 'ipipd' || (int)$server['status'] !== 1 || (int)$server['upstream_use'] !== 0) {
                $failures++;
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
                    // A cached request failure or a concurrent refresh returns
                    // null. It is not an authoritative empty inventory result.
                    if (!is_array($counts)) throw new \RuntimeException('Stock temporarily unavailable');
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
                $failures++;
                error_log('IPIPD stock group sync failed for product #'.(int)$mapping['product_id'].'; existing stock was retained.');
            }
        }
        $products=count($mappings);
        $state=$failures>0 ? ($failures>=$products ? 'failed' : 'partial') : 'success';
        $message=$state==='success'
            ? '库存同步完成，检查 '.$products.' 个商品，更新 '.$updated.' 个'
            : '库存同步部分完成，检查 '.$products.' 个商品，更新 '.$updated.' 个，失败 '.$failures.' 个';
        return self::result($groupsChecked, $products, $updated, $failures, $state, $message);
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

    private static function result($groups=0, $products=0, $updated=0, $failures=0, $state='success', $message='')
    {
        return [
            'groups'=>(int)$groups,
            'products'=>(int)$products,
            'updated'=>(int)$updated,
            'failures'=>(int)$failures,
            'state'=>$state,
            'message'=>$message,
        ];
    }

    private static function markRunning($startedAt, $source)
    {
        try {
            $values=[
                'state'=>'running',
                'last_started_at'=>(int)$startedAt,
                'added_count'=>0,
                'pending_count'=>0,
                'scanned_product_count'=>0,
                'request_count'=>0,
                'error_code'=>'',
                'message'=>$source.'：正在同步库存',
                'updated_at'=>(int)$startedAt,
            ];
            $row=Db::name('module_ipipd_route_sync')->where('id',self::STATUS_ID)->find();
            if ($row) {
                Db::name('module_ipipd_route_sync')->where('id',self::STATUS_ID)->update($values);
                Db::name('module_ipipd_route_sync')->where('id',self::STATUS_ID)->inc('run_count')->update();
            } else {
                Db::name('module_ipipd_route_sync')->insert($values+[
                    'id'=>self::STATUS_ID,
                    'last_finished_at'=>0,
                    'last_success_at'=>0,
                    'run_count'=>1,
                ]);
            }
        } catch (\Throwable $ignored) {
            // Status persistence must never block the actual stock refresh.
        }
    }

    private static function markFinished(array $result, $startedAt)
    {
        try {
            $finishedAt=time();
            $state=(string)($result['state'] ?? 'failed');
            $values=[
                'state'=>$state,
                'last_finished_at'=>$finishedAt,
                'added_count'=>(int)($result['updated'] ?? 0),
                'pending_count'=>(int)($result['failures'] ?? 0),
                'scanned_product_count'=>(int)($result['products'] ?? 0),
                'request_count'=>(int)($result['groups'] ?? 0),
                'error_code'=>$state==='success'?'':strtoupper($state),
                'message'=>self::limitMessage((string)($result['message'] ?? '库存同步完成')),
                'updated_at'=>$finishedAt,
            ];
            if ($state==='success') $values['last_success_at']=$finishedAt;
            $row=Db::name('module_ipipd_route_sync')->where('id',self::STATUS_ID)->find();
            if ($row) {
                Db::name('module_ipipd_route_sync')->where('id',self::STATUS_ID)->update($values);
            } else {
                Db::name('module_ipipd_route_sync')->insert($values+[
                    'id'=>self::STATUS_ID,
                    'last_started_at'=>(int)$startedAt,
                    'last_success_at'=>$state==='success'?$finishedAt:0,
                    'run_count'=>1,
                ]);
            }
        } catch (\Throwable $ignored) {
            // Status persistence must never block the actual stock refresh.
        }
    }

    private static function limitMessage($message)
    {
        return function_exists('mb_substr')
            ? mb_substr($message,0,500,'UTF-8')
            : substr($message,0,1500);
    }
}
