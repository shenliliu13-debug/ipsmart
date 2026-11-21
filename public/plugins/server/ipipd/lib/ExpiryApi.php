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
        $body=['proxyIds'=>[self::identifier($proxyId)],'current'=>0,'size'=>2];
        for($attempt=1;$attempt<=2;$attempt++) {
            try {
                $rows=$this->singlePage($this->post('/openapi/v2/static/instances',$body));
                return $rows ? $rows[0] : null;
            } catch (\DomainException $e) {
                $transient=strpos($e->getMessage(),'IPIPD 连接超时')===0 ||
                    strpos($e->getMessage(),'IPIPD 连接失败')===0;
                if($attempt===2 || !$transient) throw $e;
                // Instance search is read-only, so one bounded retry is safe.
                usleep(250000);
            }
        }
    }
}
