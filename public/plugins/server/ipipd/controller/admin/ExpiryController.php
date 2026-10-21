<?php
namespace server\ipipd\controller\admin;
use app\event\controller\BaseController;
use server\ipipd\logic\ExpiryMonitor;

class ExpiryController extends BaseController
{
    private function reply(callable $action)
    {
        if(get_admin_id()!==1)return json(['status'=>403,'msg'=>'仅超级管理员可检测'],403,['Cache-Control'=>'no-store']);
        try {return json(['status'=>200,'data'=>$action()],200,['Cache-Control'=>'no-store']);}
        catch(\Throwable $e){return json(['status'=>400,'msg'=>'检测未完成：请核对产品状态、模块表和接口绑定；未修改账单或到期时间'],200,['Cache-Control'=>'no-store']);}
    }
    private function id($name,$default=0)
    {
        $v=$this->request->param($name,$default);
        if(!is_scalar($v)||!preg_match('/^(0|[1-9][0-9]{0,9})$/D',(string)$v)||(int)$v>2147483647)throw new \InvalidArgumentException('id');
        return (int)$v;
    }
    public function index(){return $this->reply(function(){return (new ExpiryMonitor())->inventory($this->id('after'),$this->id('until'));});}
    public function check(){return $this->reply(function(){return (new ExpiryMonitor())->check($this->id('host_id'));});}
}
