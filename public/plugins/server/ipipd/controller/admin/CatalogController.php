<?php
namespace server\ipipd\controller\admin;

use app\event\controller\BaseController;
use server\ipipd\lib\CatalogService;
use server\ipipd\logic\ServerProvider;
use server\ipipd\logic\ThinkCatalogRepository;
use server\ipipd\logic\Schema;
use think\facade\Db;

class CatalogController extends BaseController
{
    private function respond(callable $action)
    {
        // CheckAdmin authenticates but does not authorize new module routes. Fail closed to super-admin in v0.1.
        if (get_admin_id()!==1) { return json(['status'=>403,'msg'=>'开发预览版仅超级管理员可管理'],403); }
        try { return json(['status'=>200,'msg'=>'操作完成','data'=>$action()]); }
        catch (\InvalidArgumentException $e) { return json(['status'=>400,'msg'=>$e->getMessage()]); }
        catch (\DomainException $e) { return json(['status'=>400,'msg'=>$e->getMessage()]); }
        catch (\Throwable $e) {
            // Database/HTTP exception text may contain SQL, credentials or server internals. Do not return it.
            return json(['status'=>400,'msg'=>'操作未完成：请确认已初始化模块表、预览未过期、接口未变更、资源参数有效；勿修改已导入商品的接口。']);
        }
    }
    private function serverId()
    {
        $id=$this->request->param('server_id');
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id)) { throw new \InvalidArgumentException('无效接口 ID'); }
        return (int)$id;
    }
    public function options()
    {
        return $this->respond(function () {
            return ['servers'=>Db::name('server')->where('module','ipipd')->where('status',1)->where('upstream_use',0)->field('id,name,url')->select()->toArray(),
                'groups'=>Db::name('product_group')->alias('g')->leftJoin('product_group parent','parent.id=g.parent_id')->where('g.parent_id','>',0)->whereNotIn('g.type',['domain','ssl'])->field('g.id,g.name,g.parent_id,parent.name parent_name')->select()->toArray(),
                'client_menus'=>\server\ipipd\logic\ClientMenu::options(),
                'mapped_products'=>\server\ipipd\logic\ClientMenu::mappedProducts(),
                'currency_code'=>configuration('currency_code')];
        });
    }
    public function initializeSchema()
    {
        return $this->respond(function () {
            Schema::install();
            \server\ipipd\logic\PurchaseSchema::install();
            \server\ipipd\logic\RenewalSchema::install();
            \server\ipipd\logic\RouteSyncSchema::install();
            return ['installed'=>true];
        });
    }
    public function createClientMenu()
    {
        return $this->respond(function () { return \server\ipipd\logic\ClientMenu::create($this->request->param('name')); });
    }
    public function assignClientMenu()
    {
        return $this->respond(function () {
            $ids=$this->request->param('product_ids'); $menu=$this->request->param('client_menu_id');
            if (!is_array($ids) || !$ids || count($ids)>100 || !is_scalar($menu) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$menu)) { throw new \InvalidArgumentException('请选择栏目和商品'); }
            foreach ($ids as $id) { if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id)) { throw new \InvalidArgumentException('无效商品 ID'); } }
            return \server\ipipd\logic\ClientMenu::attach($this->serverId(),$ids,(int)$menu);
        });
    }
    public function dictionaries()
    {
        return $this->respond(function () {
            $client=ServerProvider::client($this->serverId());
            return ['tags'=>$client->tags(),'business_types'=>$client->businessTypes()];
        });
    }
    public function preview()
    {
        return $this->respond(function () {
            $id=$this->serverId(); $service=new CatalogService(ServerProvider::client($id),new ThinkCatalogRepository(),$id,get_admin_id());
            return $service->preview($this->request->param());
        });
    }
    public function directory()
    {
        return $this->respond(function () {
            $client=ServerProvider::client($this->serverId());
            $directory=\server\ipipd\lib\CatalogDirectory::locations($client->locations());
            $tags=$client->tags();
            $filters=['ispType'=>$this->request->param('ispType',''),'tag'=>$this->request->param('tag','')];
            $locations=\server\ipipd\lib\CatalogDirectory::available($directory,$client->availableLocations($filters));
            return $locations+['tags'=>$tags,'source'=>'available_locations_summary'];
        });
    }
    public function import()
    {
        return $this->respond(function () {
            $id=$this->serverId(); $service=new CatalogService(ServerProvider::client($id),new ThinkCatalogRepository(),$id,get_admin_id());
            $selected=$this->request->param('selected'); $group=$this->request->param('product_group_id');
            if (!is_array($selected) || !is_scalar($group) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$group)) {
                throw new \InvalidArgumentException('请选择有效分组和导入项');
            }
            $menu=$this->request->param('client_menu_id');
            if ($menu!==null && $menu!=='' && (!is_scalar($menu) || !preg_match('/^[0-9]{1,10}$/D',(string)$menu))) {
                throw new \InvalidArgumentException('客户中心展示栏目无效');
            }
            $tokens=$this->request->param('preview_tokens');
            $token=$tokens===null ? $this->request->param('preview_token') : $service->mergePreviews($tokens);
            return $service->import($token,(int)$group,$selected,($menu===null || $menu==='')?0:(int)$menu);
        });
    }
    public function append()
    {
        return $this->respond(function () {
            $id=$this->serverId();
            $service=new CatalogService(ServerProvider::client($id),new ThinkCatalogRepository(),$id,get_admin_id());
            $selected=$this->request->param('selected');
            if(!is_array($selected)||!$selected)throw new \InvalidArgumentException('请选择要追加的新增线路');
            $tokens=$this->request->param('preview_tokens');
            $token=$tokens===null ? $this->request->param('preview_token') : $service->mergePreviews($tokens);
            return $service->append($token,$selected);
        });
    }
}
