<?php
// Isolated diagnostic: executes selected ORIGINAL method bodies, with fake dependencies.
// Does not bootstrap IDCsmart, connect to its database, or invoke an HTTP client.
namespace {
    function ipipd_validation_probe_CreateAccount($params) {
        return \IpipdValidation\State::$reply;
    }
}
namespace IpipdValidation {
    class State {
        public static $host, $product, $renew, $order, $reply, $adapter;
        public static $events = [], $callbacks = [], $items = [], $savedItems = [];
    }
    class Row extends \ArrayObject {
        public function __construct($data = []) { parent::__construct($data, \ArrayObject::ARRAY_AS_PROPS); }
        public function save($data) { foreach ($data as $k => $v) { $this[$k] = $v; } }
        public function getModule() { return 'ipipd_validation_probe'; }
    }
    class HostModel extends Row {
        public function find($id = null) { return State::$host; }
        public function update($data, $where) { State::$host->save($data); }
        public function alias($x) { return $this; }
        public function field($x) { return $this; }
        public function leftjoin($x, $y) { return $this; }
        public function where($x, $y) { return $this; }
        public function getModuleParams() { return []; }
        public function getCreateAccountLock($id) { return ['status' => 200]; }
        public function clearCreateAccountLock($id) {}
        public function failedActionHandle($data) { State::$events[] = 'failed:' . $data['action']; }
    }
    class ProductModel { public function find($id) { return State::$product; } }
    class EmptyQuery {
        public function where(...$args) { return $this; }
        public function find() { return null; }
    }
    class UpstreamProductModel {
        public static function where(...$args) { return new EmptyQuery(); }
    }
    class PluginModel extends UpstreamProductModel {}
    class OrderItemModel extends EmptyQuery {
        public function select() { return State::$items; }
        public function saveAll($items) { State::$savedItems = $items; }
    }
    class RenewalBase {
        public function find($id) { return State::$renew; }
        public function startTrans() { State::$events[] = 'transaction:start'; }
        public function commit() { State::$events[] = 'transaction:commit'; }
        public function rollback() { State::$events[] = 'transaction:rollback'; }
    }
    class OrderBase {
        public function find($id) { return State::$order; }
        public function create($data) { $data['id'] = 501; return State::$order = new Row($data); }
    }
    class Adapter {
        public function createAccount($params) { State::$events[] = 'module:create'; return State::$reply; }
        public function renew($params) { State::$events[] = 'module:renew'; return State::$reply; }
    }
    function lang($key, $args = []) { return $key; }
    function lang_plugins($key, $args = []) { return $key; }
    function active_log(...$args) {}
    function upstream_sync_host(...$args) {}
    function update_upstream_order_profit(...$args) {}
    function get_admin_id() { return 0; }
    function add_task($data) { State::$events[] = 'task:' . $data['type']; }
    function system_notice($data) { State::$events[] = 'notice:' . $data['name']; }
    function hook($name, $params) {
        State::$events[] = 'hook:' . $name;
        return isset(State::$callbacks[$name]) ? [call_user_func(State::$callbacks[$name], $params)] : [];
    }

    // Extract tokens, not regex: braces inside comments/strings must not truncate methods.
    function methodSource($path, $name) {
        $tokens = token_get_all(file_get_contents($path));
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
            if (!is_array($tokens[$j]) || $tokens[$j][1] !== $name) { continue; }
            $source = 'public '; $depth = 0; $started = false;
            for ($k = $i; $k < $n; $k++) {
                $t = $tokens[$k]; $source .= is_array($t) ? $t[1] : $t;
                if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++; $started = true;
                } elseif ($t === '}') {
                    $depth--;
                    if ($started && $depth === 0) { return $source; }
                }
            }
        }
        throw new \RuntimeException('Method not found: ' . $path . '::' . $name);
    }
    function loadMethods($root, $class, $parent, $file, $names, $helpers = '') {
        $body = '';
        foreach ($names as $name) { $body .= methodSource($root . '/' . $file, $name) . "\n"; }
        eval('namespace IpipdValidation; class ' . $class . ($parent ? ' extends ' . $parent : '') . '{' . $body . $helpers . '}');
    }
    function resetFixture() {
        State::$host = new HostModel([
            'id'=>1, 'client_id'=>7, 'product_id'=>2, 'order_id'=>501, 'is_delete'=>0,
            'status'=>'Pending', 'name'=>'TEST-ONLY', 'billing_cycle'=>'recurring',
            'billing_cycle_name'=>'30 days', 'billing_cycle_time'=>2592000,
            'due_time'=>2000000000, 'active_time'=>1900000000, 'is_sub'=>0,
            'auto_setup'=>0, 'natural_month_prepaid'=>0, 'renew_use_current_client_level'=>0,
        ]);
        State::$product = new Row(['natural_month_prepaid'=>0, 'renew_rule'=>'due']);
        State::$renew = new Row(['id'=>3, 'status'=>'Pending', 'host_id'=>1, 'client_id'=>7,
            'new_billing_cycle_amount'=>10, 'new_billing_cycle_time'=>2592000,
            'new_billing_cycle'=>'30 days', 'base_price'=>10]);
        State::$order = new Row(['id'=>501, 'status'=>'Paid', 'client_id'=>7, 'type'=>'new']);
        State::$reply = ['status'=>200, 'msg'=>'fixture']; State::$adapter = new Adapter();
        State::$events = []; State::$callbacks = []; State::$items = []; State::$savedItems = [];
    }
    function same($actual, $expected, $message) {
        if ($actual !== $expected) {
            throw new \RuntimeException($message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
        }
    }
    function runNativeTests($root, $test) {
        loadMethods($root, 'ModuleLogic', '', 'app/common/logic/ModuleLogic.php',
            ['createAccount', 'renew', 'formatResult'],
            'protected function importModule($module) { return State::$adapter; }');
        loadMethods($root, 'NativeHost', 'HostModel', 'app/common/model/HostModel.php', ['createAccount']);
        loadMethods($root, 'NativeRenew', 'RenewalBase', 'public/plugins/addon/idcsmart_renew/model/IdcsmartRenewModel.php', ['renewHandle']);
        loadMethods($root, 'NativeOrder', 'OrderBase', 'app/common/model/OrderModel.php', ['hostOrderHandle', 'createOrderBase', 'processPaidOrder']);
        loadMethods($root, 'NativeProvision', '', 'public/plugins/server/idcsmart_common/logic/ProvisionLogic.php', ['execSupportFunc'],
            'public $is_admin=false; public function getParams($id=0) { return ["module_type"=>"ipipd_validation_probe", "hostid"=>1]; }
             public function checkAndRequire($module="") { return true; }');

        $test('N01: module 202 is rejected as 400', function() {
            resetFixture(); State::$reply['status']=202;
            same((new ModuleLogic())->createAccount(State::$host)['status'], 400, 'native dispatch');
        });
        $test('N02: accepted-only 200 prematurely activates and notifies', function() {
            resetFixture(); (new NativeHost())->createAccount(1);
            same(State::$host['status'], 'Active', 'native host status');
            same(in_array('notice:host_active', State::$events), true, 'premature notice reproduced');
        });
        $test('N03: async 202 marks native host Failed', function() {
            resetFixture(); State::$reply['status']=202; (new NativeHost())->createAccount(1);
            same(State::$host['status'], 'Failed', 'native async failure reproduced');
        });
        $test('N04: before_host_create return cannot defer native creation', function() {
            resetFixture(); State::$callbacks['before_host_create']=function() { return ['status'=>400]; };
            (new NativeHost())->createAccount(1);
            same(State::$host['status'], 'Active', 'hook return ignored');
        });
        $test('N05: generic submodule success/200/202 conversion', function() {
            foreach (['success'=>200, 200=>400, 202=>400] as $input=>$expected) {
                resetFixture(); State::$reply['status']=$input;
                same((new NativeProvision())->execSupportFunc('createAccount', 1)['status'], $expected, 'generic contract');
            }
        });
        $test('N06: native renewal commits expiry and notice before upstream failure', function() {
            resetFixture(); State::$host['status']='Active'; State::$reply['status']=400;
            same((new NativeRenew())->renewHandle(3), true, 'native renewal result');
            same(State::$host['due_time'], 2002592000, 'expiry already extended');
            same(State::$renew['status'], 'Completed', 'renewal already completed');
            same(in_array('failed:renew', State::$events), true, 'failure only recorded');
            same(array_search('transaction:commit',State::$events) < array_search('module:renew',State::$events), true, 'commit ordering');
            same(array_search('notice:host_renew',State::$events) < array_search('module:renew',State::$events), true, 'notice ordering');
        });
        $test('N07: auto_setup=0 leaves Pending without host_create task', function() {
            resetFixture(); State::$host['status']='Unpaid'; (new NativeOrder())->hostOrderHandle(1);
            same(State::$host['status'], 'Pending', 'paid host');
            same(in_array('task:host_create',State::$events), false, 'no native procurement task');
        });
        $test('N08: auto_setup=1 DOES enqueue native host_create', function() {
            resetFixture(); State::$host['auto_setup']=1; (new NativeOrder())->hostOrderHandle(1);
            same(in_array('task:host_create',State::$events), true, 'positive control');
        });
        $test('N09: replaying hostOrderHandle regresses Active to Pending', function() {
            resetFixture(); State::$host['status']='Active'; (new NativeOrder())->hostOrderHandle(1);
            same(State::$host['status'], 'Pending', 'full paid-flow replay hazard');
        });
        $test('N10: confirmed finalization can restore upstream expiry via success hook', function() {
            resetFixture(); State::$callbacks['after_host_create_success']=function() { State::$host['due_time']=2012345678; };
            (new NativeHost())->createAccount(1);
            same(State::$host['due_time'], 2012345678, 'upstream expiry preserved');
            same(State::$host['status'], 'Active', 'finalized');
        });
        $test('N11: createOrderBase retains custom renewal item identity', function() {
            resetFixture(); (new NativeOrder())->createOrderBase(['type'=>'artificial','amount'=>10,'client_id'=>7,
                'items'=>[['type'=>'ipipd_renew','host_id'=>1,'product_id'=>2,'rel_id'=>3,'amount'=>10]]]);
            same(State::$order['status'], 'Unpaid', 'must pay');
            same(State::$savedItems[0]['type'], 'ipipd_renew', 'custom item');
            same(State::$savedItems[0]['host_id'], 1, 'host identity');
        });
        $test('N12: custom paid item reaches order_paid without changing expiry', function() {
            resetFixture(); State::$items=[new Row(['type'=>'ipipd_renew','rel_id'=>3])];
            same((new NativeOrder())->processPaidOrder(501), true, 'paid flow');
            same(in_array('hook:order_paid',State::$events), true, 'extension entry');
            same(State::$host['due_time'], 2000000000, 'no native extension of expiry');
        });
        $test('N13: unpaid order does not reach order_paid', function() {
            resetFixture(); State::$order['status']='Unpaid';
            same((new NativeOrder())->processPaidOrder(501), false, 'unpaid rejected');
            same(in_array('hook:order_paid',State::$events), false, 'hook not reached');
        });
    }
}
