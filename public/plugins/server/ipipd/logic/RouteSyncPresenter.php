<?php
namespace server\ipipd\logic;

use think\facade\Db;

class RouteSyncPresenter
{
    public static function status()
    {
        $prefix=Db::connect()->getConfig('prefix');
        $exists=(bool)Db::query(
            'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
            [$prefix.'module_ipipd_route_sync']
        );
        if (!$exists) {
            return self::payload(null,false);
        }
        try {
            return self::payload((new ThinkRouteSyncRepository())->status(),true);
        } catch (\Throwable $e) {
            return self::payload(null,false);
        }
    }

    private static function payload($row,$initialized)
    {
        $now=time();
        $state=is_array($row) ? (string)$row['state'] : 'never';
        $lastStarted=(int)($row['last_started_at'] ?? 0);
        $lastFinished=(int)($row['last_finished_at'] ?? 0);
        $lastSuccess=(int)($row['last_success_at'] ?? 0);
        $stale=$state==='running' && $lastStarted>0 && $now-$lastStarted>3600;
        $intervalDays=7;
        $overdue=$state!=='running' && $lastFinished>0 &&
            $now-$lastFinished>(($intervalDays+1)*86400);
        $labels=[
            'never'=>'尚未执行',
            'running'=>'正在执行',
            'success'=>'正常',
            'no_change'=>'正常·无变化',
            'partial'=>'异常·部分完成',
            'failed'=>'异常',
        ];
        $root=rtrim(str_replace('\\','/',(string)IDCSMART_ROOT),'/');
        $script=$root.'/public/plugins/server/ipipd/cli/route_sync.php';
        $command='php '.$script.' run';
        $message=(string)($row['message'] ?? '尚未执行。保存宝塔计划任务后可先点击“执行一次”。');
        if ($overdue) {
            $message='任务已超过 8 天没有完成执行，请检查宝塔计划任务。'.$message;
        }
        $finalState=$stale?'stale':($overdue?'overdue':$state);
        $stateLabel=$stale
            ? '异常·任务中断'
            : ($overdue ? '异常·任务超期' : ($labels[$state] ?? '状态未知'));
        return [
            'initialized'=>!!$initialized,
            'state'=>$finalState,
            'state_label'=>$stateLabel,
            'healthy'=>in_array($state,['success','no_change'],true) && !$stale && !$overdue,
            'last_started_at'=>$lastStarted,
            'last_finished_at'=>$lastFinished,
            'last_success_at'=>$lastSuccess,
            'run_count'=>(int)($row['run_count'] ?? 0),
            'added_count'=>(int)($row['added_count'] ?? 0),
            'pending_count'=>(int)($row['pending_count'] ?? 0),
            'scanned_product_count'=>(int)($row['scanned_product_count'] ?? 0),
            'request_count'=>(int)($row['request_count'] ?? 0),
            'message'=>$message,
            'schedule_label'=>'每 7 天执行一次（建议周日 03:00，Asia/Shanghai）',
            'next_schedule_at'=>$lastFinished>0 ? $lastFinished+$intervalDays*86400 : 0,
            'interval_days'=>$intervalDays,
            'command'=>$command,
            'proxy_hint'=>'若服务器直连 IPIPD 超时，在命令最前面加入 IPIPD_HTTP_PROXY=http://你的代理地址:端口 并保留一个空格。不要照抄本地电脑的 127.0.0.1。',
        ];
    }

}
