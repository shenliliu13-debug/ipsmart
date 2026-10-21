<?php
// Read-only local diagnosis. No database mutation, procurement, payment or credential reveal.
if (PHP_SAPI!=='cli') { exit; }
function visibilityHttp($path,$jwt='',$login=null) {
    if (!in_array($path,['/login','/host','/host?tab=using','/client/host','/host/19','/host/19/view','/ipipd/host/19/delivery'],true)) { throw new RuntimeException('Unexpected route'); }
    $ch=curl_init('http://127.0.0.1:18731/console/v1'.$path);
    $headers=['Accept: application/json'];
    if ($jwt!=='') { $headers[]='Authorization: Bearer '.$jwt; }
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>20]);
    if ($login!==null) { curl_setopt($ch,CURLOPT_POST,true); curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($login)); $headers[]='Content-Type: application/json'; }
    curl_setopt($ch,CURLOPT_HTTPHEADER,$headers); $raw=curl_exec($ch); $http=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    return ['http'=>$http,'body'=>json_decode($raw,true)];
}
$password=openssl_encrypt('LocalClient-Test-2026!','AES-128-CBC','idcsmart.finance',0,'9311019310287172');
$passed=0; $failed=0;
$delivered=in_array('--delivered',$argv,true);
foreach (['ipipd-purchase@example.invalid','ipipd-local@example.invalid'] as $account) {
    $login=visibilityHttp('/login','',['type'=>'password','account'=>$account,'password'=>$password,'remember_password'=>0]);
    $jwt=$login['body']['data']['jwt'] ?? '';
    if (!$jwt) { $failed++; echo json_encode(['account'=>$account,'login_status'=>$login['body']['status'] ?? $login['http']]).PHP_EOL; continue; }
    foreach (['/host','/host?tab=using','/client/host','/host/19','/host/19/view','/ipipd/host/19/delivery'] as $path) {
        $r=visibilityHttp($path,$jwt); $body=$r['body'] ?? []; $data=$body['data'] ?? [];
        $out=['account'=>$account,'path'=>$path,'http'=>$r['http'],'status'=>$body['status'] ?? null];
        if (isset($data['list'])) { $out['count']=$data['count'] ?? count($data['list']); $out['items']=array_map(function($row) { return array_intersect_key($row,array_flip(['id','product_id','product_name','status','type'])); },$data['list']); }
        if ($path==='/host/19') { $out['data_keys']=array_keys($data); $out['host']=array_intersect_key($data['host'] ?? $data,array_flip(['id','product_id','product_name','status','client_id'])); }
        if (isset($data['content'])) { $out['content']=$data['content']; }
        if (isset($data['state'])) { $out['state']=$data['state']; }
        if (($body['status'] ?? 0)!==200) { $out['message']=$body['msg'] ?? ''; }
        $owner=$account==='ipipd-purchase@example.invalid';
        if (in_array($path,['/host','/host?tab=using','/client/host'],true)) {
            $hasHost=in_array(19,array_map('intval',array_column($data['list'] ?? [],'id')),true);
            $ok=$r['http']===200 && ($body['status'] ?? 0)===200 && ($owner ? $hasHost : !$hasHost);
        } elseif ($path==='/host/19') {
            $host=$data['host'] ?? [];
            $ok=$r['http']===200 && ($body['status'] ?? 0)===200 && ($owner ? (int)($host['id'] ?? 0)===19 && ($host['status'] ?? '')===($delivered?'Active':'Pending') : empty($host));
        } elseif ($path==='/host/19/view') {
            $ok=$r['http']===200 && ($owner ? ($body['status'] ?? 0)===200 && strpos(json_encode($data,JSON_UNESCAPED_UNICODE),$delivered?'ipipd-delivery':'尚未开放自动交付')!==false : ($body['status'] ?? 0)===400 && !isset($data['content']));
        } else { $ok=$delivered ? ($owner ? $r['http']===200 && ($data['state']??'')==='delivered' && !isset($data['credentials']) : $r['http']===403) : $r['http']===503 && ($body['status'] ?? 0)===503 && !isset($data['credentials']); }
        $out['check_passed']=$ok;
        if ($ok) { $passed++; } else { $failed++; }
        echo json_encode($out,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
    }
}
echo 'RESULT passed='.$passed.' failed='.$failed."; native local HTTP, procurement disabled\n";
exit($failed===0 ? 0 : 1);
