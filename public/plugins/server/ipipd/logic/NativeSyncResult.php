<?php
namespace server\ipipd\logic;

/** Only verified fields may reach the native HostModel sync persistence path. */
class NativeSyncResult
{
    public static function format(array $result)
    {
        $state=$result['state']??'';
        $messages=[
            'processing'=>'上游仍在开通中，请稍后拉取；未重新采购',
            'uncertain'=>'上游查询结果未确认，请稍后核实；未重新采购',
            'manual_review'=>'上游结果不一致，需人工核实；未强制开通',
            'failed_confirmed'=>'上游确认开通失败，未恢复交付',
            'expiry_mismatch'=>'上下游到期时间不一致，请查看到期时间异常检测；未覆盖本地时间',
            'renewal_pending'=>'存在已付款但尚未完成的续费，请先核实续费；未覆盖本地时间',
        ];
        $d=$result['delivery']??null;
        if ($state!=='delivered' || !$d) return ['status'=>400,'msg'=>$messages[$state]??'交付结果需核实，未同步'];
        // Never return status or due_time: first delivery already commits them atomically,
        // and returning stale values here could reactivate a concurrent suspension/erase a renewal.
        return ['status'=>200,'msg'=>'IPIPD 拉取完成：IP 与到期时间已核实，保留本地暂停状态及自定义标识','data'=>[
            'dedicate_ip'=>(string)$d['ip'],'assign_ip'=>'','ip_num'=>1,
            'base_info'=>'IPIPD 上游实例：'.(string)$d['proxy_id'].'；到期时间：'.date('Y-m-d H:i:s',(int)$d['expires_at']),
        ]];
    }
}
