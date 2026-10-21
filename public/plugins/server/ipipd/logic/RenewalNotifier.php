<?php
namespace server\ipipd\logic;
use think\facade\Db;
class RenewalNotifier
{
    public function dispatch(callable $sender=null)
    {
        $sender=$sender ?: [NativeNoticeQueue::class,'sendRenewal'];
        foreach(Db::name('module_ipipd_renewal')->where('state','delivered')->where('notice_state','pending')->order('id')->limit(10)->select()->toArray() as $r){
            $h=Db::name('host')->where('id',$r['host_id'])->where('client_id',$r['client_id'])->where('status','Active')->where('is_delete',0)->find();
            if(!$h)continue;
            if(Db::name('module_ipipd_renewal')->where('id',$r['id'])->where('state','delivered')->where('notice_state','pending')->update(['notice_state'=>'dispatching'])!==1)continue;
            try{$receipt=call_user_func($sender,$r);$state=in_array($receipt,['queued','skipped'],true)?$receipt:'uncertain';}
            catch(\Throwable $e){$state='uncertain';}
            Db::name('module_ipipd_renewal')->where('id',$r['id'])->where('notice_state','dispatching')->update(['notice_state'=>$state]);
        }
    }
}
