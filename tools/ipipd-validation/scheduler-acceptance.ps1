# Bounded module-only scheduler acceptance. New isolated DB; NO recurring OS task installed.
$ErrorActionPreference='Stop'
$taskNames=@('IPIPD_SCHEDULER_FIXTURE','IPIPD_SCHEDULER_DB','IPIPD_CREDENTIAL_KEY','IPIPD_FULFILLMENT_ENABLED','IPIPD_PURCHASE_WRITES_ENABLED','IPIPD_NOTIFICATIONS_ENABLED','IPIPD_SALES_ENABLED','IPIPD_RENEWAL_ENABLED','IPIPD_RENEWAL_WRITES_ENABLED')
$taskSaved=@{}
try {
    foreach($taskName in $taskNames){$taskSaved[$taskName]=[Environment]::GetEnvironmentVariable($taskName,'Process');[Environment]::SetEnvironmentVariable($taskName,$null,'Process')}
    $env:IPIPD_SCHEDULER_FIXTURE='1';$env:IPIPD_FULFILLMENT_ENABLED='1';$env:IPIPD_PURCHASE_WRITES_ENABLED='1'
    $env:IPIPD_SCHEDULER_DB='ipipd_validation_'+(Get-Date -Format 'yyyyMMdd_HHmmss')+'_'+([guid]::NewGuid().ToString('N').Substring(0,6))
    $taskBytes=New-Object byte[] 32;$taskRng=[Security.Cryptography.RandomNumberGenerator]::Create();try{$taskRng.GetBytes($taskBytes);$env:IPIPD_CREDENTIAL_KEY=[Convert]::ToBase64String($taskBytes)}finally{$taskRng.Dispose();[Array]::Clear($taskBytes,0,32)}
    $taskPhp='D:/ipipd-local-validation-runtime/php73/php.exe'
    $taskArgs=@('-d','disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,mail','-d','allow_url_fopen=0',"$PSScriptRoot/scheduler-fixture.php")
    & $taskPhp @taskArgs Init
    if($LASTEXITCODE -ne 0){throw 'Isolated initialization failed'}
    $taskCrashes=0;$taskVerified=0
    for($round=1;$round -le 20;$round++){
        Write-Output "SCHEDULED_TICK round=$round"
        & $taskPhp @taskArgs Tick
        if($LASTEXITCODE -eq 73){$taskCrashes++;Write-Output 'EXPECTED_WORKER_EXIT_AFTER_UPSTREAM_COMMIT'}elseif($LASTEXITCODE -ne 0){throw 'Worker failed unexpectedly'}
        $taskStateRaw=& $taskPhp @taskArgs Inspect
        if($LASTEXITCODE -ne 0){throw 'State inspection failed'}
        $taskState=$taskStateRaw|ConvertFrom-Json
        if($taskState.submits -gt 4){throw 'Duplicate upstream submit detected'}
        if($taskState.done){
            & $taskPhp @taskArgs Verify
            if($LASTEXITCODE -ne 0){throw 'Final verification failed'}
            $taskVerified++
            if($taskVerified -ge 3){break}
        }
        Start-Sleep -Seconds 10
    }
    if($taskCrashes -ne 1 -or $taskVerified -lt 3){throw 'Incomplete bounded scheduler acceptance'}
    Write-Output "MODULE_SCHEDULER_PASSED database=$env:IPIPD_SCHEDULER_DB crash_exits=$taskCrashes verified_rounds=$taskVerified"
}finally{foreach($taskName in $taskNames){[Environment]::SetEnvironmentVariable($taskName,$taskSaved[$taskName],'Process')}}
