<?php
use think\facade\Route;

// Same-origin admin only. No reflected CORS and no public procurement endpoints.
Route::group(DIR_ADMIN.'/v1/ipipd',function () {
    $controller='\\server\\ipipd\\controller\\admin\\CatalogController@';
    Route::get('options',$controller.'options');
    Route::post('initialize',$controller.'initializeSchema');
    Route::get('server/:server_id/dictionaries',$controller.'dictionaries');
    Route::get('server/:server_id/directory',$controller.'directory');
    Route::post('server/:server_id/preview',$controller.'preview');
    Route::post('server/:server_id/import',$controller.'import');
    Route::post('server/:server_id/append',$controller.'append');
    Route::get('operations','\\server\\ipipd\\controller\\admin\\OperationsController@index');
    Route::get('renewals','\\server\\ipipd\\controller\\admin\\OperationsController@renewals');
    Route::get('expiry/hosts','\\server\\ipipd\\controller\\admin\\ExpiryController@index');
    Route::get('expiry/host/:host_id','\\server\\ipipd\\controller\\admin\\ExpiryController@check');
    Route::get('route-sync/status','\\server\\ipipd\\controller\\admin\\RouteSyncController@status');
    Route::get('stock-sync/status','\\server\\ipipd\\controller\\admin\\StockSyncController@status');
    Route::post('stock-sync/run','\\server\\ipipd\\controller\\admin\\StockSyncController@run');
    Route::post('host/:host_id/recover','\\server\\ipipd\\controller\\admin\\OperationsController@recover');
    Route::post('client_menu',$controller.'createClientMenu');
    Route::post('server/:server_id/client_menu',$controller.'assignClientMenu');
    Route::get('version','\\server\\ipipd\\controller\\admin\\UpdateController@version');
    Route::get('update/token','\\server\\ipipd\\controller\\admin\\UpdateController@tokenStatus');
    Route::post('update/token','\\server\\ipipd\\controller\\admin\\UpdateController@saveToken');
    Route::post('update/token/clear','\\server\\ipipd\\controller\\admin\\UpdateController@clearToken');
    Route::get('update/check','\\server\\ipipd\\controller\\admin\\UpdateController@check');
    Route::post('update/apply','\\server\\ipipd\\controller\\admin\\UpdateController@apply');
    Route::post('update/upload','\\server\\ipipd\\controller\\admin\\UpdateController@upload');
})->middleware(\app\http\middleware\CheckAdmin::class);

// Anonymous, same-origin, read-only line/CIDR catalogue for published products.
// Quote, cart, delivery and renewal operations remain authenticated below.
Route::group('console/v1/ipipd/public',function () {
    Route::get('product/:product_id/options','\\server\\ipipd\\controller\\home\\ProductOptionsController@index');
})->middleware(\app\http\middleware\Check::class)
  ->middleware(\app\http\middleware\ParamFilter::class);

// Native customer authentication plus server-side host ownership checks. No reflected CORS.
Route::group('console/v1/ipipd',function () {
    // Retained for clients using the previous authenticated URL.
    Route::get('product/:product_id/options','\\server\\ipipd\\controller\\home\\ProductOptionsController@index');
    $controller='\\server\\ipipd\\controller\\home\\DeliveryController@';
    Route::get('host/:host_id/delivery',$controller.'status');
    Route::post('host/:host_id/credentials',$controller.'credentials');
    Route::post('host/:host_id/credentials/reset',$controller.'resetCredentials');
    Route::post('host/:host_id/credentials/reconcile',$controller.'reconcileCredentials');
    $renew='\\server\\ipipd\\controller\\home\\RenewalController@';
    Route::get('host/:host_id/renewals',$renew.'history');
    Route::post('host/:host_id/renewals/quote',$renew.'quote');
    Route::post('host/:host_id/renewals',$renew.'create');
})->middleware(\app\http\middleware\CheckHome::class);
