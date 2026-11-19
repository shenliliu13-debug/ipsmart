<?php
namespace server\ipipd\lib;

interface PurchaseGateway
{
    public function fingerprint();
    public function canSubmit();
    public function preflight(array $snapshot);
    public function create(array $snapshot,$external);
    public function lookup(array $snapshot,$external,$orderNo);
    public function lookupByOrderNo(array $snapshot,$orderNo);
}
