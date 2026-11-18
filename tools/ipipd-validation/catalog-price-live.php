<?php
// Explicit, fixed-sandbox, read-only check that a new resource preview carries
// the documented upstream line price. Never imports, purchases, or prints credentials.
if (PHP_SAPI !== 'cli' || getenv('IPIPD_CATALOG_PRICE_CHECK') !== '1') exit(2);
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

    $query = ['countryCode'=>'USA', 'ispType'=>2, 'tag'=>'NONE'];
    $servers = \think\facade\Db::name('server')
        ->where('module', 'ipipd')
        ->where('url', 'https://api-sandbox.ipipd.com')
        ->where('status', 1)
        ->where('upstream_use', 0)
        ->order('id')
        ->select()
        ->toArray();
    $serverId = 0;
    $client = null;
    $target = null;
    foreach ($servers as $server) {
        $candidateId = (int)$server['id'];
        try {
            $candidateClient = \server\ipipd\logic\ServerProvider::client($candidateId);
            $available = \server\ipipd\lib\CatalogRules::rows($candidateId, $query, $candidateClient->available($query));
        } catch (Throwable $e) {
            // Other fixed-sandbox rows may retain obsolete test credentials. Only
            // the row that returns current inventory can participate in this check.
            continue;
        }
        $mapped = [];
        foreach (\think\facade\Db::name('module_ipipd_product')->where('server_id', $candidateId)->select()->toArray() as $row) {
            $mapped[(string)$row['resource_key']] = true;
        }
        foreach ($available as $row) {
            if (!isset($mapped[$row['key']])) {
                $serverId = $candidateId;
                $client = $candidateClient;
                $target = $row;
                break 2;
            }
        }
    }
    if (!$target) throw new RuntimeException('No unmapped in-stock sandbox resource is available');

    $productCount = (int)\think\facade\Db::name('product')->count();
    $operationCount = (int)\think\facade\Db::name('module_ipipd_operation')->count();
    $deliveryCount = (int)\think\facade\Db::name('module_ipipd_delivery')->count();
    $service = new \server\ipipd\lib\CatalogService(
        $client,
        new \server\ipipd\logic\ThinkCatalogRepository(),
        $serverId,
        1
    );
    $preview = $service->preview([
        'cityCode'=>$target['resource']['cityCode'],
        'ispType'=>2,
        'tag'=>'NONE',
    ]);
    $priced = null;$pricedVariant=null;
    foreach ($preview['rows'] as $row) {
        foreach($row['variants'] ?? [] as $variant) {
            if($variant['key']===$target['key']) { $priced=$row; $pricedVariant=$variant; break 2; }
        }
    }
    if (!$priced || !$pricedVariant || empty($pricedVariant['upstream_price']) || empty($pricedVariant['currency'])) {
        throw new RuntimeException('Preview did not include a trustworthy upstream price');
    }
    if ((float)$pricedVariant['upstream_price'] <= 0 || !preg_match('/^[A-Z]{3}$/D', $pricedVariant['currency'])) {
        throw new RuntimeException('Preview price or currency is invalid');
    }
    if ((int)\think\facade\Db::name('product')->count() !== $productCount ||
        (int)\think\facade\Db::name('module_ipipd_operation')->count() !== $operationCount ||
        (int)\think\facade\Db::name('module_ipipd_delivery')->count() !== $deliveryCount) {
        throw new RuntimeException('Read-only price preview changed business records');
    }
    echo json_encode([
        'environment'=>'sandbox',
        'server_id'=>$serverId,
        'query'=>['cityCode'=>$target['resource']['cityCode'], 'ispType'=>2, 'tag'=>'NONE'],
        'group_resource'=>$priced['resource'],
        'variant_count'=>count($priced['variants']),
        'variant_business_type'=>$pricedVariant['businessType'],
        'variant_isp_type'=>$pricedVariant['ispType'],
        'variant_tag'=>$pricedVariant['tag'],
        'available_count'=>$pricedVariant['available_count'],
        'upstream_price'=>$pricedVariant['upstream_price'],
        'currency'=>$pricedVariant['currency'],
        'products_created'=>0,
        'procurement_or_delivery_created'=>0,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $e) {
    echo json_encode([
        'failed'=>true,
        'class'=>get_class($e),
        'message'=>$e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
    exit(1);
}
