<?php
namespace server\ipipd\logic;
use think\facade\Db;

/** Native cross-module navigation. No core rewrites, upstream calls or publication changes. */
class ClientMenu
{
    const REQUIRED_LIST_FIELDS=['ip','due_time'];
    const DEFAULT_LIST_FIELDS=['product_name','billing_cycle','status','notes','ip','due_time'];

    public static function eligible(array $menu)
    {
        return ($menu['type'] ?? '')==='home' && ($menu['menu_type'] ?? '')==='module'
            && (int)($menu['is_cross_module'] ?? 0)===1
            && in_array('ipipd',explode(',', $menu['module'] ?? ''),true);
    }
    /**
     * Every native product-list navigation can receive an IPIPD product. A
     * menu may initially target a concrete module such as mf_dcim; attaching
     * IPIPD converts that same menu to the native cross-module list while
     * preserving its existing modules, resource modules and products.
     */
    public static function productMenu(array $menu)
    {
        $modules=array_filter(explode(',',(string)($menu['module'] ?? '')));
        $resModules=json_decode((string)($menu['res_module'] ?? '[]'),true);
        return ($menu['type'] ?? '')==='home'
            && ($menu['menu_type'] ?? '')==='module'
            && ($modules || (is_array($resModules) && $resModules));
    }
    public static function withListFields($value)
    {
        $fields=is_array($value) ? $value : explode(',',(string)$value);
        $fields=array_values(array_unique(array_filter(array_map('trim',$fields),'strlen')));
        foreach (self::REQUIRED_LIST_FIELDS as $field) {
            if (!in_array($field,$fields,true)) { $fields[]=$field; }
        }
        return implode(',',$fields);
    }
    /**
     * Older module versions created the native cross-module menu without the
     * IP and expiry columns. Add only those required columns and preserve every
     * field explicitly chosen by the administrator.
     */
    public static function ensureFields()
    {
        $rows=Db::name('menu')->where('type','home')->order('id')->select()->toArray();
        foreach ($rows as $row) {
            if (!self::eligible($row)) { continue; }
            $current=(string)($row['select_field'] ?? '');
            $merged=self::withListFields($current);
            if ($merged!==$current) {
                Db::name('menu')->where('id',(int)$row['id'])->update(['select_field'=>$merged]);
            }
        }
    }
    public static function options()
    {
        $rows=Db::name('menu')->where('type','home')->order('order','asc')->select()->toArray();
        $out=[];
        foreach ($rows as $row) {
            if (self::productMenu($row)) { $out[]=['id'=>(int)$row['id'],'name'=>$row['name'],'parent_id'=>(int)$row['parent_id']]; }
        }
        return $out;
    }
    public static function mappedProducts()
    {
        $prefix=Db::connect()->getConfig('prefix');
        if (!Db::query('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$prefix.'module_ipipd_product'])) { return []; }
        return Db::name('module_ipipd_product')->alias('m')->join('product p','p.id=m.product_id')
            ->field('m.product_id,m.server_id,p.name')->select()->toArray();
    }
    public static function create($name)
    {
        $name=\server\ipipd\lib\CatalogRules::name($name);
        return Db::transaction(function () use ($name) {
            // Lock existing home menu rows in a stable order; never replace the whole menu tree.
            $rows=Db::name('menu')->where('type','home')->order('id')->lock(true)->select()->toArray();
            foreach ($rows as $row) {
                if ($row['name']===$name) {
                    if (!self::eligible($row)) { throw new \DomainException('同名栏目不是支持 IPIPD 的跨模块栏目，请更换名称'); }
                    return ['id'=>(int)$row['id'],'name'=>$name,'created'=>false];
                }
            }
            $order=0; foreach ($rows as $row) { $order=max($order,(int)$row['order']+1); }
            $id=Db::name('menu')->insertGetId(['type'=>'home','menu_type'=>'module','name'=>$name,'language'=>'{}',
                'module'=>'ipipd','product_id'=>'[]','res_module'=>'[]','parent_id'=>0,'order'=>$order,
                'is_cross_module'=>1,'select_field'=>implode(',',self::DEFAULT_LIST_FIELDS),
                'show_quick_order'=>0,'create_time'=>time()]);
            active_log('IPIPD 创建客户中心跨模块栏目 #'.$id,'product',0);
            return ['id'=>(int)$id,'name'=>$name,'created'=>true];
        });
    }
    public static function attach($serverId,array $productIds,$menuId)
    {
        if (!$productIds || count($productIds)>100 || $menuId<=0) { throw new \InvalidArgumentException('请选择客户中心栏目和商品'); }
        $productIds=array_values(array_unique(array_map('intval',$productIds))); sort($productIds);
        return Db::transaction(function () use ($serverId,$productIds,$menuId) {
            $server=Db::name('server')->where('id',$serverId)->lock(true)->find();
            if (!$server || $server['module']!=='ipipd') { throw new \DomainException('上游接口已变更，请核实'); }
            $rows=Db::name('menu')->where('type','home')->order('id')->lock(true)->select()->toArray();
            $target=null;
            foreach ($rows as $row) { if ((int)$row['id']===$menuId) { $target=$row; } }
            if (!$target || !self::productMenu($target)) { throw new \DomainException('请选择客户中心产品列表栏目'); }
            foreach ($productIds as $id) {
                $mapping=Db::name('module_ipipd_product')->where('product_id',$id)->where('server_id',$serverId)->find();
                $product=Db::name('product')->where('id',$id)->find();
                if (!$mapping || !$product || $product['type']!=='server' || (int)$product['rel_id']!==$serverId) {
                    throw new \DomainException('所选商品不是该 IPIPD 接口的有效映射');
                }
            }
            // Native IDCsmart navigation permits the same product in multiple
            // cross-module menus. This operation is additive and must not turn
            // navigation ownership into an artificial one-menu-only gate.
            $existing=json_decode($target['product_id'],true);
            if (!is_array($existing)) { throw new \DomainException('目标栏目商品关联格式错误，请在导航管理中修正'); }
            // An empty native product list means all products of the selected modules. Preserve
            // that meaning when narrowing the target to explicit IDs, including other modules.
            if (!$existing) {
                $modules=array_filter(explode(',',$target['module']));
                $existing=Db::name('product')->alias('p')->leftJoin('server s',"p.type='server' AND p.rel_id=s.id")
                    ->leftJoin('server ss',"p.type='server_group' AND p.rel_id=ss.server_group_id")
                    ->whereIn('s.module|ss.module',$modules)->column('p.id');
                $res=json_decode($target['res_module'],true) ?: [];
                if ($res) { $existing=array_merge($existing,Db::name('upstream_product')->whereIn('res_module',$res)->column('product_id')); }
            }
            $merged=array_values(array_unique(array_merge(array_map('intval',$existing),$productIds))); sort($merged);
            $modules=array_values(array_unique(array_filter(explode(',',(string)$target['module']))));
            if (!in_array('ipipd',$modules,true)) { $modules[]='ipipd'; }
            $selectFields=(string)($target['select_field'] ?? '');
            Db::name('menu')->where('id',$menuId)->update([
                'module'=>implode(',',$modules),
                'is_cross_module'=>1,
                'product_id'=>json_encode($merged),
                'select_field'=>$selectFields!=='' ? self::withListFields($selectFields) : implode(',',self::DEFAULT_LIST_FIELDS)
            ]);
            active_log('IPIPD 客户中心栏目 #'.$menuId.' 关联商品 '.implode(',',$productIds),'product',0);
            return ['menu_id'=>$menuId,'product_ids'=>$productIds,'url'=>'crossModule.htm?m='.$menuId];
        });
    }
}
