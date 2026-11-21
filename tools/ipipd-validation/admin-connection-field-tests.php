<?php
// Isolated native admin-field format tests: no framework, database, network or secrets.
namespace server\ipipd\logic;
require dirname(__DIR__,2).'/public/plugins/server/ipipd/logic/AdminConnectionFields.php';

$count=0;
function verify($label,$ok) {
    global $count;
    if (!$ok) {
        throw new \RuntimeException($label);
    }
    echo 'PASS '.$label."\n";
    $count++;
}

verify('C01 pending host without connection data renders no field section',
    AdminConnectionFields::build('', '', '', '')===[]);

$data=AdminConnectionFields::build('192.0.2.10',18594,'user-123','pass-456');
$fields=$data[0]['field'] ?? [];
$byKey=[];
foreach ($fields as $field) {
    $byKey[$field['key']]=$field;
}
verify('C02 delivered host renders one native module field group',
    count($data)===1 && $data[0]['name']==='连接信息');
verify('C03 IP, port, account and password are all directly available',
    ($byKey['ipipd_ip']['value'] ?? '')==='192.0.2.10' &&
    ($byKey['ipipd_port']['value'] ?? '')==='18594' &&
    ($byKey['ipipd_username']['value'] ?? '')==='user-123' &&
    ($byKey['ipipd_password']['value'] ?? '')==='pass-456');
verify('C04 native fields use editable inputs',
    count(array_filter($fields,function ($field) { return !isset($field['disable']) || $field['disable']===false; }))===4);
verify('C05 password is not sent under the native masked-field key',
    isset($byKey['ipipd_password']) && !isset($byKey['password']));

$partial=AdminConnectionFields::build('',18594,'','');
verify('C06 partial delivery only renders available values',
    count($partial[0]['field'] ?? [])===1 &&
    ($partial[0]['field'][0]['key'] ?? '')==='ipipd_port');

echo 'RESULT passed='.$count." failed=0\n";
