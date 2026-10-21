<?php
namespace server\ipipd\logic;

use app\common\model\ServerModel;
use server\ipipd\lib\ApiClient;

class ServerProvider
{
    public static function client($serverId)
    {
        $server=ServerModel::find($serverId);
        if (!$server || $server['module']!=='ipipd' || (int)$server['status']!==1 || (int)$server['upstream_use']!==0) {
            throw new \InvalidArgumentException('请选择已启用且非上下游专用的 IPIPD 接口');
        }
        return new ApiClient($server['url'],$server['username'],aes_password_decode($server['password']));
    }
}
