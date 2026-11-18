<?php
namespace server\ipipd\lib;

/** Read-only line and CIDR choices for one imported IPIPD city product. */
class LineOptions
{
    private static $testResolver;

    public static function setTestResolver(?callable $resolver = null)
    {
        if (getenv('IPIPD_LOCAL_MYSQL_TEST') !== '1') {
            throw new \LogicException('Line resolver override is restricted to the isolated MySQL fixture');
        }
        self::$testResolver = $resolver;
    }

    public static function forResource(ApiClient $client, array $resource)
    {
        foreach (['countryCode','cityCode','businessType','ispType'] as $field) {
            if (!array_key_exists($field, $resource)) throw new \DomainException('IPIPD 商品资源缺少线路条件');
        }
        $tags = $client->tags(); $result = [];
        foreach ($tags as $tag) {
            if (!is_array($tag)) throw new \DomainException('IPIPD 标签响应格式异常');
            $code = CatalogRules::code($tag['code'] ?? '');
            $label = self::label($tag['name'] ?? ($tag['description'] ?? ''), $code);
            $page = $client->lines(['countryCode'=>$resource['countryCode'],'cityCode'=>$resource['cityCode'],
                'businessType'=>$resource['businessType'],'ispType'=>$resource['ispType'],'tag'=>$code,'current'=>0,'size'=>100]);
            foreach ($page['records'] as $line) {
                if (!is_array($line)) throw new \DomainException('IPIPD 线路记录格式异常');
                if (($line['countryCode'] ?? null) !== $resource['countryCode'] ||
                    ($line['cityCode'] ?? null) !== $resource['cityCode'] ||
                    (array_key_exists('businessTypeCode', $line) &&
                        $line['businessTypeCode'] !== $resource['businessType']) ||
                    (int)($line['ispType'] ?? 0) !== (int)$resource['ispType'] ||
                    (array_key_exists('tag', $line) && $line['tag'] !== $code)) continue;
                $active = $line['active'] ?? true;
                $quantity = $line['quantity'] ?? null;
                if (!is_bool($active) || !is_int($quantity) || $quantity < 0 || $quantity > 2147483647) {
                    throw new \DomainException('IPIPD 线路库存格式异常');
                }
                if (!$active || $quantity === 0) continue;
                $cidrs = self::cidrs($line['cidrs'] ?? []);
                $key = $code.'|'.self::identifier($line['id'] ?? '');
                if (isset($result[$key])) throw new \DomainException('IPIPD 返回重复线路');
                $result[$key] = ['tag'=>$code, 'tag_name'=>$label, 'line_id'=>self::identifier($line['id'] ?? ''),
                    'line_name'=>self::label($line['name'] ?? ($line['lineName'] ?? ''), $label),
                    'available_count'=>$quantity, 'cidrs'=>$cidrs];
            }
        }
        if (!$result) throw new \DomainException('当前商品没有可用线路');
        return array_values($result);
    }

    /** Read the exact business/ISP/tag variant stored by a merged city product. */
    public static function forVariant(ApiClient $client, array $resource)
    {
        foreach (['countryCode','cityCode','businessType','ispType','tag'] as $field) {
            if (!array_key_exists($field, $resource)) throw new \DomainException('IPIPD 商品线路缺少条件');
        }
        $tag=CatalogRules::code((string)$resource['tag']);
        $tags=$client->tags();$label=$tag;
        foreach($tags as $item) {
            if(!is_array($item))continue;
            $code=CatalogRules::code($item['code'] ?? '');
            if($code===$tag) {
                $label=self::label($item['name'] ?? ($item['description'] ?? ''),$tag);
                break;
            }
        }
        $page=$client->lines([
            'countryCode'=>$resource['countryCode'],
            'cityCode'=>$resource['cityCode'],
            'businessType'=>$resource['businessType'],
            'ispType'=>(int)$resource['ispType'],
            'tag'=>$tag,
            'current'=>0,
            'size'=>100,
        ]);
        if(!is_array($page['records'] ?? null))throw new \DomainException('IPIPD 线路记录格式异常');
        $result=[];
        foreach($page['records'] as $line) {
            if(!is_array($line))throw new \DomainException('IPIPD 线路记录格式异常');
            $lineBusiness=array_key_exists('businessTypeCode',$line)?$line['businessTypeCode']:($line['businessType'] ?? $resource['businessType']);
            if(($line['countryCode'] ?? null)!==$resource['countryCode'] ||
                ($line['cityCode'] ?? null)!==$resource['cityCode'] ||
                $lineBusiness!==$resource['businessType'] ||
                (int)($line['ispType'] ?? 0)!==(int)$resource['ispType'] ||
                (($line['tag'] ?? $tag)!==$tag))continue;
            $active=$line['active'] ?? true;$quantity=$line['quantity'] ?? null;
            if(!is_bool($active)||!is_int($quantity)||$quantity<0||$quantity>2147483647) {
                throw new \DomainException('IPIPD 线路库存格式异常');
            }
            if(!$active||$quantity===0)continue;
            $key=$tag.'|'.self::identifier($line['id'] ?? '');
            if(isset($result[$key]))throw new \DomainException('IPIPD 返回重复线路');
            $result[$key]=[
                'tag'=>$tag,
                'tag_name'=>$label,
                'line_id'=>self::identifier($line['id'] ?? ''),
                'line_name'=>self::label($line['name'] ?? ($line['lineName'] ?? ''),$label),
                'available_count'=>$quantity,
                'cidrs'=>self::cidrs($line['cidrs'] ?? []),
            ];
        }
        return array_values($result);
    }

    public static function selected(ApiClient $client, array $resource, $tag, $cidr='')
    {
        if (self::$testResolver !== null) {
            return call_user_func(self::$testResolver, $client, $resource, $tag, $cidr);
        }
        $tag = CatalogRules::code($tag);
        if (!is_string($cidr)) throw new \InvalidArgumentException('网段参数无效');
        $cidr = trim($cidr);
        $options = self::forResource($client, $resource);
        $resourceLineId = null;
        if (array_key_exists('line_id', $resource) && $resource['line_id'] !== null && $resource['line_id'] !== '') {
            $resourceLineId = self::identifier($resource['line_id']);
        }
        foreach ($options as $option) {
            if ($option['tag'] !== $tag) continue;
            if ($resourceLineId !== null && $option['line_id'] !== $resourceLineId) continue;
            if ($cidr === '') return ['tag'=>$option['tag'], 'line_id'=>$option['line_id'], 'cidr'=>''];
            foreach ($option['cidrs'] as $network) if ($network['cidr'] === $cidr) {
                return ['tag'=>$option['tag'], 'line_id'=>$option['line_id'], 'cidr'=>$network['cidr']];
            }
            throw new \DomainException('所选网段已无库存，请重新选择');
        }
        throw new \DomainException('所选线路已无库存，请重新选择');
    }

    private static function cidrs($values)
    {
        if ($values === null) return [];
        if (!is_array($values)) throw new \DomainException('IPIPD 网段列表格式异常');
        $result = [];
        foreach ($values as $network) {
            if (!is_array($network) || !is_string($network['cidr'] ?? null) ||
                !preg_match('/^(?:[0-9]{1,3}\.){3}[0-9]{1,3}\/[0-9]{1,2}$/D', $network['cidr']) ||
                !filter_var(substr($network['cidr'], 0, strrpos($network['cidr'], '/')), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
                !is_int($network['availableCount'] ?? null) || $network['availableCount'] < 0 || $network['availableCount'] > 2147483647) {
                throw new \DomainException('IPIPD 网段格式异常');
            }
            [$ip,$prefix]=explode('/', $network['cidr'], 2);
            if ((int)$prefix > 32 || $network['availableCount'] === 0) continue;
            $result[] = ['cidr'=>$network['cidr'], 'available_count'=>$network['availableCount']];
        }
        return $result;
    }

    private static function identifier($value)
    {
        if (!is_string($value) && !is_int($value)) throw new \DomainException('IPIPD 线路 ID 格式异常');
        $value = (string)$value;
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,96}$/D', $value)) throw new \DomainException('IPIPD 线路 ID 格式异常');
        return $value;
    }

    private static function label($value, $fallback)
    {
        if (!is_string($value) || trim($value)==='' || strlen($value)>240 || !preg_match('//u',$value) ||
            preg_match('/[<>\x00-\x1f\x7f]/',$value)) return $fallback;
        return trim($value);
    }
}
