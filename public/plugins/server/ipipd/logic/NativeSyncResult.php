<?php
namespace server\ipipd\logic;

use think\facade\Db;

/** Only verified fields may reach the native HostModel sync persistence path. */
class NativeSyncResult
{
    public static function normalizeBaseInfo($value)
    {
        $value=(string)$value;
        if (!preg_match('/^\s*(?:IPIPD\s*上游实例|实例编号)\s*[：:]\s*([^；;\r\n]+)(?:\s*[；;]\s*到期时间\s*[：:].*)?\s*$/usD',$value,$match)) {
            return $value;
        }
        return '实例编号：'.trim($match[1]);
    }

    /** Remove branding persisted by older versions without touching unrelated host data. */
    public static function scrubLegacyBaseInfo($hostId)
    {
        $hostId=(int)$hostId;
        if ($hostId<1) return false;
        try {
            $current=(string)Db::name('host')->where('id',$hostId)->value('base_info');
            $normalized=self::normalizeBaseInfo($current);
            if ($normalized===$current) return false;
            return Db::name('host')->where('id',$hostId)->where('base_info',$current)
                ->update(['base_info'=>$normalized])===1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Clean old values for this module's imported products before the client page loads. */
    public static function scrubAllLegacyBaseInfo()
    {
        try {
            $productIds=Db::name('module_ipipd_product')->column('product_id');
            if (!$productIds) return 0;
            $rows=Db::name('host')->whereIn('product_id',$productIds)
                ->where(function ($query) {
                    $query->where('base_info','like','IPIPD 上游实例：%')
                        ->whereOr('base_info','like','实例编号：%');
                })->field('id,base_info')->limit(500)->select();
            $updated=0;
            foreach($rows as $row) {
                $current=(string)($row['base_info']??'');
                $normalized=self::normalizeBaseInfo($current);
                if ($normalized===$current) continue;
                $updated+=Db::name('host')->where('id',(int)$row['id'])->where('base_info',$current)
                    ->update(['base_info'=>$normalized])===1 ? 1 : 0;
            }
            return $updated;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function format(array $result)
    {
        $state=$result['state']??'';
        $messages=[
            'not_submitted'=>'实例尚未开通；请点击“开通”，或先创建订单并把订单号填入产品标识后再点击“拉取”',
            'processing'=>'实例仍在开通中，请稍后拉取；未重复提交',
            'uncertain'=>'开通结果尚未确认，请稍后核实；未重复提交',
            'manual_review'=>'开通结果需要人工核实；未强制开通',
            'failed_confirmed'=>'开通未完成，未恢复交付',
            'expiry_mismatch'=>'到期时间需要人工核实；未覆盖本地时间',
            'renewal_pending'=>'存在已付款但尚未完成的续费，请先核实续费；未覆盖本地时间',
        ];
        $d=$result['delivery']??null;
        if ($state==='renewal_pending') {
            $renewalState=(string)($result['renewal_state']??'');
            if ($renewalState==='manual_review') {
                $message='续费结果需要人工核实，未覆盖本地到期时间';
            } elseif (in_array($renewalState,['submitting','processing','uncertain'],true)) {
                $message='续费请求正在处理，正在确认到期时间；请稍后再次点击“拉取”';
            } else {
                $message='续费账单已付款，正在处理；请稍后再次点击“拉取”';
            }
            return ['status'=>400,'msg'=>$message];
        }
        if ($state!=='delivered' || !$d) return ['status'=>400,'msg'=>$messages[$state]??'交付结果需核实，未同步'];
        // Status and due_time are committed inside the module transaction. Do not
        // echo them into the native sync payload, which would bypass that fencing.
        $hostStatus=(string)($result['host_status']??'Active');
        $messages=[
            'Pending'=>'拉取完成：实例正在创建或待付款，本地状态已同步为开通中',
            'Active'=>'拉取完成：账号、连接、状态及有效期已同步；保留自定义标识',
            'Suspended'=>'拉取完成：实例已过期，本地状态已同步为已暂停',
            'Failed'=>'拉取完成：实例已取消或失败，本地状态已同步为开通失败',
        ];
        return ['status'=>200,'msg'=>$messages[$hostStatus]??$messages['Active'],'data'=>[
            'dedicate_ip'=>(string)$d['ip'],'assign_ip'=>'','ip_num'=>1,
            'base_info'=>'实例编号：'.(string)$d['proxy_id'],
        ]];
    }
}
