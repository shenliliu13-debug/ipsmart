<?php
namespace server\ipipd\lib;

/**
 * Authenticated encryption for proxy credentials.
 *
 * New ciphertext uses the current IDCsmart AUTHCODE automatically. A valid
 * IPIPD_CREDENTIAL_KEY remains supported so installations upgraded from older
 * releases can continue reading existing g1 ciphertext.
 */
class CredentialVault
{
    private $explicitKey;
    private $siteKey;
    public function __construct($base64Key=null, $deferValidation=false, $siteMaterial=null)
    {
        $decoded=is_string($base64Key) ? base64_decode($base64Key,true) : false;
        $this->explicitKey=is_string($decoded) && strlen($decoded)===32 ? $decoded : null;
        $this->siteKey=CredentialKey::site($siteMaterial);
        // Construction stays side-effect free: local-only workflows such as
        // snapshots can run before any credential is sealed or opened.
    }
    public function __debugInfo() { return ['key'=>'[REDACTED]']; }
    public function seal(array $credentials,$context)
    {
        if ($this->siteKey) { $key=$this->siteKey; $prefix='g2.'; }
        else { $key=$this->explicitKey; $prefix='g1.'; }
        if (!is_string($key) || strlen($key)!==32) { throw new \DomainException('连接凭证加密组件不可用'); }
        $iv=random_bytes(12); $tag='';
        $plain=json_encode($credentials,JSON_UNESCAPED_UNICODE);
        if (!is_string($plain)) { throw new \DomainException('连接凭证格式无效'); }
        $cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$context,16);
        if ($cipher===false) { throw new \DomainException('凭证加密失败'); }
        return $prefix.base64_encode($iv.$tag.$cipher);
    }
    public function open($encoded,$context)
    {
        $prefix=null; $keys=[];
        if (is_string($encoded) && strpos($encoded,'g2.')===0) {
            $prefix='g2.'; if ($this->siteKey) { $keys[]=$this->siteKey; }
        } elseif (is_string($encoded) && strpos($encoded,'g1.')===0) {
            $prefix='g1.'; if ($this->explicitKey) { $keys[]=$this->explicitKey; }
            if ($this->siteKey) { $keys[]=$this->siteKey; }
        }
        $bytes=$prefix!==null ? base64_decode(substr($encoded,strlen($prefix)),true) : false;
        if ($bytes===false || strlen($bytes)<29) { throw new \DomainException('凭证密文无效'); }
        $data=null;
        foreach (array_unique($keys,SORT_REGULAR) as $key) {
            $plain=openssl_decrypt(substr($bytes,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($bytes,0,12),substr($bytes,12,16),$context);
            $candidate=$plain===false ? null : json_decode($plain,true);
            if (is_array($candidate) && isset($candidate['username'],$candidate['password'])) {
                $data=$candidate;
                break;
            }
        }
        if (!is_array($data) || !isset($data['username'],$data['password'])) { throw new \DomainException('凭证完整性校验失败'); }
        return $data;
    }
}
