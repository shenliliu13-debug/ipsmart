<?php
namespace server\ipipd\controller\admin;

use app\event\controller\BaseController;
use server\ipipd\logic\UpdateService;
use server\ipipd\logic\UpdateTokenStore;

class UpdateController
{
    private function respond(callable $action)
    {
        if ((int)get_admin_id()!==1) return json(['status'=>403,'msg'=>'仅超级管理员可升级 IPIPD 模块'],403);
        try { return json(['status'=>200,'msg'=>'操作完成','data'=>$action()]); }
        catch (\DomainException $e) { return json(['status'=>400,'msg'=>$e->getMessage()]); }
        catch (\Throwable $e) { return json(['status'=>400,'msg'=>'升级未完成，请检查 GitHub 更新配置和服务器备份']); }
    }
    public function version() { return $this->respond(function(){UpdateService::maintenance();return ['version'=>UpdateService::currentVersion()];}); }
    public function tokenStatus() { return $this->respond(function(){return UpdateTokenStore::status();}); }
    public function saveToken() { return $this->respond(function(){return UpdateTokenStore::save(request()->param('token',''));}); }
    public function clearToken() { return $this->respond(function(){return UpdateTokenStore::clear();}); }
    public function check() { return $this->respond(function(){return UpdateService::check();}); }
    public function apply() { return $this->respond(function(){return UpdateService::apply();}); }
}
