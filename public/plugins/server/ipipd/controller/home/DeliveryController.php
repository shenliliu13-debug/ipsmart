<?php
namespace server\ipipd\controller\home;
use app\event\controller\BaseController;
use server\ipipd\lib\CredentialResetUnverifiedException;
use server\ipipd\logic\PurchaseRuntime;
use think\facade\Db;

class DeliveryController extends BaseController
{
    private function headers() { return ['Cache-Control'=>'no-store, private','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff']; }
    private function resetOptions()
    {
        $random=$this->request->param('random',null);
        if ($random===null) { return ['random'=>true]; }
        if ($random===true || $random===1 || $random==='1' || $random==='true') {
            return ['random'=>true];
        }
        if (!in_array($random,[false,0,'0','false'],true)) {
            throw new \DomainException('请选择账号密码修改方式');
        }
        $username=$this->request->param('username',null);
        $password=$this->request->param('password',null);
        if (!is_string($username) || !preg_match('/^[A-Za-z0-9]{8,32}$/D',$username)) {
            throw new \DomainException('用户名需为 8–32 位字母或数字');
        }
        if (!is_string($password) || !preg_match('/^[A-Za-z0-9]{8,32}$/D',$password)) {
            throw new \DomainException('密码需为 8–32 位字母或数字');
        }
        return ['random'=>false,'username'=>$username,'password'=>$password];
    }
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
        $hostId=0;
        try {
            $host=$this->request->param('host_id');
            if (!is_scalar($host) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$host)) { throw new \DomainException('无效产品'); }
            $hostId=(int)$host;
            $owned=Db::name('host')->where('id',$hostId)->where('client_id',(int)get_client_id())
                ->where('is_delete',0)->find();
            if (!$owned) { return json(['status'=>403,'msg'=>'该产品不可访问'],403,$headers); }
            $data=PurchaseRuntime::resetService()->resetCredentials($hostId,(int)get_client_id(),$this->resetOptions());
            return json(['status'=>200,'data'=>$data],200,$headers);
        } catch (\Throwable $e) {
            // Domain exceptions in this flow are fixed, user-safe messages. Database,
            // transport and unexpected exceptions use a generic browser message.
            $message=$e instanceof \DomainException && trim($e->getMessage())!==''
                ? trim($e->getMessage())
                : '账号密码重置处理失败，请稍后重试或联系管理员';
            $reason=preg_replace('/[\x00-\x1F\x7F]+/',' ',$message);
            if (!is_string($reason) || $reason==='') { $reason='unclassified'; }
            error_log('IPIPD credential reset failed; host='.$hostId.'; type='.get_class($e).
                '; reason='.substr($reason,0,240));
            $data=$e instanceof CredentialResetUnverifiedException
                ? ['reconcile_required'=>true]
                : ['reconcile_required'=>false];
            return json(['status'=>409,'msg'=>$message,'data'=>$data],409,$headers);
        }
    }
    public function reconcileCredentials()
    {
        $headers=$this->headers();
        try {
            $host=$this->request->param('host_id');
            if (!is_scalar($host) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$host)) {
                throw new \DomainException('无效产品');
            }
            $hostId=(int)$host;
            $owned=Db::name('host')->where('id',$hostId)->where('client_id',(int)get_client_id())
                ->where('is_delete',0)->find();
            if (!$owned) { return json(['status'=>403,'msg'=>'该产品不可访问'],403,$headers); }
            $data=PurchaseRuntime::resetService()->reconcileCredentials($hostId,(int)get_client_id());
            return json(['status'=>200,'data'=>$data],200,$headers);
        } catch (\Throwable $e) {
            $message=$e instanceof \DomainException && trim($e->getMessage())!==''
                ? trim($e->getMessage())
                : '连接信息暂时无法更新，请稍后再试';
            return json(['status'=>409,'msg'=>$message],409,$headers);
        }
    }
}
