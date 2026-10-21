<?php
// CLI only. No application bootstrap, network access, or production database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/native-contracts.php';
require __DIR__ . '/operation-prototype.php';
$root = dirname(__DIR__, 2);
$sources = [
    'app/common/logic/ModuleLogic.php', 'app/common/model/HostModel.php',
    'app/common/model/OrderModel.php', 'app/home/model/CartModel.php',
    'public/plugins/addon/idcsmart_renew/model/IdcsmartRenewModel.php',
    'public/plugins/server/idcsmart_common/logic/ProvisionLogic.php', 'app/event/AppInit.php',
];
$before = [];
foreach ($sources as $file) { $before[$file] = hash_file('sha256', $root . '/' . $file); }
set_error_handler(function($severity, $message, $file, $line) {
    if (error_reporting() & $severity) { throw new ErrorException($message, 0, $severity, $file, $line); }
    return false;
});
$passed = 0; $failed = 0;
$test = function($name, $fn) use (&$passed, &$failed) {
    try { $fn(); $passed++; echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL $name: " . $e->getMessage() . "\n"; }
};
echo 'PHP ' . PHP_VERSION . "; isolated method fixtures, NOT a deployed-site test\n";
\IpipdValidation\runNativeTests($root, $test);
\IpipdValidation\runOperationTests($test);
$test('S00: inspected core source hashes unchanged during run', function() use ($root, $before) {
    foreach ($before as $file => $hash) {
        \IpipdValidation\same(hash_file('sha256', $root . '/' . $file), $hash, $file);
    }
});
echo "RESULT passed=$passed failed=$failed\n";
echo 'SOURCE_SHA256 ' . json_encode($before, JSON_UNESCAPED_SLASHES) . "\n";
exit($failed > 0 ? 1 : 0);
