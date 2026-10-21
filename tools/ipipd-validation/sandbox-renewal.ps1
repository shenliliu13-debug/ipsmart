param([ValidateSet('Prepare','Step','Inspect','Verify')][string]$Action='Inspect')
$ErrorActionPreference='Stop'
$taskSite='D:/ipipd-local-validation-runtime/web-test-20260908'
$taskPhp='D:/ipipd-local-validation-runtime/php73/php.exe'
$taskNames=@('IPIPD_RENEWAL_ENABLED','IPIPD_RENEWAL_WRITES_ENABLED','IPIPD_SANDBOX_RENEWAL_TEST','IPIPD_RECOVERY_ENABLED','IPIPD_FULFILLMENT_ENABLED','IPIPD_SALES_ENABLED','IPIPD_PURCHASE_WRITES_ENABLED','IPIPD_NOTIFICATIONS_ENABLED')
$taskSaved=@{};$taskWeb=$null
try {
    foreach($taskName in $taskNames){$taskSaved[$taskName]=[Environment]::GetEnvironmentVariable($taskName,'Process');[Environment]::SetEnvironmentVariable($taskName,$null,'Process')}
    $env:IPIPD_RENEWAL_ENABLED='1';$env:IPIPD_SANDBOX_RENEWAL_TEST='1'
    if($Action -in @('Prepare','Step')){$env:IPIPD_RENEWAL_WRITES_ENABLED='1'}
    if($Action -in @('Prepare','Verify')){
        $taskListener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,18734)
        try{$taskListener.Start()}finally{$taskListener.Stop()}
        $taskWeb=Start-Process -WindowStyle Hidden -FilePath $taskPhp -ArgumentList '-c',"$taskSite/php-web.ini",'-S','127.0.0.1:18734','-t',"$taskSite/public","$taskSite/router.php" -WorkingDirectory "$taskSite/public" -RedirectStandardOutput "$taskSite/renewal-web-out.log" -RedirectStandardError "$taskSite/renewal-web-error.log" -PassThru
        for($i=0;$i -lt 30;$i++){$taskClient=[Net.Sockets.TcpClient]::new();try{$taskClient.Connect('127.0.0.1',18734);break}catch{Start-Sleep -Milliseconds 100}finally{$taskClient.Dispose()}}
    }
    & $taskPhp -c "$taskSite/php-web.ini" "$PSScriptRoot/sandbox-renewal.php" $Action
    if($LASTEXITCODE -ne 0){throw 'Sandbox renewal stopped. Inspect durable record; do not recreate or reset it.'}
}finally{
    if($taskWeb -and !$taskWeb.HasExited){Stop-Process -Id $taskWeb.Id}
    foreach($taskName in $taskNames){[Environment]::SetEnvironmentVariable($taskName,$taskSaved[$taskName],'Process')}
}
