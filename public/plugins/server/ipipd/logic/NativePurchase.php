<?php
namespace server\ipipd\logic;

use app\common\logic\ModuleLogic;

/** Use IDCsmart's cart template selection, including installed theme overrides. */
final class NativePurchase
{
    public static function view(int $productId): array
    {
        $legacy = 'template/client/order.html';
        $vars = [
            'ipipd_product_id' => $productId,
            'ipipd_order_template' => dirname(__DIR__).'/'.$legacy,
            'ipipd_default_cart_template' => dirname(__DIR__).'/template/cart/pc/default/goods.html',
        ];
        $fallback = ['template' => $legacy, 'vars' => $vars];
        $ids = array_map('trim', explode(',', (string)getenv('IPIPD_NATIVE_PURCHASE_PRODUCTS')));
        if ($productId < 1 || !in_array((string)$productId, $ids, true)) return $fallback;
        try {
            // Admin order iframes use a separate purchase flow.
            if (request()->param('flag') === 'true' || !method_exists(ModuleLogic::class, 'moduleDefaultView')) {
                return $fallback;
            }
            $view = (new ModuleLogic())->moduleDefaultView([
                'module' => 'ipipd',
                'template_dir' => 'cart',
                'file' => 'goods.html',
            ]);
            $path = $view['template'] ?? '';
            if (!is_string($path) || !preg_match('~^template/cart/(pc|mobile)/[A-Za-z0-9_-]+/goods\.html$~D', $path)
                || !is_readable(dirname(__DIR__).'/'.$path)) return $fallback;
            // An untested third-party shell can opt in by shipping its own IPD template.
            if (substr($path, -strlen('/default/goods.html')) === '/default/goods.html') {
                $suffix = strpos($path, 'template/cart/mobile/') === 0 ? '_mobile' : '';
                if ((configuration('cart_theme'.$suffix) ?: 'default') !== 'default'
                    || (configuration('clientarea_theme'.$suffix) ?: 'default') !== 'default'
                    || !is_readable($vars['ipipd_default_cart_template'])) return $fallback;
            }
            $view['vars'] = $vars;
            return $view;
        } catch (\Throwable $e) {
            error_log('IPD cart template unavailable, using the standard IPD form.');
            return $fallback;
        }
    }
}
