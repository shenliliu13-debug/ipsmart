<?php
namespace server\ipipd\logic;

use server\ipipd\lib\RouteSyncRepository;
use think\facade\Db;

class ThinkRouteSyncRepository implements RouteSyncRepository
{
    public function start($startedAt)
    {
        $row=$this->status();
        if ($row) {
            Db::name('module_ipipd_route_sync')->where('id',1)->update([
                'state'=>'running',
                'last_started_at'=>(int)$startedAt,
                'added_count'=>0,
                'pending_count'=>0,
                'scanned_product_count'=>0,
                'request_count'=>0,
                'error_code'=>'',
                'message'=>'正在检查新增线路',
                'updated_at'=>(int)$startedAt,
            ]);
            Db::name('module_ipipd_route_sync')->where('id',1)->inc('run_count')->update();
            // Preview rows are immutable audit inputs only until their expiry.
            Db::name('module_ipipd_preview')->where('expires_at','<',(int)$startedAt-172800)->delete();
            return $row;
        }
        Db::name('module_ipipd_route_sync')->insert([
            'id'=>1,
            'state'=>'running',
            'last_started_at'=>(int)$startedAt,
            'last_finished_at'=>0,
            'last_success_at'=>0,
            'run_count'=>1,
            'added_count'=>0,
            'pending_count'=>0,
            'scanned_product_count'=>0,
            'request_count'=>0,
            'error_code'=>'',
            'message'=>'正在检查新增线路',
            'updated_at'=>(int)$startedAt,
        ]);
        return null;
    }

    public function finish(array $result,$finishedAt)
    {
        $state=(string)($result['state'] ?? 'failed');
        if (!in_array($state,['success','no_change','partial','failed'],true)) {
            throw new \InvalidArgumentException('新增线路任务状态无效');
        }
        $row=$this->status();
        $successful=in_array($state,['success','no_change'],true);
        $values=[
            'state'=>$state,
            'last_finished_at'=>(int)$finishedAt,
            'added_count'=>(int)($result['added_count'] ?? 0),
            'pending_count'=>(int)($result['pending_count'] ?? 0),
            'scanned_product_count'=>(int)($result['scanned_product_count'] ?? 0),
            'request_count'=>(int)($result['request_count'] ?? 0),
            'error_code'=>(string)($result['error_code'] ?? ''),
            'message'=>$this->limitMessage((string)($result['message'] ?? '')),
            'updated_at'=>(int)$finishedAt,
        ];
        if ($successful) $values['last_success_at']=(int)$finishedAt;
        if ($row) {
            Db::name('module_ipipd_route_sync')->where('id',1)->update($values);
        } else {
            $values['id']=1;
            $values['last_started_at']=(int)($result['started_at'] ?? $finishedAt);
            $values['last_success_at']=$successful ? (int)$finishedAt : 0;
            $values['run_count']=1;
            Db::name('module_ipipd_route_sync')->insert($values);
        }
        return $this->status();
    }

    public function activeMappings()
    {
        return Db::name('module_ipipd_product')->alias('mapping')
            ->join('server server','server.id=mapping.server_id')
            ->join('product product','product.id=mapping.product_id')
            ->where('server.module','ipipd')
            ->where('server.status',1)
            ->where('server.upstream_use',0)
            ->where('product.type','server')
            ->whereRaw('product.rel_id=mapping.server_id')
            ->field('mapping.resource_key,mapping.server_id,mapping.product_id,mapping.resource,mapping.available_count,server.name AS server_name')
            ->order('mapping.server_id,mapping.product_id')
            ->select()->toArray();
    }

    public function status()
    {
        return Db::name('module_ipipd_route_sync')->where('id',1)->find();
    }

    private function limitMessage($message)
    {
        return function_exists('mb_substr')
            ? mb_substr($message,0,160,'UTF-8')
            : substr($message,0,480);
    }
}
