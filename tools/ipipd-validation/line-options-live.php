<?php
// Fixed sandbox-only, read-only diagnostic for one imported customer product.
if (PHP_SAPI !== 'cli' || getenv('IPIPD_LINE_OPTIONS_CHECK') !== '1') exit(2);
ini_set('display_errors', '0');

try {
    $site = 'D:/ipipd-local-validation-runtime/web-test-20260908';
    require $site.'/config.php';
    if (DATABASE_HOSTNAME !== '127.0.0.1' || (int)DATABASE_PORT !== 33571 ||
        DATABASE_NAME !== 'ipipd_validation_20260908_185256_194914') {
        throw new RuntimeException('scope');
    }
    define('IDCSMART_ROOT', $site.'/');
    define('WEB_ROOT', $site.'/public/');
    define('UPLOAD_DEFAULT', WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_HOST'] = '127.0.0.1:18731';
    $_SERVER['REQUEST_URI'] = '/';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    require $site.'/vendor/autoload.php';
    $app = new \think\App($site.'/');
    $app->debug(false);
    $app->initialize();
    spl_autoload_register(function ($class) use ($site) {
        $prefix = 'server\\ipipd\\';
        if (strpos($class, $prefix) === 0) {
            $file = $site.'/public/plugins/server/ipipd/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) require $file;
        }
    }, true, true);

    $productId = (int)($argv[1] ?? 8);
    $mapping = \think\facade\Db::name('module_ipipd_product')->where('product_id', $productId)->find();
    $product = \think\facade\Db::name('product')->where('id', $productId)->find();
    if (!$mapping || !$product || $product['type'] !== 'server' ||
        (int)$product['rel_id'] !== (int)$mapping['server_id']) {
        throw new RuntimeException('product mapping');
    }
    $server = \think\facade\Db::name('server')->where('id', (int)$mapping['server_id'])->find();
    if (!$server || $server['url'] !== 'https://api-sandbox.ipipd.com' || $server['module'] !== 'ipipd') {
        throw new RuntimeException('source');
    }
    $resource = json_decode($mapping['resource'], true);
    $client = \server\ipipd\logic\ServerProvider::client((int)$mapping['server_id']);
    $tags = $client->tags();
    $safeTags = [];
    foreach ($tags as $tag) {
        $safeTags[] = array_intersect_key($tag, array_flip(['code', 'name', 'description']));
    }
    $page = $client->lines([
        'countryCode' => $resource['countryCode'],
        'cityCode' => $resource['cityCode'],
        'businessType' => $resource['businessType'],
        'ispType' => $resource['ispType'],
        'tag' => $resource['tag'],
        'current' => 0,
        'size' => 100,
    ]);
    $availableRows = $client->available([
        'cityCode' => $resource['cityCode'],
        'businessType' => $resource['businessType'],
        'ispType' => $resource['ispType'],
        'tag' => $resource['tag'],
    ]);
    $safeAvailable = [];
    foreach ($availableRows as $row) {
        $safe = array_intersect_key($row, array_flip([
            'code', 'name', 'type', 'active', 'availableCount', 'cidrs',
        ]));
        $safe['record_keys'] = is_array($row) ? array_keys($row) : [];
        $safeAvailable[] = $safe;
    }
    $safeRecords = [];
    foreach ($page['records'] as $record) {
        $safe = array_intersect_key($record, array_flip([
            'id', 'name', 'lineName', 'countryCode', 'cityCode', 'businessTypeCode',
            'businessType', 'ispType', 'tag', 'active', 'quantity', 'cidrs', 'lineCidrs',
            'cidrList', 'ipRanges',
        ]));
        $safe['record_keys'] = array_keys($record);
        $safeRecords[] = $safe;
    }
    $optionError = null;
    try {
        $options = \server\ipipd\lib\LineOptions::forResource($client, $resource);
    } catch (Throwable $e) {
        $options = [];
        $optionError = ['class'=>get_class($e), 'message'=>$e->getMessage()];
    }
    $quote = null;
    $quoteError = null;
    try {
        $quote = (new \server\ipipd\logic\CartQuote())->calculate([
            'product' => $product,
            'qty' => 1,
            'scene' => 'buy',
            'custom' => ['days'=>30, 'ipipd_line_tag'=>$resource['tag'], 'ipipd_cidr'=>''],
        ]);
    } catch (Throwable $e) {
        $quoteError = ['class'=>get_class($e), 'message'=>$e->getMessage()];
    }
    echo json_encode([
        'product_id' => $productId,
        'resource' => $resource,
        'tags' => $safeTags,
        'available_records' => $safeAvailable,
        'line_total' => $page['total'],
        'line_records' => $safeRecords,
        'option_count' => count($options),
        'options' => $options,
        'option_error' => $optionError,
        'quote' => $quote,
        'quote_error' => $quoteError,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $e) {
    echo json_encode([
        'failed' => true,
        'class' => get_class($e),
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
    exit(1);
}
