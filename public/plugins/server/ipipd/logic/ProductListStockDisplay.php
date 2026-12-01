<?php
namespace server\ipipd\logic;

/**
 * Reconciles native product-list stock display with IPIPD's payment-first flow.
 *
 * IDCsmart renders a stock badge and disables buying when stock_control=1 and
 * qty<=0. IPIPD keeps stock_control=0 in storage so a stale zero snapshot does
 * not block a customer from paying before upstream fulfillment. For the customer
 * product list only, expose positive IPIPD stock through the native badge while
 * leaving zero-stock products unrestricted. Cart, checkout and payment continue
 * to use the persisted native fields and IPIPD's targeted stock refresh.
 */
final class ProductListStockDisplay
{
    private const STOCK_CONTROL_FIELD = 'p.stock_control';

    private const DISPLAY_EXPRESSION =
        "CASE WHEN s.module='ipipd' AND p.qty>0 THEN 1 ".
        "WHEN s.module='ipipd' THEN 0 ELSE p.stock_control END AS stock_control";

    public static function apply(array &$params): void
    {
        if (empty($params['clientarea'])) return;
        $field=$params['field'] ?? null;
        if (!is_string($field) || substr_count($field,self::STOCK_CONTROL_FIELD)!==1) return;
        $params['field']=str_replace(
            self::STOCK_CONTROL_FIELD,
            self::DISPLAY_EXPRESSION,
            $field
        );
    }
}
