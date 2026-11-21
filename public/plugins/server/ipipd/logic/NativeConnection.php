<?php
namespace server\ipipd\logic;

use think\facade\Db;

/** Mirrors delivered IPIPD connection data into IDCsmart's native host tables. */
final class NativeConnection
{
    public static function write($hostId, $ip, $port, $username, $password, $now=null)
    {
        $hostId=(int)$hostId;
        $port=(int)$port;
        if ($hostId<1) { throw new \InvalidArgumentException('产品实例不存在'); }
        if (!is_string($ip) || !filter_var($ip,FILTER_VALIDATE_IP)) { throw new \InvalidArgumentException('连接 IP 无效'); }
        if ($port<1 || $port>65535) { throw new \InvalidArgumentException('连接端口无效'); }
        foreach (['username'=>$username,'password'=>$password] as $label=>$value) {
            if (!is_string($value) || $value==='' || strlen($value)>512 ||
                !preg_match('//u',$value) || preg_match('/[\x00-\x1f\x7f]/',$value)) {
                throw new \InvalidArgumentException($label==='username' ? '连接账号无效' : '连接密码无效');
            }
        }
        if (!function_exists('aes_password_encode')) { throw new \RuntimeException('原生凭证加密组件不可用'); }

        $now=$now===null ? time() : (int)$now;
        $hostIp=['dedicate_ip'=>$ip,'assign_ip'=>'','ip_num'=>1,'update_time'=>$now];
        if (Db::name('host_ip')->where('host_id',$hostId)->find()) {
            Db::name('host_ip')->where('host_id',$hostId)->update($hostIp);
        } else {
            Db::name('host_ip')->insert(array_merge($hostIp,['host_id'=>$hostId,'create_time'=>$now]));
        }

        // Use the same reversible encryption expected by HostAdditionModel's
        // native password accessor. Plain credentials never enter this table.
        $addition=['username'=>$username,'password'=>aes_password_encode($password),'port'=>$port,'update_time'=>$now];
        if (Db::name('host_addition')->where('host_id',$hostId)->find()) {
            Db::name('host_addition')->where('host_id',$hostId)->update($addition);
        } else {
            Db::name('host_addition')->insert(array_merge($addition,['host_id'=>$hostId,'create_time'=>$now]));
        }
    }
}
