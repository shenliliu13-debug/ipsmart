<?php
namespace server\ipipd\lib;

/** Monitoring uses only the instance search endpoint. Never creates or renews an order. */
class ExpiryApi extends PurchaseApi
{
    public function __construct($url,$app,$secret,callable $transport=null)
    {
        parent::__construct($url,$app,$secret,false,$transport);
    }
    public function inspect($proxyId)
    {
        $rows=$this->singlePage($this->post('/openapi/v2/static/instances',[
            'proxyIds'=>[self::identifier($proxyId)],'current'=>0,'size'=>2]));
        return $rows ? $rows[0] : null;
    }
}
