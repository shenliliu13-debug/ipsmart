<?php
// Explicit, read-only sandbox check. No purchase, preview persistence or credential output.
if (PHP_SAPI !== 'cli' || getenv('IPIPD_CITY_CATALOG_CHECK') !== '1') exit(2);
ini_set('display_errors', '0');
try {
    $site = 'D:/ipipd-local-validation-runtime/web-test-20260908';
    require $site.'/config.php';
    if (DATABASE_HOSTNAME !== '127.0.0.1' || (int)DATABASE_PORT !== 33571 || DATABASE_NAME !== 'ipipd_validation_20260908_185256_194914') throw new RuntimeException('scope');
    define('IDCSMART_ROOT', $site.'/'); define('WEB_ROOT', $site.'/public/'); define('UPLOAD_DEFAULT', WEB_ROOT.'upload/common/default/');
    $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['HTTP_HOST']='127.0.0.1:18731'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
    require $site.'/vendor/autoload.php';
    $app = new \think\App($site.'/'); $app->debug(false); $app->initialize();
    spl_autoload_register(function ($class) use ($site) {
        $prefix='server\\ipipd\\';
        if (strpos($class,$prefix)===0) {
            $file=$site.'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
            if (is_file($file)) require $file;
        }
    },true,true);
    $server=\think\facade\Db::name('server')->where('id',7)->find();
    if (!$server || $server['url']!=='https://api-sandbox.ipipd.com' || $server['module']!=='ipipd') throw new RuntimeException('source');
    $api=\server\ipipd\logic\ServerProvider::client(7);
    $locations=\server\ipipd\lib\CatalogDirectory::locations($api->locations());
    $query=['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE'];
    $rows=\server\ipipd\lib\CatalogRules::rows(7,$query,$api->available($query));
    $names=array_column($locations['cities'],'name','code');
    $items=[];
    foreach ($rows as $row) {
        $resource=$row['resource'];
        if (isset($items[$resource['cityCode']])) throw new RuntimeException('duplicate city');
        $items[$resource['cityCode']]=[
            'city'=>$names[$resource['cityCode']] ?? $resource['cityCode'],
            'city_code'=>$resource['cityCode'], 'actual_business_type'=>$resource['businessType'],
            'available_count'=>$row['available_count']
        ];
    }
    echo json_encode(['environment'=>'sandbox','query'=>$query,'inventory_requests'=>1,'row_count'=>count($rows),'items'=>array_values($items)],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $e) {
    echo 'Read-only city catalog check failed: '.get_class($e).PHP_EOL; exit(1);
}
