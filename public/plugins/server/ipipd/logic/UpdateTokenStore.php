<?php
namespace server\ipipd\logic;

/**
 * Encrypted, administrator-managed GitHub token storage.
 *
 * The ciphertext lives outside the public web root and is encrypted with a
 * key derived from this IDCsmart installation's unique AUTHCODE. Tokens are
 * never returned to the browser or written to source/package files.
 */
class UpdateTokenStore
{
    const RELATIVE_FILE='runtime/ipipd-update/github-token.v1';
    const CONTEXT='ipipd-update-github-token-v1';

    public static function status()
    {
        $stored=self::storedToken();
        if ($stored['state']==='ok') {
            return ['configured'=>true,'source'=>'admin','hint'=>$stored['hint'],'updated_at'=>$stored['updated_at'],
                'message'=>'GitHub Token 已加密保存'];
        }
        if ($stored['state']==='invalid') {
            return ['configured'=>false,'source'=>'invalid','hint'=>'','updated_at'=>$stored['updated_at'],
                'message'=>'已保存的 Token 无法解密，请重新配置'];
        }
        $environment=self::validToken(getenv('IPIPD_UPDATE_GITHUB_TOKEN'));
        if ($environment!==null) {
            return ['configured'=>true,'source'=>'environment','hint'=>substr($environment,-4),'updated_at'=>0,
                'message'=>'GitHub Token 已通过 PHP 环境变量配置'];
        }
        return ['configured'=>false,'source'=>'none','hint'=>'','updated_at'=>0,
            'message'=>'尚未配置 GitHub 私有仓库只读 Token'];
    }

    public static function read()
    {
        $stored=self::storedToken();
        if ($stored['state']==='ok') return $stored['token'];
        if ($stored['state']==='invalid') throw new \DomainException('已保存的 GitHub Token 无法解密，请重新配置');
        $environment=self::validToken(getenv('IPIPD_UPDATE_GITHUB_TOKEN'));
        if ($environment!==null) return $environment;
        throw new \DomainException('未配置 GitHub 私有仓库只读 Token');
    }

    public static function save($rawToken)
    {
        $token=self::validToken($rawToken);
        if ($token===null) throw new \DomainException('GitHub Token 格式无效，请填写 Fine-grained PAT 或经典 PAT');
        $file=self::file();
        $directory=dirname($file);
        if (!is_dir($directory) && !mkdir($directory,0750,true)) throw new \DomainException('无法创建 Token 配置目录，请检查 runtime 写入权限');
        $iv=random_bytes(12); $tag='';
        $cipher=openssl_encrypt($token,'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,$iv,$tag,self::CONTEXT,16);
        if ($cipher===false) throw new \DomainException('GitHub Token 加密失败');
        $payload=json_encode(['version'=>1,'cipher'=>base64_encode($iv.$tag.$cipher),'hint'=>substr($token,-4),'updated_at'=>time()],JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) throw new \DomainException('GitHub Token 配置生成失败');
        $temporary=$file.'.tmp-'.bin2hex(random_bytes(6));
        if (file_put_contents($temporary,$payload,LOCK_EX)===false) throw new \DomainException('GitHub Token 配置保存失败，请检查 runtime 写入权限');
        @chmod($temporary,0600);
        if (!@rename($temporary,$file)) {
            @unlink($file);
            if (!@rename($temporary,$file)) { @unlink($temporary); throw new \DomainException('GitHub Token 配置替换失败'); }
        }
        @chmod($file,0600);
        return self::status();
    }

    public static function clear()
    {
        $file=self::file();
        if (is_file($file) && !@unlink($file)) throw new \DomainException('无法清除已保存的 GitHub Token，请检查文件权限');
        return self::status();
    }

    private static function storedToken()
    {
        $file=self::file();
        if (!is_file($file)) return ['state'=>'none','token'=>'','hint'=>'','updated_at'=>0];
        $raw=@file_get_contents($file);
        $data=is_string($raw) ? json_decode($raw,true) : null;
        $updated=(int)($data['updated_at']??0);
        $bytes=is_array($data) ? base64_decode((string)($data['cipher']??''),true) : false;
        if (!is_array($data) || (int)($data['version']??0)!==1 || !is_string($bytes) || strlen($bytes)<29) {
            return ['state'=>'invalid','token'=>'','hint'=>'','updated_at'=>$updated];
        }
        $token=openssl_decrypt(substr($bytes,28),'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,substr($bytes,0,12),substr($bytes,12,16),self::CONTEXT);
        $token=self::validToken($token);
        if ($token===null) return ['state'=>'invalid','token'=>'','hint'=>'','updated_at'=>$updated];
        return ['state'=>'ok','token'=>$token,'hint'=>substr($token,-4),'updated_at'=>$updated];
    }

    private static function validToken($token)
    {
        if (!is_string($token)) return null;
        $token=trim($token);
        return preg_match('/^(?:github_pat_[A-Za-z0-9_]{20,}|ghp_[A-Za-z0-9]{20,})$/D',$token)===1 ? $token : null;
    }

    private static function key()
    {
        $material=defined('AUTHCODE') ? (string)AUTHCODE : '';
        if ($material==='' || $material==='#authcode#') throw new \DomainException('站点唯一标识不可用，无法安全保存 GitHub Token');
        return hash_hmac('sha256',self::CONTEXT,$material,true);
    }

    private static function file()
    {
        $root=defined('IDCSMART_ROOT') ? IDCSMART_ROOT : dirname(__DIR__,5).DIRECTORY_SEPARATOR;
        return rtrim($root,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,self::RELATIVE_FILE);
    }
}
