<?php
// Source-level regression tests; no IDCsmart bootstrap, network, or business DB.
namespace IpipdStockSyncTests;

use server\ipipd\logic\StockSync;
use server\ipipd\logic\StockSyncPresenter;
use server\ipipd\logic\ProductListStockDisplay;

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$root=dirname(__DIR__,2);
spl_autoload_register(function ($class) use ($root) {
    $prefix='server\\ipipd\\';
    if (strpos($class,$prefix)===0) {
        $path=$root.'/public/plugins/server/ipipd/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
        if (is_file($path)) require $path;
    }
});

$passed=0;
$test=function($name,callable $fn) use (&$passed) {
    $fn();
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$eq=function($actual,$expected,$label='') {
    if ($actual!==$expected) {
        throw new \RuntimeException($label.' expected '.json_encode($expected).', got '.json_encode($actual));
    }
};

$test('SS01 product-list hook displays stock without synchronizing upstream stock',function() use($root,$eq){
    $hooks=file_get_contents($root.'/public/plugins/server/ipipd/hooks.php');
    $eq(strpos($hooks,"add_hook('product_left_join_append'")!==false,true,'list display hook');
    $eq((bool)preg_match('/product_left_join_append.*StockSync::refresh/m',$hooks),false,'no upstream refresh in list hook');
    $eq(strpos($hooks,"add_hook('five_minute_cron'")!==false,true,'cron hook');
});

$test('SS01A customer list exposes only positive IPIPD stock through native display flag',function() use($eq){
    $field='p.id,p.name,p.stock_control,p.qty';
    $params=['field'=>$field,'clientarea'=>true];
    ProductListStockDisplay::apply($params);
    $eq(strpos($params['field'],"s.module='ipipd' AND p.qty>0 THEN 1")!==false,true);
    $eq(strpos($params['field'],"WHEN s.module='ipipd' THEN 0")!==false,true);
    $eq(strpos($params['field'],'ELSE p.stock_control END AS stock_control')!==false,true);
});

$test('SS01B admin and non-matching product fields remain unchanged',function() use($eq){
    $adminField='p.id,p.stock_control,p.qty';
    $admin=['field'=>$adminField,'clientarea'=>false];
    ProductListStockDisplay::apply($admin);
    $eq($admin['field'],$adminField);
    $other=['field'=>'p.id,p.qty','clientarea'=>true];
    ProductListStockDisplay::apply($other);
    $eq($other['field'],'p.id,p.qty');
});

$test('SS02 stock task uses its own persisted status row',function() use($eq){
    $eq(StockSync::STATUS_ID,2);
});

$test('SS03 successful stock status is healthy',function() use($eq){
    $now=1700000000;
    $status=StockSyncPresenter::payload([
        'state'=>'success','last_started_at'=>$now-65,'last_finished_at'=>$now-60,
        'last_success_at'=>$now-60,'run_count'=>4,'scanned_product_count'=>20,
        'added_count'=>3,'pending_count'=>0,'message'=>'库存同步完成',
    ],true,$now);
    $eq($status['healthy'],true);
    $eq($status['state_label'],'正常');
    $eq($status['updated_count'],3);
    $eq(strpos($status['command'],'think cron')!==false,true);
});

$test('SS04 interrupted and overdue tasks are visible as errors',function() use($eq){
    $now=1700000000;
    $running=StockSyncPresenter::payload([
        'state'=>'running','last_started_at'=>$now-1900,'last_finished_at'=>0,
    ],true,$now);
    $eq($running['state'],'stale');
    $eq($running['state_label'],'异常·任务中断');
    $overdue=StockSyncPresenter::payload([
        'state'=>'success','last_started_at'=>$now-3100,'last_finished_at'=>$now-3000,
        'last_success_at'=>$now-3000,'message'=>'库存同步完成',
    ],true,$now);
    $eq($overdue['state'],'overdue');
    $eq($overdue['healthy'],false);
});

$test('SS05 partial task reports failed count without hiding successful updates',function() use($eq){
    $status=StockSyncPresenter::payload([
        'state'=>'partial','last_started_at'=>1700000000,'last_finished_at'=>1700000010,
        'scanned_product_count'=>20,'added_count'=>8,'pending_count'=>2,'message'=>'部分完成',
    ],true,1700000020);
    $eq($status['healthy'],false);
    $eq($status['failed_count'],2);
    $eq($status['updated_count'],8);
});

$test('SS06 admin API and status card are wired',function() use($root,$eq){
    $route=file_get_contents($root.'/public/plugins/server/ipipd/route.php');
    $ui=file_get_contents($root.'/public/plugins/addon/ipipd_manager/template/admin/index.html');
    $eq(strpos($route,"Route::get('stock-sync/status'")!==false,true);
    $eq(strpos($route,"Route::post('stock-sync/run'")!==false,true);
    $eq(strpos($ui,'id="ipipd-stock-sync"')!==false,true);
    $eq(strpos($ui,'立即同步库存')!==false,true);
    $eq(strpos($ui,'id="ipipd-stock-sync-command"')!==false,true);
});

$test('SS07 manual sync initializes its persisted status table',function() use($root,$eq){
    $source=file_get_contents($root.'/public/plugins/server/ipipd/logic/StockSync.php');
    $eq(strpos($source,'RouteSyncSchema::install();')!==false,true);
    $eq(
        strpos($source,'RouteSyncSchema::install();') <
        strpos($source,'self::markRunning($started, $source);'),
        true,
        'schema initialization must precede the first status write'
    );
});

echo 'STOCK SYNC RESULT passed='.$passed.' failed=0'.PHP_EOL;
