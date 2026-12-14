<?php
namespace server\ipipd\logic;

use server\ipipd\lib\LineOptions;
use think\facade\Cache;

/** Reuse the options cache. Refresh only the selected route on a late checkout. */
final class NetworkStock
{
    public static function key(array $mapping, array $product): string
    {
        return 'ipipd_options_v2_'.hash('sha256', json_encode([
            $mapping['server_id'], $mapping['product_id'], $mapping['resource'],
            $product['update_time'] ?? '', $product['price']
        ]));
    }

    public static function check(array $mapping, array $product, array $resource, string $variant,
        string $tag, string $cidr, int $qty): void
    {
        $key = self::key($mapping, $product);
        $isp = (int)$resource['ispType'];
        try {
            $types = Cache::get($key);
            $options = [];
            if (is_array($types)) {
                foreach ($types as $type) {
                    if ((int)$type['isp_type'] === $isp) $options = $type['options'];
                }
            } else {
                $lineKey = $key.'_'.$isp.'_'.$variant;
                $options = Cache::get($lineKey);
                if (!is_array($options)) {
                    $client = ServerProvider::client($mapping['server_id']);
                    $options = $variant === '' ? LineOptions::forResource($client, $resource)
                        : LineOptions::forVariant($client, $resource);
                    foreach ($options as &$option) $option['variant_key'] = $variant;
                    unset($option);
                    Cache::set($lineKey, $options, 30);
                }
            }
        } catch (\Throwable $e) {
            throw new \DomainException('暂时无法核实指定网段，请重试或选择随机分配');
        }
        self::validate($options, $variant, $tag, $cidr, $qty);
    }

    public static function validate(array $options, string $variant, string $tag, string $cidr, int $qty): void
    {
        foreach ($options as $option) {
            if (($option['variant_key'] ?? '') !== $variant || $option['tag'] !== $tag) continue;
            foreach ($option['cidrs'] as $network) {
                if ($network['cidr'] !== $cidr) continue;
                $available = min($option['available_count'], $network['available_count']);
                if ($qty > $available) throw new \DomainException('库存不足，当前网段仅剩 '.$available.' 个');
                return;
            }
        }
        throw new \DomainException('指定网段已不可用，请重新选择');
    }
}
