<?php
namespace server\ipipd\lib;

/** V2 purchase transport. Writes require explicit opt-in; never retries a POST. */
class PurchaseApi implements PurchaseGateway
{
    private $url,$app,$secret,$read,$transport,$writes,$clock,$nonce;
    public function __construct($url,$app,$secret,$writes=false,callable $transport=null,callable $getTransport=null,callable $clock=null,callable $nonce=null)
    {
        $this->read=new ApiClient($url,$app,$secret,$getTransport);
        $this->url=rtrim($url,'/'); $this->app=$app; $this->secret=$secret; $this->writes=$writes===true;
        $this->transport=$transport ?: [self::class,'curlPost']; $this->clock=$clock ?: function () { return time(); };
        $this->nonce=$nonce ?: function () {
            $b=random_bytes(16); $b[6]=chr((ord($b[6])&15)|64); $b[8]=chr((ord($b[8])&63)|128); $h=bin2hex($b);
            return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
        };
    }
    public function __debugInfo() { return ['url'=>$this->url,'writes'=>$this->writes,'credentials'=>'[REDACTED]']; }
    public function fingerprint() { return $this->read->fingerprint(); }
    // Read-only geographic labels for display; no procurement or product-table writes.
    public function locations() { return $this->read->locations(); }
    public function canSubmit() { return $this->writes; }
    public function verifyLineSelection(array $resource, $tag, $cidr='')
    {
        return LineOptions::selected($this->read, $resource, $tag, $cidr);
    }
    public function preflight(array $snapshot)
    {
        $account=$this->read->account();
        if ($account['status']!=='ACTIVE' || $account['currency']!==$snapshot['currency']) { throw new \DomainException('账户状态或币种不匹配'); }
        $r=$snapshot['resource'];
        $rows=$this->read->available(['cityCode'=>$r['cityCode'],'ispType'=>$r['ispType'],'tag'=>$r['tag'],'businessType'=>$r['businessType']]);
        $rows=CatalogRules::rows(1,['cityCode'=>$r['cityCode'],'ispType'=>$r['ispType'],'tag'=>$r['tag'],'businessType'=>$r['businessType']],$rows);
        if (count($rows)!==1 || $rows[0]['resource']['countryCode']!==$r['countryCode']) { throw new \DomainException('指定资源暂无可用库存'); }
        if (!empty($r['line_id']) || !empty($r['cidr'])) {
            $selected=$this->verifyLineSelection($r,$r['tag'],$r['cidr'] ?? '');
            if (!empty($r['line_id']) && $selected['line_id']!==$r['line_id']) throw new \DomainException('指定线路已变更，请重新选择');
        }
    }
    public function create(array $snapshot,$external)
    {
        if (!$this->writes) { throw new \DomainException('上游采购写请求尚未启用'); }
        $r=$snapshot['resource'];
        if (!in_array($snapshot['days'],[30,60,90],true)) { throw new \DomainException('采购周期无效'); }
        $body=['cityCode'=>CatalogRules::code($r['cityCode']),'businessType'=>CatalogRules::code($r['businessType']),
            'ispType'=>$r['ispType'],'tag'=>CatalogRules::code($r['tag']),'quantity'=>1,'days'=>$snapshot['days'],
            'orderNo'=>self::identifier($external),'isTest'=>false];
        if (!empty($r['cidr'])) $body['cidr']=$r['cidr'];
        $data=$this->post('/openapi/v2/static/orders/create',$body);
        if (!is_array($data)) { throw new \DomainException('订单受理响应无效'); }
        // Even a completed-looking create response is NOT delivery evidence.
        return self::identifier($data['orderNo'] ?? null);
    }
    public function lookup(array $snapshot,$external,$orderNo)
    {
        $body=['externalOrderNo'=>self::identifier($external),'current'=>0,'size'=>2];
        if ($orderNo!=='') { $body['orderNo']=self::identifier($orderNo); }
        return $this->lookupOrder($snapshot,$body,$external,$orderNo);
    }
    /** Administrator-confirmed reconciliation of an order created in the upstream console. */
    public function lookupByOrderNo(array $snapshot,$orderNo)
    {
        $orderNo=self::identifier($orderNo);
        return $this->lookupOrder($snapshot,['orderNo'=>$orderNo,'current'=>0,'size'=>2],null,$orderNo);
    }
    protected function lookupOrder(array $snapshot,array $body,$external,$orderNo)
    {
        $orders=$this->singlePage($this->post('/openapi/v2/static/orders',$body));
        if (!$orders) { return null; }
        $order=$orders[0];
        if (($external!==null && ($order['externalOrderNo'] ?? null)!==$external) ||
            ($orderNo!=='' && ($order['orderNo'] ?? null)!==$orderNo)) {
            throw new \UnexpectedValueException('order_identity_mismatch');
        }
        $instance=null;
        if (($order['status'] ?? null)===3) {
            $instances=$this->singlePage($this->post('/openapi/v2/static/instances',[
                'orderNo'=>self::identifier($order['orderNo']),'current'=>0,'size'=>2]));
            $instance=$instances ? $instances[0] : null;
        }
        return ['order'=>$order,'instance'=>$instance];
    }
    protected function singlePage($data)
    {
        if (!is_array($data) || !is_int($data['total'] ?? null) || $data['total']<0 || $data['total']>1 ||
            ($data['current'] ?? null)!==0 || ($data['size'] ?? null)!==2 || !is_array($data['records'] ?? null) ||
            count($data['records'])!==$data['total'] || ($data['records']!==[] && array_keys($data['records'])!==[0])) {
            // Expected a SINGLE order/instance. Never truncate duplicates or assume page 1 is complete.
            throw new \UnexpectedValueException('ambiguous_or_invalid_search_page');
        }
        return $data['records'];
    }
    public static function identifier($value)
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D',$value)) { throw new \UnexpectedValueException('invalid_upstream_identifier'); }
        return $value;
    }
    protected function accountInfo() { return $this->read->account(); }
    protected function post($path,array $data)
    {
        $body=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $time=(string)call_user_func($this->clock); $nonce=(string)call_user_func($this->nonce);
        if ($body===false || !preg_match('/^[0-9]{10,12}$/D',$time) || !preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di',$nonce)) { throw new \DomainException('请求签名参数无效'); }
        $headers=['Accept: application/json','Content-Type: application/json','X-API-AppId: '.$this->app,
            'X-API-Timestamp: '.$time,'X-API-Nonce: '.$nonce,'X-API-Signature: '.hash_hmac('sha256','POST'.$path.$time.$nonce.$body,$this->secret)];
        try { $reply=call_user_func($this->transport,$this->url.$path,$headers,$body); }
        catch (\DomainException $e) {
            // Transport methods only expose fixed, safe messages. Keeping them
            // lets the administrator distinguish a timeout or TLS problem from
            // an upstream business response without exposing request details.
            if (strpos($e->getMessage(),'IPIPD ')!==0) {
                throw new \DomainException('IPIPD 请求结果未知，请稍后重试或查单核实');
            }
            throw $e;
        }
        catch (\Throwable $e) { throw new \DomainException('IPIPD 请求结果未知，请稍后重试或查单核实'); }
        if (!is_array($reply) || !is_string($reply['body'] ?? null)) {
            throw new \DomainException('IPIPD 响应格式异常，请核对接口配置和服务器时间');
        }
        if (strlen($reply['body'])>2097152) {
            throw new \DomainException('IPIPD 响应超过安全上限，未继续处理');
        }
        $json=json_decode($reply['body'],true,64,JSON_BIGINT_AS_STRING);
        $status=(int)($reply['status'] ?? 0);
        if (in_array($status,[401,403],true)) {
            throw new \DomainException('IPIPD 鉴权失败，请检查接口 AppId、AppSecret 和服务器时间');
        }
        if ($status===429) {
            throw new \DomainException('IPIPD 请求过于频繁，请稍后重试');
        }
        if ($status>=500) {
            throw new \DomainException('IPIPD 服务暂时异常（HTTP '.$status.'），请稍后重试');
        }
        if (is_array($json) && ($json['success'] ?? null)===false &&
            is_string($json['code'] ?? null) && $json['code']!=='' &&
            is_string($json['message'] ?? null)) {
            // A valid documented business rejection proves the create request
            // was not accepted. Surface only a fixed safe classification; never
            // expose arbitrary upstream text to the administrator.
            $evidence=$json['code'].' '.$json['message'];
            $safeCode=preg_match('/INSUFF|BALANCE|余额|资金/i',$evidence) ? 'UPSTREAM_INSUFFICIENT_BALANCE' : 'UPSTREAM_REJECTED';
            throw new PurchaseRejectedException($safeCode);
        }
        if ($status!==200) {
            throw new \DomainException('IPIPD HTTP 请求失败（状态 '.$status.'），请稍后重试');
        }
        if (!is_array($json) || ($json['success'] ?? null)!==true ||
            ($json['code'] ?? null)!=='SUCCESS' || !array_key_exists('data',$json)) {
            // Timeouts, server errors and malformed/ambiguous responses require
            // authoritative lookup and must never be retried as a new order.
            throw new \DomainException('IPIPD 响应内容异常，请核对接口配置和服务器时间');
        }
        return $json['data'];
    }
    public static function curlPost($url,array $headers,$body)
    {
        $ch=curl_init(); $response='';
        try {
            $options=[CURLOPT_URL=>$url,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,
                CURLOPT_WRITEFUNCTION=>function ($h,$chunk) use (&$response) { if (strlen($response)+strlen($chunk)>2097152) { return 0; } $response.=$chunk; return strlen($chunk); }];
            $options=array_replace($options,ApiClient::outboundProxyOptions());
            curl_setopt_array($ch,$options);
            if (curl_exec($ch)===false) {
                if (curl_errno($ch)===CURLE_OPERATION_TIMEDOUT) {
                    throw new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
                }
                throw new \DomainException('IPIPD 连接失败；请检查服务器网络、DNS 和证书');
            }
            return ['status'=>(int)curl_getinfo($ch,CURLINFO_HTTP_CODE),'body'=>$response];
        } finally { curl_close($ch); }
    }
}
