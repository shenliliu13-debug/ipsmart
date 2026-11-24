<?php
namespace server\ipipd\controller\admin;

use app\event\controller\BaseController;
use server\ipipd\logic\RouteSyncPresenter;

class RouteSyncController extends BaseController
{
    public function status()
    {
        if (get_admin_id()!==1) {
            return json(['status'=>403,'msg'=>'仅超级管理员可查看新增线路任务'],403);
        }
        return json(['status'=>200,'msg'=>'状态读取成功','data'=>RouteSyncPresenter::status()]);
    }
}
