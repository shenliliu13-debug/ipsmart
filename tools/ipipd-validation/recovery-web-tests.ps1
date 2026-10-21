$ErrorActionPreference='Stop'
$taskPhp='D:/ipipd-local-validation-runtime/php73/php.exe'
$taskIni='D:/ipipd-local-validation-runtime/web-test-20260908/php-web.ini'
$env:IPIPD_TEST_MANAGER='1'
$before=(& $taskPhp -c $taskIni "$PSScriptRoot/ui-acceptance-state.php" | ConvertFrom-Json)
$base='http://127.0.0.1:18731/gkctlrjs/v1'
$login=Invoke-RestMethod -Method Post -Uri "$base/login" -ContentType 'application/json' -Body (@{name='local_admin';password='LocalOnly-Test-2026!';remember_password=0}|ConvertTo-Json)
if($login.status -ne 200) { throw 'Native local login failed' }
$headers=@{Authorization="Bearer $($login.data.jwt)"}
$count=0
function Test-Recovery($label,$condition) { if(!$condition) { throw $label }; $script:count++; Write-Output "PASS $label" }
try {
    $options=Invoke-RestMethod -Uri "$base/ipipd/operations" -Headers $headers
    Test-Recovery 'RW01 independent recovery gate enabled' ($options.status -eq 200 -and $options.data.recovery_enabled -eq $true -and $options.data.sales_enabled -eq $false)
    $uri="$base/ipipd/host/19/recover"
    $body=@{reason='Local acceptance: verify already delivered order, no new procurement';confirm=$true}|ConvertTo-Json
    $first=Invoke-WebRequest -UseBasicParsing -Method Post -Uri $uri -Headers $headers -ContentType 'application/json' -Body $body
    $data=$first.Content|ConvertFrom-Json
    Test-Recovery 'RW02 real native HTTP action returns delivered' ($data.status -eq 200 -and $data.data.host_id -eq 19 -and $data.data.state -eq 'delivered')
    Test-Recovery 'RW03 recovery response is no-store' ($first.Headers['Cache-Control'] -match 'no-store')
    $again=Invoke-RestMethod -Method Post -Uri $uri -Headers $headers -ContentType 'application/json' -Body $body
    Test-Recovery 'RW04 repeated recovery returns same state' ($again.status -eq 200 -and $again.data.state -eq 'delivered')
    foreach($bad in @(@{reason='test';confirm=$false},@{reason='test';confirm=$true;sandboxMissing=$true},@{reason='test';confirm=$true;upstream_no='WRONG'})) {
        $r=Invoke-RestMethod -Method Post -Uri $uri -Headers $headers -ContentType 'application/json' -Body ($bad|ConvertTo-Json)
        Test-Recovery 'RW05 forged or unconfirmed payload rejected' ($r.status -eq 400)
    }
    $missing=Invoke-RestMethod -Method Post -Uri "$base/ipipd/host/999999/recover" -Headers $headers -ContentType 'application/json' -Body $body
    Test-Recovery 'RW06 missing product cannot recover' ($missing.status -eq 409)
    $anon=Invoke-RestMethod -Method Post -Uri $uri -ContentType 'application/json' -Body $body
    Test-Recovery 'RW07 anonymous action denied' ($anon.status -in @(401,403))
    $after=(& $taskPhp -c $taskIni "$PSScriptRoot/ui-acceptance-state.php" | ConvertFrom-Json)
    Test-Recovery 'RW08 product order procurement and delivery rows unchanged' (($before.tables|ConvertTo-Json -Compress) -eq ($after.tables|ConvertTo-Json -Compress))
    Write-Output "RECOVERY WEB RESULT passed=$count failed=0; fixed local site, existing delivered host only"
} finally { $headers.Clear(); $login=$null }
