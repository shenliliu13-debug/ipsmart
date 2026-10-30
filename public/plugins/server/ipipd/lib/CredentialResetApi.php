<?php
namespace server\ipipd\lib;

/**
 * Single-instance credential rotation. The write is never retried here.
 * A read-only instance lookup is exposed solely for outcome reconciliation.
 */
class CredentialResetApi extends PurchaseApi
{
    public function __construct($url,$app,$secret,callable $transport=null)
    {
        parent::__construct($url,$app,$secret,true,$transport);
    }

    public function resetCredentials($proxyId)
    {
        $proxy=self::identifier($proxyId);
        $data=$this->post('/openapi/v2/static/instances/update-credentials',[
            'proxyIds'=>[$proxy],
            'random'=>true,
        ]);
        if (!is_array($data)) { throw new \UnexpectedValueException('credential_reset_response_invalid'); }
        foreach (['successCount','failureCount','totalCount'] as $field) {
            if (array_key_exists($field,$data) && (!is_int($data[$field]) || $data[$field]<0)) {
                throw new \UnexpectedValueException('credential_reset_response_invalid');
            }
        }
        $success=$data['successList'] ?? null; $failed=$data['failedList'] ?? [];
        if (!is_array($success) || !is_array($failed) || count($success)!==1 || count($failed)!==0 ||
            (isset($data['successCount']) && $data['successCount']!==1) ||
            (isset($data['failureCount']) && $data['failureCount']!==0) ||
            (isset($data['totalCount']) && $data['totalCount']!==1)) {
            throw new \UnexpectedValueException('credential_reset_response_invalid');
        }
        $row=$success[0];
        if (!is_array($row) || ($row['proxyId'] ?? null)!==$proxy) {
            throw new \UnexpectedValueException('credential_reset_identity_mismatch');
        }
        return self::validated($row['newUsername'] ?? null,$row['newPassword'] ?? null);
    }

    /** Read-only reconciliation for a write whose response may have been lost. */
    public function currentCredentials($proxyId)
    {
        $proxy=self::identifier($proxyId);
        $rows=$this->singlePage($this->post('/openapi/v2/static/instances',[
            'proxyIds'=>[$proxy],
            'current'=>0,
            'size'=>2,
        ]));
        if (count($rows)!==1 || !is_array($rows[0]) || ($rows[0]['proxyId'] ?? null)!==$proxy) {
            throw new \UnexpectedValueException('credential_reset_instance_identity');
        }
        return self::validated($rows[0]['username'] ?? null,$rows[0]['password'] ?? null);
    }

    private static function validated($username,$password)
    {
        foreach (['username'=>$username,'password'=>$password] as $value) {
            if (!is_string($value) || !preg_match('/^[A-Za-z0-9]{8,32}$/D',$value)) {
                throw new \UnexpectedValueException('credential_reset_credentials_invalid');
            }
        }
        return ['username'=>$username,'password'=>$password];
    }
}
