param([ValidateSet('Inspect','Catalog','Prepare','Step','Lookup','Recover','Verify')][string]$Action='Inspect',[switch]$Automatic)
$ErrorActionPreference='Stop'
$taskSite='D:/ipipd-local-validation-runtime/web-test-20260908'
$taskPhp='D:/ipipd-local-validation-runtime/php73/php.exe'
$taskNames=@('IPIPD_CITY_AUTO_TEST','IPIPD_CITY_PURCHASE_TEST','IPIPD_CREDENTIAL_KEY','IPIPD_FULFILLMENT_ENABLED','IPIPD_DELIVERY_READ_ENABLED','IPIPD_SALES_ENABLED','IPIPD_PURCHASE_WRITES_ENABLED','IPIPD_NOTIFICATIONS_ENABLED','IPIPD_RENEWAL_ENABLED','IPIPD_RENEWAL_WRITES_ENABLED','IPIPD_RECOVERY_ENABLED')
$taskSaved=@{}; $taskWeb=$null
try {
    foreach($taskName in $taskNames){$taskSaved[$taskName]=[Environment]::GetEnvironmentVariable($taskName,'Process');[Environment]::SetEnvironmentVariable($taskName,$null,'Process')}
    $taskKeyPath='D:/ipipd-local-validation-runtime/sandbox-delivery-key.dpapi.xml'
    if(!(Test-Path -LiteralPath $taskKeyPath)){throw 'Existing delivery key required; never replace it.'}
    $taskProtected=Import-Clixml -LiteralPath $taskKeyPath
    $env:IPIPD_CREDENTIAL_KEY=[Net.NetworkCredential]::new('local',$taskProtected).Password
    $env:IPIPD_CITY_PURCHASE_TEST='1'; $env:IPIPD_FULFILLMENT_ENABLED='1'; $env:IPIPD_DELIVERY_READ_ENABLED='1'
    if($Automatic){if($Action -eq 'Recover'){throw 'Automatic acceptance must never recover manually.'};$env:IPIPD_CITY_AUTO_TEST='1'}
    if($Action -in @('Prepare','Step','Verify')){$env:IPIPD_SALES_ENABLED='1';$env:IPIPD_PURCHASE_WRITES_ENABLED='1'}
    $taskListener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,18735)
    try{$taskListener.Start()}finally{$taskListener.Stop()}
    $taskWeb=Start-Process -WindowStyle Hidden -FilePath $taskPhp -ArgumentList '-c',"$taskSite/php-web.ini",'-S','127.0.0.1:18735','-t',"$taskSite/public","$taskSite/router.php" -WorkingDirectory "$taskSite/public" -RedirectStandardOutput "$taskSite/city-purchase-web-out.log" -RedirectStandardError "$taskSite/city-purchase-web-error.log" -PassThru
    for($i=0;$i -lt 30;$i++){$taskClient=[Net.Sockets.TcpClient]::new();try{$taskClient.Connect('127.0.0.1',18735);break}catch{Start-Sleep -Milliseconds 100}finally{$taskClient.Dispose()}}
    & $taskPhp -c "$taskSite/php-web.ini" "$PSScriptRoot/city-purchase-acceptance.php" $Action
    if($LASTEXITCODE -ne 0){throw 'Acceptance stopped. Inspect durable records; do not reset or duplicate uncertain purchases.'}
}finally{
    if($taskWeb -and !$taskWeb.HasExited){Stop-Process -Id $taskWeb.Id}
    foreach($taskName in $taskNames){[Environment]::SetEnvironmentVariable($taskName,$taskSaved[$taskName],'Process')}
}
