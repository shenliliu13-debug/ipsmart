<?php
// Explicit, opt-in LIVE sandbox check. No app bootstrap, DB connection or purchase methods.
if (PHP_SAPI !== 'cli') { exit; }
spl_autoload_register(function ($class) {
    $prefix = 'server\\ipipd\\';
    if (strpos($class, $prefix) === 0) {
        $path = dirname(__DIR__, 2).'/public/plugins/server/ipipd/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) { require $path; }
    }
});
use server\ipipd\lib\ApiClient;
use server\ipipd\lib\CatalogRules;

$appid = getenv('IPIPD_SANDBOX_APP_ID');
$secret = getenv('IPIPD_SANDBOX_APP_SECRET');
putenv('IPIPD_SANDBOX_APP_ID');
putenv('IPIPD_SANDBOX_APP_SECRET');
$report = ['php'=>PHP_VERSION, 'target'=>'https://api-sandbox.ipipd.com', 'scope'=>'GET only; no database or procurement', 'checks'=>[]];
$diagnostic = [];
try {
    if (!$appid || !$secret) { throw new RuntimeException('Missing temporary sandbox environment credentials'); }
    $transport = function ($url, $headers) use (&$diagnostic) {
        $path = parse_url($url, PHP_URL_PATH);
        $allowed = ['/openapi/v2/account', '/openapi/v2/static/tags', '/openapi/v2/static/business-types', '/openapi/v2/static/locations/available'];
        if (parse_url($url, PHP_URL_HOST) !== 'api-sandbox.ipipd.com' || !in_array($path, $allowed, true)) {
            throw new RuntimeException('Sandbox scope violation');
        }
        $diagnostic = ['path'=>$path];
        $response = ApiClient::curlGet($url, $headers);
        $diagnostic['http_status'] = $response['status'];
        $body = json_decode($response['body'], true);
        $diagnostic['json_valid'] = json_last_error() === JSON_ERROR_NONE;
        if (is_array($body) && is_string($body['code'] ?? null) && preg_match('/^[A-Z][A-Z0-9_]{1,47}$/D', $body['code'])) {
            $diagnostic['business_code'] = $body['code'];
        }
        // Do not record raw responses, headers, user identity, contact details or secrets.
        return $response;
    };
    $client = new ApiClient($report['target'], $appid, $secret, $transport);
    unset($appid, $secret);
    $client->account();
    $report['checks'][] = ['name'=>'account', 'passed'=>true, 'transport'=>$diagnostic];
    $tags = $client->tags();
    $report['checks'][] = ['name'=>'tags', 'passed'=>true, 'count'=>count($tags), 'transport'=>$diagnostic];
    $businesses = $client->businessTypes();
    $report['checks'][] = ['name'=>'business_types', 'passed'=>true, 'count'=>count($businesses), 'transport'=>$diagnostic];
    $codes = array_column($tags, 'code');
    if (!$codes) { throw new RuntimeException('No available tags; inventory check not attempted'); }
    $tag = in_array('NONE', $codes, true) ? 'NONE' : $codes[0];
    $query = ['countryCode'=>'USA', 'ispType'=>2, 'tag'=>CatalogRules::code($tag)];
    $rows = $client->available($query);
    $normalized = CatalogRules::rows(1, $query, $rows);
    $report['checks'][] = ['name'=>'available_locations', 'passed'=>true, 'query'=>$query,
        'returned_rows'=>count($rows), 'in_stock_rows'=>count($normalized), 'transport'=>$diagnostic];
    $report['passed'] = true;
} catch (Throwable $e) {
    $report['passed'] = false;
    $report['failed_request'] = $diagnostic;
    // Fixed errors only; exceptions/stack traces can contain credential arguments.
    $report['error'] = 'Sandbox verification incomplete; inspect sanitized status or local TLS/network configuration. No write request was sent.';
}
unset($client, $appid, $secret);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($report['passed'] ? 0 : 1);
