<?php
namespace server\ipipd\controller\home;
use app\event\controller\BaseController;
use server\ipipd\logic\PurchaseRuntime;
use think\facade\Db;

class DeliveryController extends BaseController
{
    private function headers() { return ['Cache-Control'=>'no-store, private','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff']; }
    private function respond($reveal)
    {
        $headers=$this->headers();
        if (!PurchaseRuntime::readEnabled()) { return json(['status'=>503,'msg'=>'交付信息读取尚未开放'],503,$headers); }
        try {
            $host=$this->request->param('host_id');
            if (!is_scalar($host) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$host)) { throw new \DomainException('无效产品'); }
            $data=PurchaseRuntime::reader()->customer((int)$host,(int)get_client_id(),$reveal);
            return json(['status'=>200,'data'=>$data],200,$headers);
        } catch (\Throwable $e) { return json(['status'=>403,'msg'=>'该产品不可访问或尚不能提供交付信息'],403,$headers); }
    }
    public function status() { return $this->respond(false); }
    public function credentials() { return $this->respond(true); }
    public function resetCredentials()
    {
        $headers=$this->headers();
        if (!PurchaseRuntime::resetEnabled()) { return json(['status'=>503,'msg'=>'账号密码重置尚未开放'],503,$headers); }
        try {
            $host=$this->request->param('host_id');
            if (!is_scalar($host) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$host)) { throw new \DomainException('无效产品'); }
            $owned=Db::name('host')->where('id',(int)$host)->where('client_id',(int)get_client_id())
                ->where('is_delete',0)->find();
            if (!$owned) { return json(['status'=>403,'msg'=>'该产品不可访问'],403,$headers); }
            $data=PurchaseRuntime::resetService()->resetCredentials((int)$host,(int)get_client_id());
            return json(['status'=>200,'data'=>$data],200,$headers);
        } catch (\Throwable $e) {
            // Upstream replies and database errors are never echoed to the browser.
            return json(['status'=>409,'msg'=>'账号密码重置未完成或结果待核实，请勿重复操作，刷新后联系管理员'],409,$headers);
        }
    }
}
