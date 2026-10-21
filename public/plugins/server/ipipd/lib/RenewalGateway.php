<?php
namespace server\ipipd\lib;
interface RenewalGateway
{
    public function fingerprint();
    public function canSubmit();
    public function preflight(array $snapshot);
    public function renew(array $snapshot,$external);
    public function lookupRenewal(array $snapshot,$external,$orderNo);
}
