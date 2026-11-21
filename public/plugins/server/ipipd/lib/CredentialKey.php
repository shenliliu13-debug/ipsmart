<?php
namespace server\ipipd\lib;

/**
 * Derives the delivery-credential key from the current IDCsmart installation.
 *
 * IDCsmart already requires a unique AUTHCODE for each installation. Using it
 * here keeps credential encryption independent of upstream AppSecret rotation
 * while avoiding a second secret that administrators must deploy manually.
 */
final class CredentialKey
{
    const CONTEXT='ipipd-proxy-credentials-v2';

    public static function site($material=null)
    {
        if ($material===null) {
            $material=defined('AUTHCODE') ? (string)AUTHCODE : '';
        }
        if (!is_string($material) || trim($material)==='' || $material==='#authcode#') {
            return null;
        }
        return hash_hmac('sha256',self::CONTEXT,$material,true);
    }
}
