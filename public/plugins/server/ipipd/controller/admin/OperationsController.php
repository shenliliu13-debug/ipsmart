<?php
namespace server\ipipd\controller\admin;
use app\event\controller\BaseController;
use think\facade\Db;
use server\ipipd\logic\PurchaseRuntime;
use server\ipipd\logic\RecoveryAction;

class OperationsController extends BaseController
{
    public function renewals()
    {
        if(get_admin_id()!==1)return json(['status'=>403,'msg'=>'仅超级管理员可查看续费记录'],403,['Cache-Control'=>'no-store']);
        try {
            $rows=Db::name('module_ipipd_renewal')->field('id,host_id,client_id,order_id,external_no,upstream_no,state,attempts,polls,last_code,notice_state,create_time,update_time')
                ->order('id','desc')->limit(100)->select()->toArray();
            return json(['status'=>200,'data'=>['items'=>$rows,'can_bill'=>\server\ipipd\logic\RenewalRuntime::writes()]],200,['Cache-Control'=>'no-store']);
        }catch(\Throwable $e){return json(['status'=>400,'msg'=>'续费表未就绪或查询失败'],200,['Cache-Control'=>'no-store']);}
    }
    public function index()
    {
        if (get_admin_id()!==1) { return json(['status'=>403,'msg'=>'仅超级管理员可查看'],403); }
        try {
            $rows=Db::name('module_ipipd_operation')->alias('o')->join('module_ipipd_snapshot s','s.host_id=o.host_id')
                ->field('o.host_id,s.order_id,s.client_id,s.server_id,o.external_no,o.upstream_no,o.state,o.attempts,o.polls,o.next_at,o.last_code,o.updated_at')
                ->order('o.updated_at','desc')->limit(100)->select()->toArray();
            return json(['status'=>200,'data'=>['items'=>$rows,'limit'=>100,'sales_enabled'=>false,'recovery_enabled'=>PurchaseRuntime::recoveryEnabled()]],200,['Cache-Control'=>'no-store']);
        } catch (\Throwable $e) { return json(['status'=>400,'msg'=>'履约表尚未就绪或查询失败']); }
    }
    public function recover()
    {
        if (get_admin_id()!==1) { return json(['status'=>403,'msg'=>'仅超级管理员可恢复交付'],403,['Cache-Control'=>'no-store']); }
        $id=$this->request->param('host_id');
        $safeId=(is_scalar($id) && preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id) && (int)$id<=2147483647) ? (int)$id : 0;
        try {
            // Record attempts (including rejection/replay) without API payloads, credentials or user-supplied text.
            active_log('IPIPD 恢复交付请求 Host #'.$safeId,'host',$safeId);
            $data=RecoveryAction::execute(get_admin_id(),$id,$this->request->post(),[PurchaseRuntime::class,'recoveryService']);
            $data['last_code']=(string)Db::name('module_ipipd_operation')->where('host_id',$safeId)->value('last_code');
            active_log('IPIPD 恢复交付结果 Host #'.$safeId.' '.$data['state'],'host',$safeId);
            return json(['status'=>200,'data'=>$data],200,['Cache-Control'=>'no-store']);
        } catch (\InvalidArgumentException $e) {
            return json(['status'=>400,'msg'=>$e->getMessage()],200,['Cache-Control'=>'no-store']);
        } catch (\DomainException $e) {
            active_log('IPIPD 恢复交付被拦截 Host #'.$safeId,'host',$safeId);
            return json(['status'=>409,'msg'=>$e->getMessage()],200,['Cache-Control'=>'no-store']);
        } catch (\Throwable $e) {
            // The service may have finished before a response/log failed. Never instruct a blind retry.
            return json(['status'=>400,'msg'=>'恢复结果待核实：请刷新采购记录，检查模块表、恢复开关、密钥及接口状态。不要重新采购。'],200,['Cache-Control'=>'no-store']);
        }
    }
}
