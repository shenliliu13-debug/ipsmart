<?php
// Native OrderModel methods are unmodified; these replace ONLY outbound/global dependencies.
namespace app\common\model;
function system_notice($params) { $GLOBALS['ipipd_native_notices'][]=$params['name']; }
function update_upstream_order_profit($id) {}
function hook_one($name,$params) { return []; }
function lang($key,$params=[]) { return $key; }
function add_task($params) { $GLOBALS['ipipd_native_tasks'][]=$params['type']; }
function hook($name,$params) {
    if ($name==='order_paid') { $GLOBALS['ipipd_native_purchase_service']->paid($params['id']); }
    if ($name==='order_paid' && isset($GLOBALS['ipipd_native_renewal_service'])) { $GLOBALS['ipipd_native_renewal_service']->paid($params['id']); }
    if ($name==='before_task_create') { \server\ipipd\logic\PurchaseStateGuard::beforeTask($params); }
    if ($name==='before_order_pay' && isset($GLOBALS['ipipd_purchase_test_hooks'][$name])) {
        return [call_user_func($GLOBALS['ipipd_purchase_test_hooks'][$name],$params)];
    }
    return [];
}
function configuration($key) {
    if (is_array($key)) { $result=[]; foreach ($key as $name) { $result[$name]=configuration($name); } return $result; }
    return $GLOBALS['ipipd_native_config'][$key] ?? 0;
}
function client_notice($params) { return (new ClientModel())->clientNotice($params); }
function request() { return new class { public $client_name='Local fixture'; public function ip() { return '127.0.0.1'; } public function remotePort() { return 0; } }; }
// ProductModel::settle uses the common namespace for the direct-purchase path.
function check_certification($clientId) { return $clientId===7; }
function generate_host_name($id) { return 'fixture-'.bin2hex(random_bytes(6)); }
function active_log($message,$type,$id) {}
function get_client_id() { return 7; }
function get_admin_id() { return 0; }
function update_credit($params) {
    if (!empty($GLOBALS['ipipd_fixture_credit_enabled'])) {
        $amount=(string)($params['amount'] ?? '');
        if(!preg_match('/^-?[0-9]+(?:\.[0-9]{1,2})?$/D',$amount))throw new \RuntimeException('fixture credit amount');
        $client=\think\facade\Db::name('client')->where('id',(int)($params['client_id'] ?? 0))->find();
        \think\facade\Db::name('client')->where('id',(int)$client['id'])
            ->update(['credit'=>bcadd((string)$client['credit'],$amount,2)]);
        return true;
    }
    throw new \RuntimeException('Fixture sentinel: payment guard must run before any credit mutation');
}

namespace server\ipipd\logic;
function configuration($key) { return \app\common\model\configuration($key); }
function client_notice($params) { return \app\common\model\client_notice($params); }
