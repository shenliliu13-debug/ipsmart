param([ValidateSet('Prepare','Step','Inspect','Verify','Diagnose','VerifyHeld','Recover')][string]$Action='Inspect')
$ErrorActionPreference='Stop'
$site='D:/ipipd-local-validation-runtime/web-test-20260908'
$php='D:/ipipd-local-validation-runtime/php73/php.exe'
$keyPath='D:/ipipd-local-validation-runtime/sandbox-delivery-key.dpapi.xml'
$names=@('IPIPD_FULFILLMENT_ENABLED','IPIPD_DELIVERY_READ_ENABLED','IPIPD_SALES_ENABLED','IPIPD_PURCHASE_WRITES_ENABLED','IPIPD_NOTIFICATIONS_ENABLED','IPIPD_CREDENTIAL_KEY','IPIPD_SANDBOX_PURCHASE_TEST')
$saved=@{}; $web=$null
try {
    foreach($name in $names) { $saved[$name]=[Environment]::GetEnvironmentVariable($name,'Process'); [Environment]::SetEnvironmentVariable($name,$null,'Process') }
    & "$PSScriptRoot/local-web.ps1" -Action Start
    if(!(Test-Path -LiteralPath $keyPath)) {
        if($Action -ne 'Prepare') { throw 'Existing delivery key missing; do not replace it.' }
        $bytes=New-Object byte[] 32; $rng=[Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($bytes); ConvertTo-SecureString ([Convert]::ToBase64String($bytes)) -AsPlainText -Force | Export-Clixml -LiteralPath $keyPath -NoClobber } finally { $rng.Dispose(); [Array]::Clear($bytes,0,$bytes.Length) }
    }
    $protected=Import-Clixml -LiteralPath $keyPath
    $env:IPIPD_CREDENTIAL_KEY=[Net.NetworkCredential]::new('local',$protected).Password
    $env:IPIPD_FULFILLMENT_ENABLED='1'; $env:IPIPD_SANDBOX_PURCHASE_TEST='1'
    if($Action -in @('Prepare','Step')) { $env:IPIPD_SALES_ENABLED='1'; $env:IPIPD_PURCHASE_WRITES_ENABLED='1' }
    $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,18733)
    try { $listener.Start() } finally { $listener.Stop() }
    $web=Start-Process -WindowStyle Hidden -FilePath $php -ArgumentList '-c',"$site/php-web.ini",'-S','127.0.0.1:18733','-t',"$site/public","$site/router.php" -WorkingDirectory "$site/public" -RedirectStandardOutput "$site/purchase-web-out.log" -RedirectStandardError "$site/purchase-web-error.log" -PassThru
    & $php -c "$site/php-web.ini" "$PSScriptRoot/sandbox-purchase.php" $Action
    if($LASTEXITCODE -ne 0) { throw 'Sandbox test incomplete; inspect sanitized output. Never recreate or reset an uncertain order.' }
} finally {
    if($web -and !$web.HasExited) { Stop-Process -Id $web.Id }
    foreach($name in $names) { [Environment]::SetEnvironmentVariable($name,$saved[$name],'Process') }
}
