<?php
namespace server\ipipd\lib;
class RenewalRules
{
    // Upstream semantics relayed by the operator on 2026-09-16. Freeze in new renewal intents.
    const FIELD_POLICY='ipipd-manual-defaults-20260916';
    public static function instance(array $s,$i,$expiry)
    {
        $defaults=($s['field_policy']??null)===self::FIELD_POLICY;
        if(!in_array($s['resource']['ispType']??null,[1,2],true))throw new \UnexpectedValueException('原购买快照缺少有效线路类型');
        if (!is_array($i) || ($i['proxyId']??null)!==$s['proxy_id'] || ($i['status']??null)!==2 ||
            (array_key_exists('autoRenew',$i) ? $i['autoRenew']!==false : !$defaults)) {
            throw new \UnexpectedValueException('上游实例或自动续费状态未明确关闭，禁止自动扣款续费');
        }
        foreach(['countryCode','cityCode','ispType'] as $field) {
            // Missing ISP is taken ONLY from the original server-side purchase snapshot.
            // Explicit null, conflicting values and invalid frozen ISP remain errors.
            if($field==='ispType' && $defaults && !array_key_exists($field,$i) && in_array($s['resource'][$field]??null,[1,2],true))continue;
            if (($i[$field]??null)!==$s['resource'][$field]) throw new \UnexpectedValueException('续费实例地区或线路不匹配');
        }
        if (($i['ip']??null)!==$s['ip'] || ($i['port']??null)!==$s['port']) throw new \UnexpectedValueException('续费实例连接信息发生变化，需核实');
        $millis=$i['expiresAt']??null;
        if ((!is_string($millis) && !is_int($millis)) || !preg_match('/^[1-9][0-9]{12}$/D',(string)$millis) || (int)floor((int)$millis/1000)!==$expiry) {
            throw new \UnexpectedValueException('续费到期时间不符合冻结快照');
        }
    }
    public static function outcome(array $s,$result,$external,$number)
    {
        if ($result===null) return 'uncertain';
        $o=$result['order']??null;
        if (!is_array($o) || ($o['externalOrderNo']??null)!==$external || ($number!=='' && ($o['orderNo']??null)!==$number) ||
            ($o['type']??null)!==2 || ($o['quantity']??null)!==1 || ($o['days']??null)!==$s['days'] || ($o['currency']??null)!==$s['currency']) {
            throw new \UnexpectedValueException('续费订单身份不匹配');
        }
        PurchaseApi::identifier($o['orderNo']??null);
        if (in_array($o['status']??null,[0,1,2],true)) return 'processing';
        if (in_array($o['status']??null,[4,5],true)) return 'failed_confirmed';
        if (($o['status']??null)!==3 || !is_array($o['instances']??null) || count($o['instances'])!==1 || ($o['instances'][0]['proxyId']??null)!==$s['proxy_id']) {
            throw new \UnexpectedValueException('续费订单未能确认单实例成功');
        }
        self::instance($s,$result['instance']??null,$s['expected_expiry']);
        return 'delivered';
    }
}
