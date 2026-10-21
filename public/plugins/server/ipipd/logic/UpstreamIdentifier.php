<?php
namespace server\ipipd\logic;
use think\facade\Db;
use server\ipipd\lib\PurchaseApi;

/** Map a persisted upstream order number into the native editable host.name field.
 * Never use that editable display field as procurement authority or query identity.
 */
class UpstreamIdentifier
{
    public static function sync($hostId,$expectedName=null)
    {
        return Db::transaction(function () use ($hostId,$expectedName) {
            $host=Db::name('host')->where('id',$hostId)->lock(true)->find();
            $s=Db::name('module_ipipd_snapshot')->where('host_id',$hostId)->find();
            $op=Db::name('module_ipipd_operation')->where('host_id',$hostId)->lock(true)->find();
            $server=$s ? Db::name('server')->where('id',$s['server_id'])->find() : null;
            if (!$host || !$s || !$op || !$server || $server['module']!=='ipipd' || (int)$host['is_delete']!==0 ||
                (int)$op['attempts']!==1 || (int)$host['client_id']!==(int)$s['client_id'] ||
                (int)$host['order_id']!==(int)$s['order_id'] || (int)$host['product_id']!==(int)$s['product_id'] ||
                (int)$host['server_id']!==(int)$s['server_id'] ||
                hash('sha256',rtrim($server['url'],'/')."\n".$server['username'])!==$s['fingerprint']) {
                throw new \DomainException('无法同步：IPIPD 产品与已保存的上游关联不一致');
            }
            $number=PurchaseApi::identifier($op['upstream_no']);
            if ($host['name']===$number) { return false; }
            if ($expectedName!==null && $host['name']!==$expectedName) { throw new \DomainException('标识已被修改，请重新核实'); }
            // Native name validation permits 100 characters; identifier() limits ASCII to 96.
            Db::name('host')->where('id',$hostId)->update(['name'=>$number]);
            return true;
        });
    }
}
