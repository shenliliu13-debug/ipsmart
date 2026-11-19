param([ValidateSet('Start','Test','Stop','Delivery','Recovery','Renewal','Lines','Reset')][string]$Action='Test')
$ErrorActionPreference='Stop'
$site='D:/ipipd-local-validation-runtime/web-test-20260908'
$phpExe='D:/ipipd-local-validation-runtime/php73/php.exe'
$mysqlBase='D:/ipipd-local-validation-runtime/mysql57/mysql-5.7.44-winx64'
$mysqlExe="$mysqlBase/bin/mysqld.exe"
# IDCsmart 10.7.1 native customer queries use non-aggregated GROUP BY columns.
# Dedicated fixture only: preserve all observed 5.7 strict modes except ONLY_FULL_GROUP_BY.
$fixtureSqlMode='STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'
$envNames=@('IPIPD_RENEWAL_ENABLED','IPIPD_RENEWAL_WRITES_ENABLED','IPIPD_RECOVERY_ENABLED','IPIPD_FULFILLMENT_ENABLED','IPIPD_DELIVERY_READ_ENABLED','IPIPD_CREDENTIAL_RESET_ENABLED','IPIPD_PURCHASE_WRITES_ENABLED','IPIPD_NOTIFICATIONS_ENABLED','IPIPD_CREDENTIAL_KEY','IPIPD_TEST_INSTALLED_WEB','IPIPD_TEST_CART_PHASE','IPIPD_HTTP_PROXY','MYSQL_PWD')
$saved=@{}
function Find-FixtureProcess($exe,$marker) {
    @(Get-CimInstance Win32_Process | Where-Object {
        $_.ExecutablePath -and $_.ExecutablePath.Replace('\','/') -eq $exe -and $_.CommandLine.Contains($marker)
    })
}
function Wait-FixturePort($port) {
    for($i=0;$i -lt 50;$i++) {
        $client=[Net.Sockets.TcpClient]::new()
        try {
            $connection=$client.ConnectAsync('127.0.0.1',$port)
            if($connection.Wait(200) -and $client.Connected) { return }
        } catch {} finally { $client.Dispose() }
        Start-Sleep -Milliseconds 100
    }
    throw "Local fixture port $port did not start."
}
function Assert-FreePort($port) {
    $listener=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,$port)
    try { $listener.Start() } finally { $listener.Stop() }
}
function Start-FixtureWeb($port) {
    Assert-FreePort $port
    Start-Process -WindowStyle Hidden -FilePath $phpExe -ArgumentList '-c',"$site/php-web.ini",'-S',"127.0.0.1:$port",'-t',"$site/public","$site/router.php" -WorkingDirectory "$site/public" -RedirectStandardOutput "$site/server-$port-out.log" -RedirectStandardError "$site/server-$port-error.log" -PassThru
}
try {
    foreach($name in $envNames) { $saved[$name]=[Environment]::GetEnvironmentVariable($name,'Process'); [Environment]::SetEnvironmentVariable($name,$null,'Process') }
    if (!(Test-Path -LiteralPath "$site/config.php")) { throw 'The separately installed local site is missing.' }
    if($Action -eq 'Stop') {
        foreach($port in @(18731,18732)) {
            foreach($process in (Find-FixtureProcess $phpExe "127.0.0.1:$port")) {
                if(!$process.CommandLine.Contains("$site/router.php")) { throw 'Unexpected PHP command; refusing to stop it.' }
                Stop-Process -Id $process.ProcessId
            }
        }
        $mysqlProcesses=Find-FixtureProcess $mysqlExe '--port=33571'
        if($mysqlProcesses.Count -gt 0) {
            $env:MYSQL_PWD='LocalFixtureOnly-57-NotAnApiKey'
            & "$mysqlBase/bin/mysqladmin.exe" --no-defaults --protocol=tcp --host=127.0.0.1 --port=33571 --user=ipipd_fixture shutdown
            if($LASTEXITCODE -ne 0) { throw 'Fixture MySQL shutdown failed.' }
            # mysqladmin can return before mysqld exits; do not misidentify it as ready on restart.
            foreach($process in $mysqlProcesses) {
                $remaining=Get-Process -Id $process.ProcessId -ErrorAction SilentlyContinue
                if($remaining) { $remaining.WaitForExit(15000) | Out-Null; if(!$remaining.HasExited) { throw 'Fixture MySQL has not finished stopping.' } }
            }
        }
        Write-Output 'Stopped the isolated web and MySQL fixtures. Files and test records retained.'
    } else {
        if((Find-FixtureProcess $mysqlExe '--port=33571').Count -eq 0) {
            Assert-FreePort 33571
            $null=Start-Process -WindowStyle Hidden -FilePath $mysqlExe -ArgumentList '--no-defaults',"--basedir=$mysqlBase",'--datadir=D:/ipipd-local-validation-runtime/mysql57-data','--bind-address=127.0.0.1','--port=33571',"--sql-mode=$fixtureSqlMode",'--skip-name-resolve','--log_syslog=0','--explicit-defaults-for-timestamp','--tls-version=TLSv1.2','--log-error=D:/ipipd-local-validation-runtime/mysql57-error.log' -PassThru
        }
        Wait-FixturePort 33571
        # The local fixture runs the same upstream client as production. This
        # Windows development machine may require its existing HTTP proxy for
        # api.ipipd.com, so apply it to every local action while the process is
        # running. The production Web process remains direct by default.
        $proxyTest=New-Object Net.Sockets.TcpClient
        try {
            $proxyTest.Connect('127.0.0.1',7890)
            $env:IPIPD_HTTP_PROXY='http://127.0.0.1:7890'
        } catch {
        } finally {
            $proxyTest.Dispose()
        }
        if($Action -in @('Delivery','Recovery','Renewal','Lines','Reset')) {
            $keyPath='D:/ipipd-local-validation-runtime/sandbox-delivery-key.dpapi.xml'
            if(!(Test-Path -LiteralPath $keyPath)) { throw 'Existing delivery key missing; never replace it.' }
            $protected=Import-Clixml -LiteralPath $keyPath
            $env:IPIPD_CREDENTIAL_KEY=[Net.NetworkCredential]::new('local',$protected).Password
            $env:IPIPD_DELIVERY_READ_ENABLED='1'
            # The Windows browser uses the local Clash proxy for api-sandbox.
            # Keep this opt-in to the isolated fixture; production is unchanged.
            $proxyTest=New-Object Net.Sockets.TcpClient
            try { $proxyTest.Connect('127.0.0.1',7890); $env:IPIPD_HTTP_PROXY='http://127.0.0.1:7890' } catch { }
            finally { $proxyTest.Dispose() }
            if($Action -in @('Recovery','Renewal')) { $env:IPIPD_RECOVERY_ENABLED='1' }
            if($Action -eq 'Reset') { $env:IPIPD_CREDENTIAL_RESET_ENABLED='1' }
            # Renewal is read/quote only: NEVER set IPIPD_RENEWAL_WRITES_ENABLED here.
            if($Action -eq 'Renewal') { $env:IPIPD_RENEWAL_ENABLED='1' }
            # Line/cart acceptance exposes quotes and native cart writes. Paid
            # orders queue fulfillment; no worker is started by this script.
            if($Action -eq 'Lines') { $env:IPIPD_FULFILLMENT_ENABLED='1' }
            foreach($process in (Find-FixtureProcess $phpExe '127.0.0.1:18731')) {
                if(!$process.CommandLine.Contains("$site/router.php")) { throw 'Unexpected PHP command; refusing restart.' }
                Stop-Process -Id $process.ProcessId
                Wait-Process -Id $process.ProcessId -ErrorAction SilentlyContinue
            }
        }
        if((Find-FixtureProcess $phpExe '127.0.0.1:18731').Count -eq 0) { $null=Start-FixtureWeb 18731 }
        Wait-FixturePort 18731
        if($Action -eq 'Test') {
            $env:IPIPD_TEST_INSTALLED_WEB='1'
            & $phpExe "$PSScriptRoot/web-installed-tests.php"
            if($LASTEXITCODE -ne 0) { throw 'Closed-gate web tests failed.' }
            # Respect native RejectRepeatRequest's 3-second login cooldown across both workers.
            Start-Sleep -Seconds 4
            $keyBytes=New-Object byte[] 32
            $rng=[Security.Cryptography.RandomNumberGenerator]::Create()
            try { $rng.GetBytes($keyBytes) } finally { $rng.Dispose() }
            $env:IPIPD_CREDENTIAL_KEY=[Convert]::ToBase64String($keyBytes)
            $env:IPIPD_FULFILLMENT_ENABLED='1'
            $proxyTest=New-Object Net.Sockets.TcpClient
            try { $proxyTest.Connect('127.0.0.1',7890); $env:IPIPD_HTTP_PROXY='http://127.0.0.1:7890' } catch { }
            finally { $proxyTest.Dispose() }
            $cartWeb=$null
            try {
                $cartWeb=Start-FixtureWeb 18732
                Wait-FixturePort 18732
                $env:IPIPD_TEST_CART_PHASE='1'
                & $phpExe "$PSScriptRoot/web-installed-tests.php"
                if($LASTEXITCODE -ne 0) { throw 'Native cart web tests failed.' }
            } finally {
                if($cartWeb -and !$cartWeb.HasExited) { Stop-Process -Id $cartWeb.Id }
                [Array]::Clear($keyBytes,0,$keyBytes.Length)
            }
        }
        Write-Output 'Local admin: http://127.0.0.1:18731/gkctlrjs/index.htm (procurement disabled)'
    }
} finally {
    foreach($name in $envNames) { [Environment]::SetEnvironmentVariable($name,$saved[$name],'Process') }
}
