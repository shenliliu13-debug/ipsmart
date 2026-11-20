<?php
namespace server\ipipd\lib;

/**
 * A documented, definitive upstream business rejection. Unlike transport
 * failures, this response proves that no successful purchase was accepted.
 */
class PurchaseRejectedException extends \DomainException
{
    private $safeCode;

    public function __construct($safeCode)
    {
        $allowed=[
            'UPSTREAM_INSUFFICIENT_BALANCE',
            'UPSTREAM_REJECTED',
        ];
        $this->safeCode=in_array($safeCode,$allowed,true) ? $safeCode : 'UPSTREAM_REJECTED';
        parent::__construct('上游明确拒绝开通');
    }

    public function safeCode()
    {
        return $this->safeCode;
    }
}
