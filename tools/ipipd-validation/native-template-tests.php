<?php
// Exercise the development site's real template resolver without a database.
if (PHP_SAPI !== 'cli') exit(1);
define('WEB_ROOT', dirname(__DIR__, 2).'/public/');
require dirname(__DIR__, 2).'/app/common/logic/ModuleLogic.php';
require WEB_ROOT.'plugins/server/ipipd/logic/NativePurchase.php';

use server\ipipd\logic\NativePurchase;

$themes = ['cart_theme'=>'default', 'clientarea_theme'=>'default',
    'cart_theme_mobile'=>'default', 'clientarea_theme_mobile'=>'default'];
$mobile = false;
$admin = false;
function configuration($key) { return $GLOBALS['themes'][$key] ?? ''; }
function use_mobile() { return $GLOBALS['mobile']; }
function request() {
    return new class {
        public function param($key) { return $key === 'flag' && $GLOBALS['admin'] ? 'true' : 'false'; }
    };
}
function expectTemplate($name, $id, $path) {
    $view = NativePurchase::view($id);
    if ($view['template'] !== $path || $view['vars']['ipipd_product_id'] !== $id
        || !is_readable(WEB_ROOT.'plugins/server/ipipd/'.$path)) throw new RuntimeException($name);
    echo "PASS ".$name.PHP_EOL;
}

$legacy = 'template/client/order.html';
expectTemplate('Default PC checkout',31,'template/cart/pc/default/goods.html');
expectTemplate('Any valid product uses the native template',42,'template/cart/pc/default/goods.html');
$mobile = true;
expectTemplate('Default mobile checkout',30,'template/cart/mobile/default/goods.html');
$themes['cart_theme_mobile'] = 'missing_ipd_fixture';
expectTemplate('Other mobile theme uses default',30,'template/cart/mobile/default/goods.html');
$themes['cart_theme_mobile'] = 'cra1';
expectTemplate('CRA1 mobile checkout',30,'template/cart/mobile/default/goods.html');
$mobile = false;
$themes['cart_theme'] = 'cra1';
expectTemplate('CRA1 PC checkout',31,'template/cart/pc/default/goods.html');
$themes['cart_theme'] = 'missing_ipd_fixture';
expectTemplate('Other PC theme uses default',31,'template/cart/pc/default/goods.html');
$themes['cart_theme'] = 'default';
$admin = true;
expectTemplate('Admin order iframe',31,$legacy);
$admin = false;
expectTemplate('Invalid product falls back',0,$legacy);
