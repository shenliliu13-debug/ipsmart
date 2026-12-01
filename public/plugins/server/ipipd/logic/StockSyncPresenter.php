<?php
namespace server\ipipd\logic;

use think\facade\Db;

class StockSyncPresenter
{
    public static function status()
    {
        try {
            $prefix=Db::connect()->getConfig('prefix');
            if (!is_string($prefix) || !preg_match('/^[A-Za-z0-9_]*$/D',$prefix)) {
                return self::payload(null,false);
            }
            $exists=(bool)Db::query(
                'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',
                [$prefix.'module_ipipd_route_sync']
            );
            if (!$exists) return self::payload(null,false);
            $row=Db::name('module_ipipd_route_sync')->where('id',StockSync::STATUS_ID)->find();
            return self::payload($row,true);
        } catch (\Throwable $e) {
            return self::payload(null,false);
        }
    }

    public static function payload($row,$initialized,$now=null)
    {
        $now=$now===null?time():(int)$now;
        $state=is_array($row) ? (string)($row['state'] ?? 'never') : 'never';
        $lastStarted=(int)($row['last_started_at'] ?? 0);
        $lastFinished=(int)($row['last_finished_at'] ?? 0);
        $lastSuccess=(int)($row['last_success_at'] ?? 0);
        $stale=$state==='running' && $lastStarted>0 && $now-$lastStarted>1800;
        $intervalSeconds=900;
        $overdue=$state!=='running' && $lastFinished>0 &&
            $now-$lastFinished>($intervalSeconds*3);
        $labels=[
            'never'=>'尚未同步',
            'running'=>'正在同步',
            'success'=>'正常',
            'partial'=>'异常·部分完成',
            'failed'=>'异常',
        ];
        $finalState=$stale?'stale':($overdue?'overdue':$state);
        $stateLabel=$stale
            ? '异常·任务中断'
            : ($overdue ? '异常·同步超期' : ($labels[$state] ?? '状态未知'));
        $message=(string)($row['message'] ?? '');
        if (!$initialized) {
            $message='等待模块状态表初始化；请先执行原生 Cron 或手动点击“立即同步库存”。';
        } elseif ($message==='') {
            $message=$state==='never'
                ? '尚未同步。请确认 IDCsmart 原生 think cron 正常执行，或点击“立即同步库存”。'
                : '最近一次库存同步未返回说明';
        }
        if ($overdue) {
            $message='距离上次库存同步已超过 45 分钟，请检查 IDCsmart 原生 think cron。'.$message;
        }
        $root=rtrim(str_replace('\\','/',(string)(defined('IDCSMART_ROOT')?IDCSMART_ROOT:'')),'/');
        $command=$root!==''?'php '.$root.'/think cron':'php /网站根目录/think cron';
        return [
            'initialized'=>!!$initialized,
            'state'=>$finalState,
            'state_label'=>$stateLabel,
            'healthy'=>$state==='success' && !$stale && !$overdue,
            'last_started_at'=>$lastStarted,
            'last_finished_at'=>$lastFinished,
            'last_success_at'=>$lastSuccess,
            'run_count'=>(int)($row['run_count'] ?? 0),
            'group_count'=>(int)($row['request_count'] ?? 0),
            'scanned_product_count'=>(int)($row['scanned_product_count'] ?? 0),
            'updated_count'=>(int)($row['added_count'] ?? 0),
            'failed_count'=>(int)($row['pending_count'] ?? 0),
            'message'=>$message,
            'schedule_label'=>'跟随 IDCsmart 原生 think cron，建议每 15 分钟执行一次',
            'interval_seconds'=>$intervalSeconds,
            'next_schedule_at'=>$lastFinished>0?$lastFinished+$intervalSeconds:0,
            'command'=>$command,
        ];
    }
}
