<?php
namespace server\ipipd\lib;

/** Read-only IPIPD v2 client. Deliberately exposes no purchase/renew method. */
class ApiClient
{
    private $baseUrl;
    private $appId;
    private $secret;
    private $transport;
    private $postTransport;
    private $clock;
    private $nonce;

    public function __construct($url, $appId, $secret, callable $transport = null, callable $clock = null, callable $nonce = null, callable $postTransport = null)
    {
        $url = rtrim((string)$url, '/');
        if (!in_array($url, ['https://api.ipipd.com', 'https://api-sandbox.ipipd.com'], true)) {
            throw new \InvalidArgumentException('API 地址只允许 IPIPD 官方生产或沙箱 HTTPS 地址');
        }
        if (!is_string($appId) || $appId === '' || strlen($appId) > 256 || preg_match('/[\x00-\x20\x7f]/', $appId)) {
            throw new \InvalidArgumentException('请在接口用户名中填写有效 AppId');
        }
        if (!is_string($secret) || $secret === '' || strlen($secret) > 4096) {
            throw new \InvalidArgumentException('请在接口密码中填写 AppSecret');
        }
        $this->baseUrl = $url;
        $this->appId = $appId;
        $this->secret = $secret;
        $this->transport = $transport ?: [self::class, 'curlGet'];
        $this->postTransport = $postTransport ?: [self::class, 'curlPost'];
        $this->clock = $clock ?: function () { return time(); };
        $this->nonce = $nonce ?: function () {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
            $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
            $hex = bin2hex($bytes);
            return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        };
    }

    public function __debugInfo() { return ['baseUrl' => $this->baseUrl, 'credentials' => '[REDACTED]']; }
    public function fingerprint() { return hash('sha256', $this->baseUrl . "\n" . $this->appId); }

    public function account()
    {
        $data = $this->get('/openapi/v2/account');
        if (!isset($data['userId'], $data['currency'], $data['status']) || !is_scalar($data['userId']) ||
            !is_string($data['currency']) || !is_string($data['status'])) {
            throw new \DomainException('IPIPD 账户响应字段不完整');
        }
        // Do not expose email, phone, secret, or the full upstream payload.
        return ['currency'=>$data['currency'], 'status'=>$data['status']];
    }

    public function tags() { return $this->listData('/openapi/v2/static/tags'); }
    public function businessTypes() { return $this->listData('/openapi/v2/static/business-types'); }
    public function locations() { return $this->listData('/openapi/v2/locations/tree', [], 20000); }
    /** Discovery metadata only. Never use these legacy line fields for orders. */
    public function availableLocations(array $query)
    {
        $filters=[];
        if (($query['ispType'] ?? '') !== '') {
            if (!in_array($query['ispType'],[1,2,'1','2'],true)) throw new \InvalidArgumentException('无效 ISP 类型');
            $filters['ispType']=(int)$query['ispType'];
        }
        if (($query['tag'] ?? '') !== '') $filters['tag']=CatalogRules::code($query['tag']);
        return $this->listData('/openapi/v2/static/lines/locations/available',$filters,20000);
    }
    public function available(array $query)
    {
        return $this->listData('/openapi/v2/static/locations/available', CatalogRules::query($query));
    }

    /**
     * Read-only line inventory. This is the documented line/cidr catalogue;
     * it never creates an upstream order. A product must keep the returned
     * business/tag/ISP identity when it later submits a purchase.
     */
    public function lines(array $query)
    {
        $body = [];
        foreach (['countryCode','cityCode'] as $field) {
            if (($query[$field] ?? '') !== '') $body[$field] = CatalogRules::code($query[$field]);
        }
        if (($body['countryCode'] ?? '') === '' && ($body['cityCode'] ?? '') === '') {
            throw new \InvalidArgumentException('线路查询必须指定国家或城市');
        }
        if (($query['businessType'] ?? '') !== '') $body['businessType'] = CatalogRules::code($query['businessType']);
        if (($query['tag'] ?? '') !== '') $body['tag'] = CatalogRules::code($query['tag']);
        if (!in_array($query['ispType'] ?? null, [1,2,'1','2'], true)) throw new \InvalidArgumentException('无效 ISP 类型');
        $body['ispType'] = (int)$query['ispType'];
        $body['current'] = isset($query['current']) ? (int)$query['current'] : 0;
        $body['size'] = isset($query['size']) ? (int)$query['size'] : 100;
        if ($body['current'] < 0 || $body['current'] > 100000 || $body['size'] < 1 || $body['size'] > 100) {
            throw new \InvalidArgumentException('线路分页参数无效');
        }
        $data = $this->post('/openapi/v2/static/lines', $body);
        if (!is_array($data) || !is_int($data['current'] ?? null) || !is_int($data['size'] ?? null) ||
            !is_int($data['total'] ?? null) || $data['current'] !== $body['current'] ||
            $data['size'] !== $body['size'] || $data['total'] < 0 || $data['total'] > 10000 ||
            !is_array($data['records'] ?? null) || count($data['records']) > $body['size']) {
            throw new \DomainException('IPIPD 线路列表格式异常或超过安全上限');
        }
        return $data;
    }

    private function listData($path, array $query = [], $limit = 1000)
    {
        $data = $this->get($path, $query);
        if (!is_array($data) || ($data !== [] && array_keys($data) !== range(0, count($data)-1)) || count($data)>$limit) {
            throw new \DomainException('IPIPD 列表格式异常或超过安全上限；未截断导入');
        }
        return $data;
    }

    private function get($path, array $query = [])
    {
        $timestamp = (string)call_user_func($this->clock);
        $nonce = (string)call_user_func($this->nonce);
        if (!preg_match('/^[0-9]{10,12}$/D', $timestamp) || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $nonce)) {
            throw new \DomainException('本地签名时间或随机数格式异常');
        }
        // All methods in this version are GET, with an empty body. Query is NOT signed.
        $signature = hash_hmac('sha256', 'GET'.$path.$timestamp.$nonce, $this->secret);
        $headers = ['Accept: application/json', 'X-API-AppId: '.$this->appId,
            'X-API-Timestamp: '.$timestamp, 'X-API-Nonce: '.$nonce, 'X-API-Signature: '.$signature];
        $url = $this->baseUrl.$path.($query ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        try { $response = call_user_func($this->transport, $url, $headers); }
        catch (\DomainException $e) { throw $e; }
        catch (\Throwable $e) { throw new \DomainException('IPIPD 连接失败；请检查网络、证书和接口设置'); }
        if (!is_array($response) || ($response['status'] ?? 0) !== 200 || !is_string($response['body'] ?? null)) {
            throw new \DomainException('IPIPD HTTP 请求未成功；没有获取有效目录');
        }
        if (strlen($response['body']) > 2097152) { throw new \DomainException('IPIPD 响应超过安全上限'); }
        $json = json_decode($response['body'], true, 64, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($json) ||
            ($json['success'] ?? null) !== true || ($json['code'] ?? null) !== 'SUCCESS' || !array_key_exists('data', $json)) {
            // Never echo upstream message/body: either can contain credentials or untrusted markup.
            throw new \DomainException('IPIPD 业务响应未成功；请核对 AppId、AppSecret、时间和请求条件');
        }
        return $json['data'];
    }

    private function post($path, array $body)
    {
        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if ($encoded === false || strlen($encoded) > 65536) throw new \DomainException('IPIPD 请求参数无效');
        $timestamp = (string)call_user_func($this->clock);
        $nonce = (string)call_user_func($this->nonce);
        if (!preg_match('/^[0-9]{10,12}$/D', $timestamp) || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $nonce)) {
            throw new \DomainException('本地签名时间或随机数格式异常');
        }
        $signature = hash_hmac('sha256', 'POST'.$path.$timestamp.$nonce.$encoded, $this->secret);
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-API-AppId: '.$this->appId,
            'X-API-Timestamp: '.$timestamp, 'X-API-Nonce: '.$nonce, 'X-API-Signature: '.$signature];
        try { $response = call_user_func($this->postTransport, $this->baseUrl.$path, $headers, $encoded); }
        catch (\DomainException $e) { throw $e; }
        catch (\Throwable $e) { throw new \DomainException('IPIPD 连接失败；请检查网络、证书和接口设置'); }
        if (!is_array($response) || ($response['status'] ?? 0) !== 200 || !is_string($response['body'] ?? null) || strlen($response['body']) > 2097152) {
            throw new \DomainException('IPIPD HTTP 请求未成功；没有获取有效线路');
        }
        $json = json_decode($response['body'], true, 64, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($json) ||
            ($json['success'] ?? null) !== true || ($json['code'] ?? null) !== 'SUCCESS' || !array_key_exists('data', $json)) {
            throw new \DomainException('IPIPD 线路响应未成功；请核对接口设置');
        }
        return $json['data'];
    }

    public static function curlGet($url, array $headers)
    {
        $handle = curl_init(); $body = '';
        try {
            $options = [CURLOPT_URL=>$url, CURLOPT_HTTPGET=>true,
                CURLOPT_HTTPHEADER=>$headers, CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20,
                CURLOPT_WRITEFUNCTION=>function ($ch, $chunk) use (&$body) {
                    if (strlen($body)+strlen($chunk)>2097152) { return 0; }
                    $body .= $chunk; return strlen($chunk);
                }];
            // The local validation fixture may opt into the machine's outbound
            // HTTP proxy. Production remains direct by default; no proxy is
            // accepted from request data or stored in the server record.
            $proxy = getenv('IPIPD_HTTP_PROXY');
            if ($proxy !== false && $proxy !== '') {
                $parts = parse_url($proxy);
                if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) ||
                    empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
                    (isset($parts['port']) && (!is_int($parts['port']) || $parts['port']<1 || $parts['port']>65535))) {
                    throw new \DomainException('本地代理配置无效');
                }
                $options[CURLOPT_PROXY] = $proxy;
                $options[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
            }
            curl_setopt_array($handle, $options);
            if (curl_exec($handle) === false) {
                if (curl_errno($handle) === CURLE_OPERATION_TIMEDOUT) {
                    throw new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
                }
                throw new \DomainException('IPIPD 连接失败；请检查网络、证书和接口设置');
            }
            return ['status'=>(int)curl_getinfo($handle, CURLINFO_HTTP_CODE), 'body'=>$body];
        } finally { curl_close($handle); }
    }

    public static function curlPost($url, array $headers, $body)
    {
        $handle = curl_init(); $response = '';
        try {
            $options = [CURLOPT_URL=>$url, CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body,
                CURLOPT_HTTPHEADER=>$headers, CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>20,
                CURLOPT_WRITEFUNCTION=>function ($ch, $chunk) use (&$response) {
                    if (strlen($response)+strlen($chunk)>2097152) return 0;
                    $response .= $chunk; return strlen($chunk);
                }];
            $proxy = getenv('IPIPD_HTTP_PROXY');
            if ($proxy !== false && $proxy !== '') {
                $parts = parse_url($proxy);
                if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) ||
                    empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
                    (isset($parts['port']) && (!is_int($parts['port']) || $parts['port']<1 || $parts['port']>65535))) {
                    throw new \DomainException('本地代理配置无效');
                }
                $options[CURLOPT_PROXY] = $proxy; $options[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
            }
            curl_setopt_array($handle, $options);
            if (curl_exec($handle) === false) {
                if (curl_errno($handle) === CURLE_OPERATION_TIMEDOUT) throw new \DomainException('IPIPD 连接超时；请检查服务器出网或代理设置');
                throw new \DomainException('IPIPD 连接失败；请检查网络、证书和接口设置');
            }
            return ['status'=>(int)curl_getinfo($handle, CURLINFO_HTTP_CODE), 'body'=>$response];
        } finally { curl_close($handle); }
    }
}
