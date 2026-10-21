<?php
namespace server\ipipd\lib;

/** Pure comparison. Times are Unix seconds; milliseconds are accepted only from the API. */
class ExpiryRules
{
    const TOLERANCE=60;
    public static function evaluate(array $local,$instance,array $pending,$error='')
    {
        $reasons=[]; $upstream=null; $upstreamIp=null;
        if ($pending) $reasons[]=['code'=>'PAID_RENEWAL_PENDING','message'=>'客户已付款，但上游续费尚未确认完成；请核对原生账单和续费处理结果'];
        if ($error!=='') {
            $reasons[]=['code'=>$error,'message'=>$error==='BINDING_INVALID'?'本地产品与上游实例绑定不完整或已变更，需人工核实':'上游查询失败或接口未启用，暂时无法核实；不能据此判断时间不同步'];
        } elseif ($instance===null) {
            $reasons[]=['code'=>'INSTANCE_MISSING','message'=>'上游未找到绑定的实例，请核实资源是否已被回收'];
        } elseif (!is_array($instance) || ($instance['proxyId']??null)!==$local['proxy_id']) {
            $reasons[]=['code'=>'INSTANCE_CONFLICT','message'=>'上游返回的实例身份不匹配，未采信其到期时间'];
        } else {
            if (is_string($instance['ip']??null) && filter_var($instance['ip'],FILTER_VALIDATE_IP)) $upstreamIp=$instance['ip'];
            if ($upstreamIp!==$local['ip'] || (string)($instance['port']??'')!==(string)$local['port']) {
                $reasons[]=['code'=>'CONNECTION_CHANGED','message'=>'绑定实例的 IP 或端口与本地交付记录不同'];
            }
            $expiry=$instance['expiresAt']??null;
            if ((!is_string($expiry) && !is_int($expiry)) || !preg_match('/^[1-9][0-9]{12}$/D',(string)$expiry)) {
                $reasons[]=['code'=>'EXPIRY_UNVERIFIED','message'=>'上游到期时间格式无效，暂时无法核实'];
            } else {
                $upstream=(int)floor((int)$expiry/1000);
                if ((int)$local['local_expiry']<=0) $reasons[]=['code'=>'LOCAL_EXPIRY_INVALID','message'=>'本地到期时间未设置，需人工核实'];
                elseif (abs($upstream-(int)$local['local_expiry'])>self::TOLERANCE) {
                    $reasons[]=['code'=>'EXPIRY_MISMATCH','message'=>$upstream<(int)$local['local_expiry']?'上游到期时间早于本地，请核实续费是否完成':'上游到期时间晚于本地，请核实本地交付状态'];
                }
            }
        }
        return ['upstream_expiry'=>$upstream,'upstream_ip'=>$upstreamIp,'reasons'=>$reasons,'normal'=>!$reasons];
    }
}
