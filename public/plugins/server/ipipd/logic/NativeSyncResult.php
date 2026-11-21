<?php
namespace server\ipipd\logic;

/** Only verified fields may reach the native HostModel sync persistence path. */
class NativeSyncResult
{
    public static function format(array $result)
    {
        $state=$result['state']??'';
        $messages=[
            'not_submitted'=>'尚未向账户开通上游资源；请点击“开通”，或先在上游创建订单并把订单号填入产品标识后再点击“拉取”',
            'processing'=>'上游仍在开通中，请稍后拉取；未重新采购',
            'uncertain'=>'上游查询结果未确认，请稍后核实；未重新采购',
            'manual_review'=>'上游结果不一致，需人工核实；未强制开通',
            'failed_confirmed'=>'上游确认开通失败，未恢复交付',
            'expiry_mismatch'=>'上下游到期时间不一致，请查看到期时间异常检测；未覆盖本地时间',
            'renewal_pending'=>'存在已付款但尚未完成的续费，请先核实续费；未覆盖本地时间',
        ];
        $d=$result['delivery']??null;
        if ($state==='renewal_pending') {
            $renewalState=(string)($result['renewal_state']??'');
            if ($renewalState==='manual_review') {
                $message='续费结果需要人工核实，未覆盖本地到期时间';
            } elseif (in_array($renewalState,['submitting','processing','uncertain'],true)) {
                $message='续费已提交上游，正在确认到期时间；请稍后再次点击“拉取”';
            } else {
                $message='续费账单已付款，正在提交上游；请稍后再次点击“拉取”';
            }
            return ['status'=>400,'msg'=>$message];
        }
        if ($state!=='delivered' || !$d) return ['status'=>400,'msg'=>$messages[$state]??'交付结果需核实，未同步'];
        // Status and due_time are committed inside the module transaction. Do not
        // echo them into the native sync payload, which would bypass that fencing.
        $hostStatus=(string)($result['host_status']??'Active');
        $messages=[
            'Pending'=>'IPIPD 拉取完成：上游实例仍在创建或待付款，本地状态已同步为开通中',
            'Active'=>'IPIPD 拉取完成：上游账号、连接、状态及有效期已同步；保留自定义标识',
            'Suspended'=>'IPIPD 拉取完成：上游实例已过期，本地状态已同步为已暂停',
            'Failed'=>'IPIPD 拉取完成：上游实例已取消或失败，本地状态已同步为开通失败',
        ];
        return ['status'=>200,'msg'=>$messages[$hostStatus]??$messages['Active'],'data'=>[
            'dedicate_ip'=>(string)$d['ip'],'assign_ip'=>'','ip_num'=>1,
            'base_info'=>'IPIPD 上游实例：'.(string)$d['proxy_id'].'；到期时间：'.date('Y-m-d H:i:s',(int)$d['expires_at']),
        ]];
    }
}
