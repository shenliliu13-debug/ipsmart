<?php
namespace server\ipipd\logic;

/** Web input boundary. No upstream identity or sandbox bypass can come from a browser. */
class RecoveryAction
{
    public static function execute($adminId,$hostId,array $input,callable $factory)
    {
        if ($adminId!==1) { throw new \DomainException('仅超级管理员可恢复交付'); }
        if ((!is_int($hostId) && !is_string($hostId)) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$hostId) || (int)$hostId>2147483647) {
            throw new \InvalidArgumentException('无效产品实例 ID');
        }
        if (array_diff(array_keys($input),['reason','confirm']) || ($input['confirm']??null)!==true) {
            throw new \InvalidArgumentException('请确认恢复操作；不接受上游编号或跳过校验参数');
        }
        $reason=$input['reason']??null;
        if (!is_string($reason) || trim($reason)==='' || strlen($reason)>500 || !preg_match('//u',$reason) || preg_match('/[\x00-\x1f\x7f]/',$reason)) {
            throw new \InvalidArgumentException('请填写核实原因，最多 500 字节，不含换行或控制字符');
        }
        // Deliberately never accepts the CLI-only sandbox exception.
        $state=$factory()->recoverExisting((int)$hostId,'admin:'.$adminId,trim($reason),false);
        $messages=['delivered'=>'已交付。已有交付不会重复执行，也不会重新采购；已交付订单不会重新查询上游。',
            'manual_review'=>'仍需人工核实，请查看诊断代码；没有跳过上游校验。',
            'processing'=>'上游尚未完成交付。此次查询已结束，请稍后核实；本操作不会启动自动任务。',
            'uncertain'=>'查询或本地处理结果待核实。请刷新记录，不要重复采购。',
            'failed_confirmed'=>'上游确认失败，未恢复交付。'];
        if (!isset($messages[$state])) { throw new \RuntimeException('Unexpected recovery state'); }
        return ['host_id'=>(int)$hostId,'state'=>$state,'message'=>$messages[$state]];
    }
}
