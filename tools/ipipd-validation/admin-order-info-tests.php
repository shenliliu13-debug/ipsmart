<?php
// Isolated admin diagnostic tests: no framework, database, network or secrets.
namespace server\ipipd\logic;
require dirname(__DIR__,2).'/public/plugins/server/ipipd/logic/AdminOrderInfo.php';
$adminId=1;
function get_admin_id() { global $adminId; return $adminId; }
$count=0;
function verify($label,$ok) { global $count; if (!$ok) { throw new \RuntimeException($label); } echo 'PASS '.$label."\n"; $count++; }

verify('A01 delivered product renders no duplicate module section',
    AdminOrderInfo::render(['host_id'=>30,'state'=>'delivered','last_code'=>'DELIVERED'])==='');
verify('A02 normal procurement task renders no module section',
    AdminOrderInfo::render(['host_id'=>30,'state'=>'ready','last_code'=>''])==='');
verify('A03 product without an operation renders nothing',
    AdminOrderInfo::render([])==='');

$html=AdminOrderInfo::render([
    'host_id'=>30,
    'state'=>'uncertain',
    'last_code'=>'SUBMIT_UNKNOWN',
    'external_no'=>'DO_NOT_RENDER_REQUEST',
    'upstream_no'=>'DO_NOT_RENDER_UPSTREAM',
]);
verify('A04 uncertain result shows one concise pull-only warning',
    strpos($html,'上游开通结果待确认')!==false &&
    strpos($html,'点击“拉取信息”')!==false &&
    strpos($html,'不要重复点击“开通”')!==false);
verify('A05 duplicate credentials, identifiers and inputs are absent',
    strpos($html,'实例信息')===false && strpos($html,'采购与查单')===false &&
    strpos($html,'IPIPD RESOURCE')===false && strpos($html,'DO_NOT_RENDER')===false &&
    strpos($html,'<input')===false && strpos($html,'order-info.css')===false);

$html=AdminOrderInfo::render([
    'host_id'=>30,'state'=>'manual_review','last_code'=>'UPSTREAM_PAID',
]);
verify('A06 paid upstream order directs admin to pull status',
    strpos($html,'尚未完成开通')!==false && strpos($html,'拉取信息')!==false);

$html=AdminOrderInfo::render([
    'host_id'=>30,'state'=>'failed_confirmed','last_code'=>'UPSTREAM_INSUFFICIENT_BALANCE',
]);
verify('A07 insufficient upstream balance is explicit',
    strpos($html,'上游账户余额不足')!==false && strpos($html,'充值')!==false);

$html=AdminOrderInfo::render([
    'host_id'=>30,
    'state'=>'manual_review',
    'last_code'=>'"><script>alert(1)</script>',
]);
verify('A08 internal state values never become page markup',
    strpos($html,'<script>')===false && strpos($html,'alert(1)')===false);

$adminId=2;
verify('A09 non-super-admin gets no module block',AdminOrderInfo::forHost(19)==='');
$adminId=1;
verify('A10 invalid host gets no module block',AdminOrderInfo::forHost(0)==='');

echo 'RESULT passed='.$count." failed=0\n";
