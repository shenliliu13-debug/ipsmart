<?php
namespace server\ipipd\logic;
use app\common\model\HostModel;
use think\facade\Db;
use think\facade\Event;
use think\db\exception\ModelEventException;

/** Veto the known native Pending reset BEFORE it destroys the previous state. */
class PurchaseStateGuard
{
    public static function register()
    {
        Event::listen('model.'.HostModel::class.'.BeforeUpdate',[self::class,'beforeUpdate'],true);
    }
    public static function beforeUpdate($model)
    {
        if (!PurchaseRuntime::readEnabled() || !$model instanceof HostModel) { return; }
        $data=$model->getData();
        if (($data['status'] ?? null)!=='Pending') { return; }
        $where=$model->getWhere(); $id=null;
        if (is_array($where) && count($where)===1) {
            if (isset($where['id']) && is_scalar($where['id'])) { $id=$where['id']; }
            elseif (isset($where[0]) && is_array($where[0]) && count($where[0])===3 && $where[0][0]==='id' && $where[0][1]==='=') { $id=$where[0][2]; }
        }
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D',(string)$id)) { return; }
        // Locking read sees the latest committed operation even within an older MySQL read view.
        $op=Db::name('module_ipipd_operation')->where('host_id',(int)$id)->lock(true)->find();
        $snapshot=$op ? Db::name('module_ipipd_snapshot')->where('host_id',(int)$id)->find() : null;
        if (!$op || !$snapshot) { return; }
        $host=Db::name('host')->where('id',(int)$id)->find();
        if (!$host || (int)$host['product_id']!==(int)$snapshot['product_id'] || (int)$host['server_id']!==(int)$snapshot['server_id']) { return; }
        // Framework-recognized exception cancels this model update without aborting payment handling.
        // Returning false alone is insufficient: later listeners can otherwise replace the result.
        throw new ModelEventException('IPIPD existing fulfillment state is protected from native Pending reset');
    }
    public static function beforeTask(array $param)
    {
        if (!PurchaseRuntime::readEnabled() || !in_array($param['type'] ?? '',['host_create','host_unsuspend'],true)) { return; }
        $id=(int)($param['task_data']['host_id'] ?? $param['rel_id'] ?? 0);
        if ($id>0 && PurchaseRuntime::owns($id)) {
            // Native TaskWaitModel catches this and rejects the unsupported task before insertion.
            throw new \DomainException('IPIPD lifecycle tasks must use its dedicated fulfillment workflow');
        }
    }
}
