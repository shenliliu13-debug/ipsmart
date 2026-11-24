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
        $stale=$state==='running' && (int)($row['last_started_at'] ?? 0)>0 &&
            $now-(int)$row['last_started_at']>3600;
        $labels=[
            'never'=>'尚未执行',
            'running'=>'正在执行',
            'success'=>'正常',
            'no_change'=>'正常·无变化',
            'partial'=>'异常·部分完成',
            'failed'=>'异常',
        ];
        $php=PHP_BINDIR.DIRECTORY_SEPARATOR.'php';
        if (!is_file($php)) $php='php';
        $root=rtrim(str_replace('\\','/',(string)IDCSMART_ROOT),'/');
        $command='cd '.self::shell($root).' && '.self::shell(str_replace('\\','/',$php)).
            ' public/plugins/server/ipipd/cli/route_sync.php run';
        $next=new \DateTimeImmutable('next sunday 03:00',new \DateTimeZone('Asia/Shanghai'));
        return [
            'initialized'=>!!$initialized,
            'state'=>$stale?'stale':$state,
            'state_label'=>$stale?'异常·任务中断':($labels[$state] ?? '状态未知'),
            'healthy'=>in_array($state,['success','no_change'],true) && !$stale,
            'last_started_at'=>(int)($row['last_started_at'] ?? 0),
            'last_finished_at'=>(int)($row['last_finished_at'] ?? 0),
            'last_success_at'=>(int)($row['last_success_at'] ?? 0),
            'run_count'=>(int)($row['run_count'] ?? 0),
            'added_count'=>(int)($row['added_count'] ?? 0),
            'pending_count'=>(int)($row['pending_count'] ?? 0),
            'scanned_product_count'=>(int)($row['scanned_product_count'] ?? 0),
            'request_count'=>(int)($row['request_count'] ?? 0),
            'message'=>(string)($row['message'] ?? '尚未执行。保存宝塔计划任务后可先点击“执行一次”。'),
            'schedule_label'=>'每周日 03:00（Asia/Shanghai）',
            'next_schedule_at'=>$next->getTimestamp(),
            'command'=>$command,
            'proxy_hint'=>'若服务器直连 IPIPD 超时，在命令最前面加入 IPIPD_HTTP_PROXY=http://你的代理地址:端口 并保留一个空格。不要照抄本地电脑的 127.0.0.1。',
        ];
    }

    private static function shell($value)
    {
        return "'".str_replace("'","'\"'\"'",$value)."'";
    }
}
