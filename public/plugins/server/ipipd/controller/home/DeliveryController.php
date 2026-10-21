<?php
namespace server\ipipd\controller\home;
use app\event\controller\BaseController;
use server\ipipd\logic\PurchaseRuntime;

class DeliveryController extends BaseController
{
    private function respond($reveal)
    {
        $headers=['Cache-Control'=>'no-store, private','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff'];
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
}
