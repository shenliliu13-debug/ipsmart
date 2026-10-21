<?php
// Isolated rendering/access tests: no framework, database, network or secrets.
namespace server\ipipd\logic;
require dirname(__DIR__,2).'/public/plugins/server/ipipd/logic/AdminOrderInfo.php';
$adminId=1;
function get_admin_id() { global $adminId; return $adminId; }
$count=0;
function verify($label,$ok) { global $count; if (!$ok) { throw new \RuntimeException($label); } echo 'PASS '.$label."\n"; $count++; }
$row=['host_id'=>19,'order_id'=>19,'client_id'=>4,'server_id'=>7,'upstream_no'=>'SO2026090909530000005',
    'external_no'=>'LOCAL-REQUEST','state'=>'manual_review','attempts'=>1,'last_code'=>'RESPONSE_CONFLICT',
    'password'=>'DO_NOT_RENDER_SECRET','credentials'=>'DO_NOT_RENDER_CREDENTIALS'];
$html=AdminOrderInfo::render($row);
verify('A01 held order shows status and local identity',strpos($html,'需人工核实')!==false && strpos($html,'本地订单 ID')!==false);
verify('A02 unknown fields / credentials are not rendered',strpos($html,'DO_NOT_RENDER')===false);
verify('A03 no duplicate order input; native identifier guidance present',strpos($html,'<input')===false && strpos($html,$row['upstream_no'])===false && strpos($html,'原生“标识”')!==false);
$row['upstream_no']='"><script>alert(1)</script>'; $row['last_code']='<img src=x onerror=alert(1)>';
$html=AdminOrderInfo::render($row);
verify('A04 upstream number omitted and diagnostic string HTML escaped',strpos($html,'<script>')===false && strpos($html,'<img ')===false && strpos($html,'&lt;img')!==false);
verify('A05 no snapshot is explicit without procurement action',strpos(AdminOrderInfo::render([]),'暂无采购快照')!==false);
$adminId=2;
verify('A06 non-super-admin denied before database access',strpos(AdminOrderInfo::forHost(19),'仅超级管理员')!==false);
$adminId=1;
verify('A07 invalid host denied before database access',strpos(AdminOrderInfo::forHost(0),'无效产品实例')!==false);
echo 'RESULT passed='.$count." failed=0\n";
