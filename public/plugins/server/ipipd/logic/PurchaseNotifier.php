<?php
namespace server\ipipd\logic;
use think\facade\Db;

/** At-most-once dispatch intent. Unknown mail/task results must NOT be blindly retried. */
class PurchaseNotifier
{
    public function dispatch(callable $sender)
    {
        $ids=Db::name('module_ipipd_outbox')->where('state','pending')->order('created_at')->limit(10)->column('host_id');
        foreach ($ids as $id) {
            $claimed=Db::transaction(function () use ($id) {
                $host=Db::name('host')->where('id',$id)->where('is_delete',0)->where('status','Active')->lock(true)->find();
                $snapshot=Db::name('module_ipipd_snapshot')->where('host_id',$id)->find();
                if (!$host || !$snapshot || (int)$host['client_id']!==(int)$snapshot['client_id']) { return null; }
                if (Db::name('module_ipipd_outbox')->where('host_id',$id)->where('state','pending')->update(['state'=>'dispatching'])!==1) { return null; }
                return ['host_id'=>(int)$id,'client_id'=>(int)$snapshot['client_id']];
            });
            if (!$claimed) { continue; }
            try {
                // Sender must explicitly acknowledge enqueueing. This does not assert actual email receipt.
                $receipt=call_user_func($sender,$claimed);
                $state=$receipt===true || $receipt==='queued' ? 'queued' : ($receipt==='skipped' ? 'skipped' : 'uncertain');
            } catch (\Throwable $e) { $state='uncertain'; }
            Db::name('module_ipipd_outbox')->where('host_id',$id)->where('state','dispatching')->update(['state'=>$state]);
        }
        return count($ids);
    }
}
