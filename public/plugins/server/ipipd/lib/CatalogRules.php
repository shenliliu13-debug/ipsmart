<?php
namespace server\ipipd\lib;

class CatalogRules
{
    public static function code($value)
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $value)) {
            throw new \InvalidArgumentException('地区、业务或标签代码格式不正确');
        }
        return $value;
    }
    public static function query(array $input)
    {
        $country = $input['countryCode'] ?? ''; $city = $input['cityCode'] ?? '';
        if (($country === '') === ($city === '')) { throw new \InvalidArgumentException('国家代码和城市代码必须且只能填写一个'); }
        $isp = $input['ispType'] ?? null;
        if (!in_array($isp, [1,2,'1','2'], true)) { throw new \InvalidArgumentException('首版请选择广播 ISP(1) 或原生 ISP(2)'); }
        $query = ['ispType'=>(int)$isp, 'tag'=>self::code($input['tag'] ?? '')];
        $query[$city !== '' ? 'cityCode' : 'countryCode'] = self::code($city !== '' ? $city : $country);
        if (($input['businessType'] ?? '') !== '') { $query['businessType'] = self::code($input['businessType']); }
        return $query;
    }
    public static function name($value)
    {
        if (!is_string($value) || trim($value)==='' || strlen($value)>240 || !preg_match('//u', $value) ||
            preg_match('/[<>\x00-\x1f\x7f]/', $value) || preg_match_all('/./us',trim($value))>100) {
            throw new \InvalidArgumentException('商品名称需为 1–100 个字符且不超过 240 字节的纯文本，不能含 HTML');
        }
        return trim($value);
    }
    public static function prices(array $input)
    {
        if (!array_key_exists(30, $input)) { throw new \InvalidArgumentException('必须设置 30 天零售价'); }
        $prices = [];
        foreach ($input as $days=>$value) {
            if (!in_array((string)$days, ['30','60','90'], true) || !is_string($value) ||
                !preg_match('/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,2})?$/D', $value)) {
                throw new \InvalidArgumentException('价格须为 30/60/90 天对应的正数字符串，最多两位小数');
            }
            $parts = explode('.', $value);
            $cents = (int)$parts[0]*100 + (int)str_pad($parts[1] ?? '', 2, '0');
            if ($cents <= 0) { throw new \InvalidArgumentException('零售价必须大于 0'); }
            $prices[$days] = $parts[0].'.'.str_pad($parts[1] ?? '', 2, '0');
        }
        ksort($prices); return $prices;
    }
    public static function upstreamPrice($value)
    {
        if (!is_int($value) && !is_float($value) &&
            !(is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,4})?$/D', $value))) {
            throw new \DomainException('上游线路价格缺失或格式异常');
        }
        $number = (float)$value;
        if (!is_finite($number) || $number <= 0 || $number > 999999.99) {
            throw new \DomainException('上游线路价格必须大于 0 且不超过 999999.99');
        }
        return number_format(round($number, 2, PHP_ROUND_HALF_UP), 2, '.', '');
    }
    public static function salePrice($value)
    {
        if (!is_int($value) && !is_float($value) &&
            !(is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,2})?$/D', $value))) {
            throw new \DomainException('销售价格格式异常，请填写最多两位小数的金额');
        }
        $number = (float)$value;
        if (!is_finite($number) || $number <= 0 || $number > 999999.99) {
            throw new \DomainException('销售价格必须大于 0 且不超过 999999.99');
        }
        return number_format(round($number, 2, PHP_ROUND_HALF_UP), 2, '.', '');
    }
    public static function currency($value)
    {
        if (!is_string($value) || !preg_match('/^[A-Z]{3}$/D', $value)) {
            throw new \DomainException('上游线路币种缺失或格式异常');
        }
        return $value;
    }
    public static function rows($serverId, array $query, array $rows)
    {
        $query = self::query($query); $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { throw new \DomainException('上游目录项格式异常'); }
            $country = self::code($row['countryCode'] ?? '');
            $city = self::code($row['cityCode'] ?? '');
            $business = self::code($row['businessType'] ?? '');
            if ((isset($query['countryCode']) && $country !== $query['countryCode']) ||
                (isset($query['cityCode']) && $city !== $query['cityCode']) ||
                (isset($query['businessType']) && $business !== $query['businessType'])) {
                throw new \DomainException('上游目录与查询条件不匹配，已停止导入');
            }
            if (!isset($row['availableCount']) || !is_int($row['availableCount']) || $row['availableCount']<0 || $row['availableCount']>2147483647) {
                throw new \DomainException('上游库存缺失或格式异常');
            }
            if (isset($row['active']) && !is_bool($row['active'])) { throw new \DomainException('上游目录 active 格式异常'); }
            if (($row['active'] ?? true) === false || $row['availableCount'] === 0) { continue; }
            $resource = ['countryCode'=>$country, 'cityCode'=>$city, 'businessType'=>$business,
                'ispType'=>$query['ispType'], 'tag'=>$query['tag']];
            // Country is validated but city is the upstream identity; never use display names.
            $key = ProductGroup::variantKey($serverId,$country,$city,$business,$query['ispType'],$query['tag']);
            if (isset($result[$key])) { throw new \DomainException('上游返回重复资源，已停止导入'); }
            $name = self::name('IPIPD '.$country.' '.$city.' '.$business);
            $cityName=CatalogDirectory::label($row['name'] ?? ($row['nameEn'] ?? ''),$city);
            $result[$key] = ['key'=>$key, 'group_key'=>ProductGroup::key($serverId,$country,$city),
                'name'=>$name, 'city_name'=>$cityName, 'resource'=>$resource, 'available_count'=>$row['availableCount']];
        }
        return array_values($result);
    }

    /**
     * Return every matching resource key, including sold-out rows. Stock sync
     * must be able to set a native product quantity back to zero.
     */
    public static function stockCounts($serverId, array $query, array $rows)
    {
        $query = self::query($query);
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) throw new \DomainException('上游目录项格式异常');
            $country = self::code($row['countryCode'] ?? '');
            $city = self::code($row['cityCode'] ?? '');
            $business = self::code($row['businessType'] ?? '');
            if ((isset($query['countryCode']) && $country !== $query['countryCode']) ||
                (isset($query['cityCode']) && $city !== $query['cityCode']) ||
                (isset($query['businessType']) && $business !== $query['businessType'])) {
                throw new \DomainException('上游目录与查询条件不匹配，已停止库存同步');
            }
            if (!isset($row['availableCount']) || !is_int($row['availableCount']) ||
                $row['availableCount'] < 0 || $row['availableCount'] > 2147483647) {
                throw new \DomainException('上游库存缺失或格式异常');
            }
            if (isset($row['active']) && !is_bool($row['active'])) {
                throw new \DomainException('上游目录 active 格式异常');
            }
            $key = ProductGroup::variantKey($serverId,$country,$city,$business,$query['ispType'],$query['tag']);
            if (array_key_exists($key, $result)) throw new \DomainException('上游返回重复资源，已停止库存同步');
            $result[$key] = (($row['active'] ?? true) === false) ? 0 : $row['availableCount'];
        }
        return $result;
    }
}
