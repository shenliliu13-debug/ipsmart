<?php
namespace server\ipipd\lib;

/** Single-instance manual renewal. The POST write is never retried here. */
class RenewalApi extends PurchaseApi implements RenewalGateway
{
    public function preflight(array $s)
    {
        $account=$this->accountInfo();
        if ($account['status']!=='ACTIVE' || $account['currency']!==$s['currency']) { throw new \DomainException('上游账户状态或默认币种不匹配，未创建续费账单或提交续费'); }
        $instance=$this->instance($s['proxy_id']);
        RenewalRules::instance($s,$instance,$s['before_expiry']);
    }
    public function renew(array $s,$external)
    {
        if (!$this->canSubmit()) { throw new \DomainException('上游续费写请求未启用'); }
        if (!in_array($s['days'],[30,60,90],true)) { throw new \DomainException('无效续费周期'); }
        $data=$this->post('/openapi/v2/static/instances/renew',['proxyIds'=>[self::identifier($s['proxy_id'])],
            'days'=>$s['days'],'currency'=>$s['currency'],'orderNo'=>self::identifier($external),'sync'=>false]);
        // Accepted response, even completed-looking, is never fulfillment evidence.
        return self::identifier($data['orderNo']??null);
    }
    private function instance($proxy)
    {
        $rows=$this->singlePage($this->post('/openapi/v2/static/instances',['proxyIds'=>[self::identifier($proxy)],'current'=>0,'size'=>2]));
        if (count($rows)!==1 || ($rows[0]['proxyId']??null)!==$proxy) { throw new \UnexpectedValueException('renewal_instance_identity'); }
        return $rows[0];
    }
    public function lookupRenewal(array $s,$external,$orderNo)
    {
        $query=['externalOrderNo'=>self::identifier($external),'current'=>0,'size'=>2];
        if ($orderNo!=='') $query['orderNo']=self::identifier($orderNo);
        $rows=$this->singlePage($this->post('/openapi/v2/static/orders',$query));
        if (!$rows) return null;
        $order=$rows[0];
        if (($order['externalOrderNo']??null)!==$external || ($orderNo!=='' && ($order['orderNo']??null)!==$orderNo)) { throw new \UnexpectedValueException('renewal_order_identity'); }
        return ['order'=>$order,'instance'=>($order['status']??null)===3 ? $this->instance($s['proxy_id']) : null];
    }
}
