# Bounded, independent local acceptance timer. Never a persistent production scheduler.
$ErrorActionPreference='Stop'
$env:IPIPD_CRON_FIXTURE='1';$env:IPIPD_RENEWAL_ENABLED='1';$env:IPIPD_RENEWAL_WRITES_ENABLED='1'
foreach($taskFlag in @('IPIPD_PURCHASE_WRITES_ENABLED','IPIPD_FULFILLMENT_ENABLED','IPIPD_SALES_ENABLED','IPIPD_NOTIFICATIONS_ENABLED')){[Environment]::SetEnvironmentVariable($taskFlag,$null,'Process')}
$taskPhp='D:/ipipd-local-validation-runtime/php73/php.exe'
$taskArgs=@('-c','D:/ipipd-local-validation-runtime/web-test-20260908/php-web.ini','-d','auto_prepend_file=D:/PR/tools/ipipd-validation/cron-fixture-boundary.php','-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,stream_socket_client,mail','-d','allow_url_fopen=0')
$taskState=(& $taskPhp @taskArgs 'D:/PR/tools/ipipd-validation/cron-fixture-state.php' Inspect | ConvertFrom-Json)
if($LASTEXITCODE -ne 0 -or $taskState.record.state -ne 'submitting' -or $taskState.fake_upstream_calls -ne 1){throw 'Expected the deliberately crashed single submit'}
$taskDue=[long]$taskState.native_five_minute_last+301
Write-Output "TIMER_STARTED utc=$([DateTimeOffset]::UtcNow.ToUnixTimeSeconds()) first_due=$taskDue"
while([DateTimeOffset]::UtcNow.ToUnixTimeSeconds() -lt $taskDue){Start-Sleep -Seconds 1}
$taskVerified=0
for($taskRound=1;$taskRound -le 8;$taskRound++){
    Write-Output "NATIVE_TICK round=$taskRound utc=$([DateTimeOffset]::UtcNow.ToUnixTimeSeconds())"
    & $taskPhp @taskArgs 'D:/PR/tools/ipipd-validation/cron-fixture-run.php'
    if($LASTEXITCODE -ne 0){throw 'Native timer failed'}
    $taskState=(& $taskPhp @taskArgs 'D:/PR/tools/ipipd-validation/cron-fixture-state.php' Inspect | ConvertFrom-Json)
    if($LASTEXITCODE -ne 0 -or $taskState.fake_upstream_calls -ne 1 -or $taskState.record.attempts -ne 1){throw 'Automatic recovery repeated or lost the durable submit'}
    if($taskState.record.state -eq 'delivered'){
        if($taskState.host_due -ne $taskState.expected_due){throw 'Expiry mismatch'}
        $taskVerified++
        Write-Output "VERIFIED round=$taskRound state=delivered submits=1 expiry=$($taskState.host_due)"
        if($taskVerified -ge 3){break}
    }elseif($taskState.record.state -in @('submitting','processing','uncertain')){
        if($taskState.host_due -ne ($taskState.expected_due-2592000)){throw 'Premature expiry change'}
        # Native Cron clears its stale lock on one invocation, then proceeds on the next.
        Write-Output "WAITING_NATIVE_SCHEDULE round=$taskRound state=$($taskState.record.state) submits=1"
    }else{throw 'Unexpected renewal state'}
    Start-Sleep -Seconds 60
}
if($taskVerified -lt 3){throw 'Bounded native timer verification incomplete'}
Write-Output 'NATIVE_CRON_TIMER_ACCEPTANCE_PASSED'
