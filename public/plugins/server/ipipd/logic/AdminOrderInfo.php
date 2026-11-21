<?php
namespace server\ipipd\logic;

use think\facade\Db;

/**
 * Native admin-page diagnostic fallback.
 *
 * Normal and delivered products render nothing: IP, credentials, dates and
 * product state belong exclusively to IDCsmart native host fields. This class
 * only exposes one concise message when an upstream open result needs review.
 */
class AdminOrderInfo
{
    public static function forHost($hostId)
    {
        if (get_admin_id()!==1 || $hostId<1) { return ''; }
        try {
            $row=Db::name('module_ipipd_operation')
                ->where('host_id',$hostId)
                ->field('host_id,state,last_code')
                ->find();
            return self::render(is_array($row) ? $row : []);
        } catch (\Throwable $e) {
            return self::alert('IPIPD 状态暂时无法读取，请刷新本页或点击“拉取信息”。','error');
        }
    }

    public static function render(array $row)
    {
        $state=(string)($row['state'] ?? '');
        if (!in_array($state,['uncertain','manual_review','failed_confirmed'],true)) {
            return '';
        }

        $code=(string)($row['last_code'] ?? '');
        if ($code==='UPSTREAM_INSUFFICIENT_BALANCE') {
            return self::alert('上游账户余额不足，请充值后点击“开通”重试。','error');
        }
        if (in_array($code,['UPSTREAM_UNPAID','UPSTREAM_PAID','UPSTREAM_PROCESSING','INSTANCE_PENDING'],true)) {
            return self::alert('上游订单尚未完成开通，请稍后点击“拉取信息”同步状态。','warning');
        }
        if ($state==='failed_confirmed') {
            return self::alert('上游开通失败；如上游已建单，请点击“拉取信息”，否则可点击“开通”重试。','error');
        }
        return self::alert('上游开通结果待确认，请点击“拉取信息”；确认前不要重复点击“开通”。','warning');
    }

    private static function alert($message,$tone)
    {
        $isError=$tone==='error';
        $style=$isError
            ? 'margin:14px 0 0;padding:10px 12px;border:1px solid #f1c7c7;border-radius:8px;background:#fff5f5;color:#b42318;font-size:13px;line-height:1.6'
            : 'margin:14px 0 0;padding:10px 12px;border:1px solid #efd39a;border-radius:8px;background:#fffaeb;color:#8a4b08;font-size:13px;line-height:1.6';
        return '<div role="status" style="'.$style.'">'
            .htmlspecialchars($message,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8').'</div>';
    }
}
