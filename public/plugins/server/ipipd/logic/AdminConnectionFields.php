<?php
namespace server\ipipd\logic;

use think\facade\Db;
use server\ipipd\lib\CredentialVault;

/** Supplies delivered connection details through IDCsmart's native admin field list. */
final class AdminConnectionFields
{
    public static function forHost($hostId)
    {
        $hostId=(int)$hostId;
        if ($hostId<1) {
            return [];
        }

        $ip=(string)Db::name('host_ip')->where('host_id',$hostId)->value('dedicate_ip');
        $addition=Db::name('host_addition')->where('host_id',$hostId)->find();
        if (!is_array($addition)) {
            $addition=[];
        }

        $password=(string)($addition['password'] ?? '');
        if ($password!=='' && function_exists('aes_password_decode')) {
            $decoded=aes_password_decode($password);
            if (is_string($decoded)) {
                $password=$decoded;
            }
        }

        return self::build(
            $ip,
            $addition['port'] ?? '',
            $addition['username'] ?? '',
            $password
        );
    }

    public static function save($hostId, array $input, $now=null, CredentialVault $vault=null)
    {
        $hostId=(int)$hostId;
        if ($hostId<1) {
            throw new \DomainException('IPIPD 产品实例不存在');
        }

        $ip=trim((string)($input['ipipd_ip'] ?? ''));
        $port=trim((string)($input['ipipd_port'] ?? ''));
        $username=trim((string)($input['ipipd_username'] ?? ''));
        $password=(string)($input['ipipd_password'] ?? '');
        if (!filter_var($ip,FILTER_VALIDATE_IP)) {
            throw new \DomainException('请输入有效的 IP 地址');
        }
        if (!preg_match('/^[0-9]{1,5}$/D',$port) || (int)$port<1 || (int)$port>65535) {
            throw new \DomainException('端口必须是 1 到 65535 之间的整数');
        }
        foreach (['账号'=>$username,'密码'=>$password] as $label=>$value) {
            if ($value==='' || strlen($value)>512 || !preg_match('//u',$value) ||
                preg_match('/[\x00-\x1f\x7f]/',$value)) {
                throw new \DomainException('请输入有效的连接'.$label);
            }
        }

        $now=$now===null ? time() : (int)$now;
        Db::transaction(function () use ($hostId,$ip,$port,$username,$password,$now,$vault) {
            $delivery=Db::name('module_ipipd_delivery')->where('host_id',$hostId)->lock(true)->find();
            if ($delivery) {
                $writer=$vault ?: new CredentialVault(getenv('IPIPD_CREDENTIAL_KEY'));
                $context='ipipd:'.$hostId.':'.(int)$delivery['server_id'].':'.$delivery['proxy_id'];
                Db::name('module_ipipd_delivery')->where('host_id',$hostId)->update([
                    'ip'=>$ip,
                    'port'=>(int)$port,
                    'credentials'=>$writer->seal(
                        ['username'=>$username,'password'=>$password],
                        $context
                    ),
                ]);
            }
            NativeConnection::write(
                $hostId,
                $ip,
                (int)$port,
                $username,
                $password,
                $now
            );
        });
        return true;
    }

    public static function build($ip, $port, $username, $password)
    {
        $values=[
            ['name'=>'IP 地址','key'=>'ipipd_ip','value'=>$ip],
            ['name'=>'端口','key'=>'ipipd_port','value'=>$port],
            ['name'=>'账号','key'=>'ipipd_username','value'=>$username],
            ['name'=>'密码','key'=>'ipipd_password','value'=>$password],
        ];
        $fields=[];
        foreach ($values as $item) {
            $value=is_scalar($item['value']) ? trim((string)$item['value']) : '';
            if ($value==='') {
                continue;
            }
            $fields[]=[
                'name'=>$item['name'],
                'key'=>$item['key'],
                'value'=>$value,
            ];
        }

        return $fields ? [['name'=>'连接信息','field'=>$fields]] : [];
    }
}
