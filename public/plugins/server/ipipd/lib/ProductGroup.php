<?php
namespace server\ipipd\lib;

/** Normalized city-level IPIPD product group and its selectable variants. */
final class ProductGroup
{
    public static function key($serverId, $countryCode, $cityCode)
    {
        return hash('sha256', json_encode([
            (int)$serverId,
            CatalogRules::code((string)$countryCode),
            CatalogRules::code((string)$cityCode),
        ]));
    }

    public static function variantKey($serverId, $countryCode, $cityCode, $businessType, $ispType, $tag)
    {
        if (!in_array($ispType, [1, 2, '1', '2'], true)) {
            throw new \DomainException('IP 类型格式异常');
        }
        // Keep the historical variant identity stable. Existing product
        // mappings and paid orders were stored without countryCode in the
        // hash input, while cityCode already contains the upstream's unique
        // geographic identity.
        return hash('sha256', json_encode([
            (int)$serverId,
            CatalogRules::code((string)$cityCode),
            CatalogRules::code((string)$businessType),
            (int)$ispType,
            CatalogRules::code((string)$tag),
        ]));
    }

    public static function isGrouped(array $resource)
    {
        return isset($resource['variants']) && is_array($resource['variants']) && $resource['variants'] !== [];
    }

    public static function variants(array $resource)
    {
        if (!self::isGrouped($resource)) {
            foreach (['countryCode', 'cityCode', 'businessType', 'ispType', 'tag'] as $field) {
                if (!array_key_exists($field, $resource)) throw new \DomainException('商品资源缺少线路条件');
            }
            return [[
                'businessType'=>CatalogRules::code((string)$resource['businessType']),
                'ispType'=>in_array($resource['ispType'], [1, 2, '1', '2'], true) ? (int)$resource['ispType'] : null,
                'tag'=>CatalogRules::code((string)$resource['tag']),
            ]];
        }
        foreach (['countryCode', 'cityCode'] as $field) {
            if (!array_key_exists($field, $resource)) throw new \DomainException('商品组资源缺少地区条件');
        }
        $result = [];$seen=[];
        foreach ($resource['variants'] as $variant) {
            if (!is_array($variant)) throw new \DomainException('商品线路配置格式异常');
            $isp = $variant['ispType'] ?? null;
            if (!in_array($isp, [1, 2, '1', '2'], true)) throw new \DomainException('商品线路 IP 类型异常');
            $key = $variant['key'] ?? null;
            if ($key !== null && (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key))) {
                throw new \DomainException('商品线路标识异常');
            }
            if($key===null)throw new \DomainException('商品线路缺少稳定标识');
            if(isset($seen[$key]))throw new \DomainException('商品线路配置重复');
            $seen[$key]=true;
            $result[] = [
                'key'=>$key,
                'businessType'=>CatalogRules::code((string)($variant['businessType'] ?? '')),
                'ispType'=>(int)$isp,
                'tag'=>CatalogRules::code((string)($variant['tag'] ?? '')),
                'upstream_cost'=>CatalogRules::upstreamPrice($variant['upstream_cost'] ?? null),
                'available_count'=>self::stock($variant['available_count'] ?? null),
            ];
        }
        if (!$result) throw new \DomainException('商品线路配置为空');
        return $result;
    }

    public static function variant(array $resource, $variantKey)
    {
        if (!is_string($variantKey) || !preg_match('/^[a-f0-9]{64}$/D', $variantKey)) {
            throw new \DomainException('所选线路标识无效');
        }
        foreach (self::variants($resource) as $variant) {
            if (($variant['key'] ?? '') === $variantKey) return $variant;
        }
        throw new \DomainException('所选线路不属于当前商品');
    }

    public static function resourceForVariant(array $resource, array $variant)
    {
        return [
            'countryCode'=>CatalogRules::code((string)$resource['countryCode']),
            'cityCode'=>CatalogRules::code((string)$resource['cityCode']),
            'businessType'=>$variant['businessType'],
            'ispType'=>(int)$variant['ispType'],
            'tag'=>$variant['tag'],
        ];
    }

    public static function maxCost(array $variants)
    {
        $cost = null;
        foreach ($variants as $variant) {
            if (!is_array($variant)) throw new \DomainException('商品线路配置格式异常');
            $current = CatalogRules::upstreamPrice($variant['upstream_cost'] ?? null);
            if ($cost === null || bccomp($current, $cost, 2) > 0) $cost = $current;
        }
        if ($cost === null) throw new \DomainException('商品线路成本为空');
        return $cost;
    }

    public static function price($mode, $value, array $variants)
    {
        $cost = self::maxCost($variants);
        if ($mode === 'profit_percent') {
            $percent = self::percent($value);
            $factor = bcadd('1', bcdiv($percent, '100', 8), 8);
            $sale = bcmul($cost, $factor, 8);
            $sale = self::ceilMoney($sale);
        } elseif ($mode === 'fixed') {
            $sale = CatalogRules::salePrice($value);
            if (bccomp($sale, $cost, 2) < 0) {
                throw new \DomainException('固定价格不得低于商品组内最高的上游成本');
            }
        } else {
            throw new \DomainException('请选择利润比例或固定价格');
        }
        return [
            'mode'=>$mode,
            'value'=>$mode === 'profit_percent' ? self::percent($value) : $sale,
            'sale_price'=>$sale,
            'cost_basis'=>$cost,
        ];
    }

    public static function pricing(array $resource)
    {
        $pricing = $resource['pricing'] ?? null;
        if (!is_array($pricing) || !in_array($pricing['mode'] ?? null, ['profit_percent', 'fixed'], true) ||
            !isset($pricing['sale_price'])) {
            throw new \DomainException('商品组计价规则缺失');
        }
        $recalculated = self::price($pricing['mode'], $pricing['value'] ?? null, self::variants($resource));
        if (CatalogRules::salePrice($pricing['sale_price']) !== $recalculated['sale_price']) {
            throw new \DomainException('商品组售价与当前路线成本不一致，请重新确认价格');
        }
        return $recalculated;
    }

    private static function percent($value)
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \DomainException('利润比例格式异常');
        }
        $raw = trim((string)$value);
        if (!preg_match('/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,2})?$/D', $raw)) {
            throw new \DomainException('利润比例必须为 0 或最多两位小数的正数');
        }
        $number = (float)$raw;
        if (!is_finite($number) || $number < 0 || $number > 999999) {
            throw new \DomainException('利润比例需在 0–999999% 之间');
        }
        $parts = explode('.', $raw);
        return $parts[0].'.'.str_pad($parts[1] ?? '', 2, '0');
    }

    private static function stock($value)
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^[0-9]+$/D', $value))) {
            throw new \DomainException('商品线路库存格式异常');
        }
        $value = (int)$value;
        if ($value < 0 || $value > 2147483647) throw new \DomainException('商品线路库存超出范围');
        return $value;
    }

    private static function ceilMoney($value)
    {
        $scaled = bcmul($value, '100', 8);
        $whole = bcdiv($scaled, '1', 0);
        if (bccomp($scaled, $whole, 8) !== 0) $whole = bcadd($whole, '1', 0);
        $money = bcdiv($whole, '100', 2);
        if (bccomp($money, '999999.99', 2) > 0) throw new \DomainException('商品组销售价格超出允许范围');
        return $money;
    }
}
