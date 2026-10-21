<?php
// Authentication/configuration/outbound dependencies only. Cart and order models stay unmodified.
namespace app\home\model;
function get_client_id() { return 7; }
function cookie($name,$value=null,$options=null) { return null; }
function lang($key,$params=[]) { return $key; }
function check_certification($clientId) { return true; }
function request() { return (object)['is_api'=>false,'client_name'=>'Local fixture']; }
function generate_host_name($id) { return 'fixture-'.bin2hex(random_bytes(6)); }
function configuration($key) { return \app\common\model\configuration($key); }
function active_log($message,$type,$id) { /* Deliberately no real audit sink. */ }
function update_upstream_order_profit($id) {}
function system_notice($params) { $GLOBALS['ipipd_cart_notices'][]=$params['name']; }
function hook_one($name,$params) { return []; }
function hook($name,$params) {
    if (isset($GLOBALS['ipipd_cart_before_hook'])) { call_user_func($GLOBALS['ipipd_cart_before_hook'],$name,$params); }
    if (isset($GLOBALS['ipipd_purchase_test_hooks'][$name])) {
        call_user_func($GLOBALS['ipipd_purchase_test_hooks'][$name],$params);
    }
    if (isset($GLOBALS['ipipd_cart_after_hook'])) { call_user_func($GLOBALS['ipipd_cart_after_hook'],$name,$params); }
    return [];
}

namespace app\common\logic;
function app($service) {
    if ($service!=='http') { throw new \RuntimeException('Unexpected fixture service'); }
    return new class { public function getName() { return 'home'; } };
}
function hook_one($name,$params) { return []; }
