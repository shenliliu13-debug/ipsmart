<?php
namespace server\ipipd\lib;

/** Authenticated encryption, independent of upstream credential rotation. */
class CredentialVault
{
    private $key;
    public function __construct($base64Key, $deferValidation = false)
    {
        if ($deferValidation === true) {
            $this->key = null;
            return;
        }
        $key=is_string($base64Key) ? base64_decode($base64Key,true) : false;
        if (!is_string($key) || strlen($key)!==32) { throw new \DomainException('IPIPD 独立凭证加密密钥未配置'); }
        $this->key=$key;
    }
    public function __debugInfo() { return ['key'=>'[REDACTED]']; }
    public function seal(array $credentials,$context)
    {
        if (!is_string($this->key) || strlen($this->key)!==32) {
            throw new \DomainException('IPIPD 独立凭证加密密钥未配置');
        }
        $iv=random_bytes(12); $tag='';
        $cipher=openssl_encrypt(json_encode($credentials,JSON_UNESCAPED_UNICODE),'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,$iv,$tag,$context,16);
        if ($cipher===false) { throw new \DomainException('凭证加密失败'); }
        return 'g1.'.base64_encode($iv.$tag.$cipher);
    }
    public function open($encoded,$context)
    {
        if (!is_string($this->key) || strlen($this->key)!==32) {
            throw new \DomainException('IPIPD 独立凭证加密密钥未配置');
        }
        $bytes=is_string($encoded) && strpos($encoded,'g1.')===0 ? base64_decode(substr($encoded,3),true) : false;
        if ($bytes===false || strlen($bytes)<29) { throw new \DomainException('凭证密文无效'); }
        $plain=openssl_decrypt(substr($bytes,28),'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,substr($bytes,0,12),substr($bytes,12,16),$context);
        $data=$plain===false ? null : json_decode($plain,true);
        if (!is_array($data) || !isset($data['username'],$data['password'])) { throw new \DomainException('凭证完整性校验失败'); }
        return $data;
    }
}
