<?php
namespace server\ipipd\logic;

use think\facade\Db;

/** Read-only historical procurement identity; never queries or mutates the upstream. */
class AdminOrderInfo
{
    public static function forHost($hostId)
    {
        // Native admin routes authenticate users; module-specific access stays super-admin only.
        if (get_admin_id()!==1) { return '<p>仅超级管理员可查看 IPIPD 上游订单关联。</p>'; }
        if ($hostId<1) { return '<p>无效产品实例。</p>'; }
        try {
            $row=Db::name('module_ipipd_snapshot')->alias('s')
                ->leftJoin('module_ipipd_operation o','o.host_id=s.host_id')
                ->where('s.host_id',$hostId)
                ->field('s.host_id,s.order_id,s.client_id,s.server_id,o.external_no,o.upstream_no,o.state,o.attempts,o.last_code')->find();
            return self::render($row ?: []);
        } catch (\Throwable $e) { return '<p>IPIPD 订单关联暂时无法读取，请检查模块表。没有发起上游请求。</p>'; }
    }

    public static function render(array $row)
    {
        $escape=function ($value) { return htmlspecialchars((string)$value,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'); };
        $html='<section id="ipipd-admin-order"><h3>IPIPD · 采购记录</h3>';
        if (!$row) { return $html.'<p>暂无采购快照或上游订单记录。此页面不会发起采购。</p></section>'; }
        $states=['ready'=>'等待采购','submitting'=>'提交中（勿重复下单）','processing'=>'查询交付中',
            'uncertain'=>'提交结果待核实','manual_review'=>'需人工核实','delivered'=>'已交付','failed_confirmed'=>'失败'];
        $state=(string)($row['state'] ?? '');
        $fields=['本地订单 ID'=>$row['order_id'] ?? '', '本地产品实例 ID（Host）'=>$row['host_id'] ?? '',
            '客户 ID'=>$row['client_id'] ?? '', '采购时上游接口 ID'=>$row['server_id'] ?? '',
            '本地采购请求号（externalOrderNo）'=>$row['external_no'] ?? '',
            '本地采购状态'=>$states[$state] ?? ($state ?: '尚未生成采购任务'),
            '创建提交次数'=>$row['attempts'] ?? 0, '最近诊断代码'=>$row['last_code'] ?? ''];
        $html.='<dl style="max-width:900px;line-height:1.8">';
        foreach ($fields as $label=>$value) {
            $html.='<dt style="font-weight:600">'.$escape($label).'</dt><dd style="margin:0 0 12px">';
            $html.=$escape($value==='' ? '尚无记录' : $value);
            $html.='</dd>';
        }
        $html.='</dl>';
        if (defined('DIR_ADMIN')) {
            $html.='<p>请使用上方产品操作中的原生“拉取”核实开通结果；无需另外选择采购记录。拉取不会重新采购或续费。</p>';
        }
        return $html.'<p>上游订单号取得后会填入上方原生“标识”，可在那里复制和搜索。本地订单 ID 与上游订单号不是同一个编号。</p>'
            .'<p>标识可由管理员编辑，编辑不会改变模块保存的采购关联。这里展示本地采购记录，并非实时上游状态；刷新本页不会重新采购。</p></section>';
    }
}
