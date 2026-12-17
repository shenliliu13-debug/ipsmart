<?php
namespace server\ipipd\controller\admin;

use app\event\controller\BaseController;
use server\ipipd\logic\PluginVersionSync;
use server\ipipd\logic\UpdateService;
use server\ipipd\logic\UpdateTokenStore;

class UpdateController
{
    private function respond(callable $action)
    {
        if ((int)get_admin_id()!==1) return json(['status'=>403,'msg'=>'仅超级管理员可升级 IPIPD 模块'],403);
        try { return json(['status'=>200,'msg'=>'操作完成','data'=>$action()]); }
        catch (\DomainException $e) { return json(['status'=>400,'msg'=>$e->getMessage()]); }
        catch (\Throwable $e) { return json(['status'=>400,'msg'=>'升级未完成，请检查安装包和服务器备份']); }
    }
    public function version() { return $this->respond(function(){
        UpdateService::maintenance();
        PluginVersionSync::repairOnce();
        return ['version'=>UpdateService::currentVersion()];
    }); }
    public function tokenStatus() { return $this->respond(function(){return UpdateTokenStore::status();}); }
    public function saveToken() { return $this->respond(function(){return UpdateTokenStore::save(request()->param('token',''));}); }
    public function clearToken() { return $this->respond(function(){return UpdateTokenStore::clear();}); }
    public function check() { return $this->respond(function(){
        PluginVersionSync::repairOnce();
        return UpdateService::check();
    }); }
    public function apply() { return $this->respond(function(){return UpdateService::apply();}); }
    public function upload()
    {
        return $this->respond(function(){
            $file=request()->file('package');
            if (!$file || is_array($file)) throw new \DomainException('请选择 ZIP 安装包');
            if (method_exists($file,'isValid') && !$file->isValid()) throw new \DomainException('安装包上传失败，请检查文件大小和 PHP 上传限制');
            $name=method_exists($file,'getOriginalName')?$file->getOriginalName():'';
            return UpdateService::installUploadedPackage($file->getPathname(),$name);
        });
    }
}
