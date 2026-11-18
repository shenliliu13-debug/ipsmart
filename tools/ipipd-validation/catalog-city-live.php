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
    $serverId=0;$api=null;$rows=null;
    $query=['countryCode'=>'USA','ispType'=>2,'tag'=>'NONE'];
    foreach(\think\facade\Db::name('server')->where('module','ipipd')->where('url','https://api-sandbox.ipipd.com')
        ->where('status',1)->where('upstream_use',0)->order('id')->select()->toArray() as $server) {
        try {
            $candidate=\server\ipipd\logic\ServerProvider::client((int)$server['id']);
            $candidateRows=\server\ipipd\lib\CatalogRules::rows((int)$server['id'],$query,$candidate->available($query));
            if($candidateRows){$serverId=(int)$server['id'];$api=$candidate;$rows=$candidateRows;break;}
        } catch(Throwable $ignored) {}
    }
    if(!$serverId||!$api||!$rows)throw new RuntimeException('No readable sandbox inventory source');
    $locations=\server\ipipd\lib\CatalogDirectory::locations($api->locations());
    $names=array_column($locations['cities'],'name','code');
    $items=[];
    foreach ($rows as $row) {
        $resource=$row['resource'];
        $cityCode=$resource['cityCode'];
        if(!isset($items[$cityCode])) {
            $items[$cityCode]=[
                'city'=>$names[$cityCode] ?? $cityCode,
                'city_code'=>$cityCode,
                'variants'=>[],
                'max_available_count'=>0,
            ];
        }
        $items[$cityCode]['variants'][]=[
            'business_type'=>$resource['businessType'],
            'isp_type'=>$resource['ispType'],
            'tag'=>$resource['tag'],
            'available_count'=>$row['available_count'],
        ];
        $items[$cityCode]['max_available_count']=max($items[$cityCode]['max_available_count'],$row['available_count']);
    }
    foreach($items as &$item)$item['variant_count']=count($item['variants']);
    unset($item);
    echo json_encode(['environment'=>'sandbox','server_id'=>$serverId,'query'=>$query,'inventory_requests'=>1,'route_count'=>count($rows),'city_group_count'=>count($items),'items'=>array_values($items)],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $e) {
    echo 'Read-only city catalog check failed: '.get_class($e).PHP_EOL; exit(1);
}
