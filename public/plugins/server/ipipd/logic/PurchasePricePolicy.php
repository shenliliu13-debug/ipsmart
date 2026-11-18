<?php
namespace server\ipipd\logic;

use server\ipipd\lib\CatalogRules;

/**
 * Freeze the upstream cost floor for an order while allowing native discounts
 * that leave enough revenue to cover procurement and the configured margin.
 */
final class PurchasePricePolicy
{
    const VERSION = 'ipipd-price-floor-v1';
    const MIN_PROFIT_ENV = 'IPIPD_MIN_PROFIT_PERCENT';

    const ADJUSTMENT_TYPES = [
        'manual',
        'addon_promo_code',
        'addon_idcsmart_promo_code',
        'addon_idcsmart_client_level',
        'addon_coin_coupon',
        'event_promotion',
        'addon_idcsmart_event_promotion',
    ];

    public static function costForOrder(array $mapping, $days, $fallbackPrice, $variantKey='')
    {
        if(is_string($variantKey) && preg_match('/^[a-f0-9]{64}$/D',$variantKey)) {
            $resource=$mapping['resource'] ?? null;
            if(is_string($resource))$resource=json_decode($resource,true);
            if(is_array($resource)&&isset($resource['variants'])&&is_array($resource['variants'])) {
                foreach($resource['variants'] as $variant) {
                    if(!is_array($variant)||($variant['key'] ?? null)!==$variantKey)continue;
                    if(!array_key_exists('upstream_cost',$variant))break;
                    return CatalogRules::upstreamPrice($variant['upstream_cost']);
                }
                throw new \DomainException('采购线路成本缺失，禁止自动采购');
            }
        }
        $prices = $mapping['prices'] ?? null;
        if (is_string($prices)) {
            $prices = json_decode($prices, true);
        }
        if (is_array($prices) && array_key_exists((string)$days, $prices)) {
            return CatalogRules::upstreamPrice($prices[(string)$days]);
        }
        if (is_array($prices) && array_key_exists((int)$days, $prices)) {
            return CatalogRules::upstreamPrice($prices[(int)$days]);
        }
        // Legacy mappings without an import-time cost may still be sold at the
        // frozen retail price, but no discount can be proven safe.
        return CatalogRules::upstreamPrice($fallbackPrice);
    }

    public static function minimumForSnapshot(array $data, array $mapping, $days, $fallbackPrice)
    {
        if (($data['pricing_policy'] ?? null) === self::VERSION &&
            isset($data['minimum_net']) && self::isMoney($data['minimum_net'])) {
            return self::money($data['minimum_net']);
        }
        $cost = isset($data['upstream_cost']) && self::isMoney($data['upstream_cost'])
            ? self::money($data['upstream_cost'])
            : self::costForOrder($mapping, $days, $fallbackPrice);
        return self::minimumNet($cost);
    }

    public static function minimumNet($cost)
    {
        $cost = self::money($cost);
        $percent = self::minimumProfitPercent();
        if (bccomp($percent, '0.00', 2) === 0) {
            return $cost;
        }
        $factor = bcadd('1', bcdiv($percent, '100', 8), 8);
        return self::ceilMoney(bcmul($cost, $factor, 8));
    }

    public static function minimumProfitPercent()
    {
        $raw = getenv(self::MIN_PROFIT_ENV);
        if ($raw === false || trim((string)$raw) === '') {
            return '0.00';
        }
        $raw = trim((string)$raw);
        if (!preg_match('/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,2})?$/D', $raw)) {
            throw new \DomainException('IPIPD 最低利润率配置无效，必须为 0 或最多两位小数的正数');
        }
        $parts = explode('.', $raw);
        return $parts[0].'.'.str_pad($parts[1] ?? '', 2, '0');
    }

    public static function isAdjustmentType($type)
    {
        return is_string($type) && in_array($type, self::ADJUSTMENT_TYPES, true);
    }

    public static function amount($value)
    {
        if (!is_string($value) ||
            !preg_match('/^-?(0|[1-9][0-9]{0,8})(\.[0-9]{1,2})?$/D', $value)) {
            throw new \DomainException('订单子项金额格式异常，禁止自动采购');
        }
        $negative = substr($value, 0, 1) === '-';
        $unsigned = $negative ? substr($value, 1) : $value;
        $parts = explode('.', $unsigned);
        $whole = ltrim($parts[0], '0');
        $whole = $whole === '' ? '0' : $whole;
        $formatted = $whole.'.'.str_pad($parts[1] ?? '', 2, '0');
        return $negative && $formatted !== '0.00' ? '-'.$formatted : $formatted;
    }

    private static function isMoney($value)
    {
        return (is_string($value) || is_int($value) || is_float($value)) &&
            preg_match('/^(0|[1-9][0-9]{0,8})(\.[0-9]{1,4})?$/D', (string)$value);
    }

    private static function money($value)
    {
        if (!self::isMoney($value)) {
            throw new \DomainException('采购成本或最低利润金额格式异常');
        }
        $number = (float)$value;
        if (!is_finite($number) || $number <= 0 || $number > 999999999.99) {
            throw new \DomainException('采购成本或最低利润金额超出范围');
        }
        return number_format(round($number, 2, PHP_ROUND_HALF_UP), 2, '.', '');
    }

    private static function ceilMoney($value)
    {
        $scaled = bcmul($value, '100', 8);
        $whole = bcdiv($scaled, '1', 0);
        if (bccomp($scaled, $whole, 8) !== 0) {
            $whole = bcadd($whole, '1', 0);
        }
        return bcdiv($whole, '100', 2);
    }
}
