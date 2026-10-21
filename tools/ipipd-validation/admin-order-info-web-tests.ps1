$ErrorActionPreference='Stop'
# Fixed loopback site only. Login and read-only GETs; no payment or upstream requests.
$base='http://127.0.0.1:18731/gkctlrjs/v1'
$login=Invoke-RestMethod -Method Post -Uri "$base/login" -ContentType 'application/json' -Body (@{name='local_admin';password='LocalOnly-Test-2026!';remember_password=0} | ConvertTo-Json)
if($login.status -ne 200 -or !$login.data.jwt) { throw 'Local admin login failed' }
$headers=@{Authorization="Bearer $($login.data.jwt)"}
try {
    $module=Invoke-RestMethod -Method Get -Uri "$base/host/19/module" -Headers $headers
    if($module.status -ne 200 -or $module.data.content -match 'SO2026090909530000005' -or $module.data.content -match '<input' -or $module.data.content -notmatch 'ipipd-admin-order') { throw 'Native host module still duplicates order identifier' }
    $detail=Invoke-RestMethod -Method Get -Uri "$base/host/19" -Headers $headers
    $hostData=if($detail.data.host) { $detail.data.host } else { $detail.data }
    if($detail.status -ne 200 -or $hostData.name -ne 'SO2026090909530000005' -or $hostData.status -ne 'Active') { throw 'Native identifier did not sync' }
    Write-Output 'PASS AW01 upstream number is native identifier, no duplicate module input'
    $response=Invoke-WebRequest -UseBasicParsing -Method Get -Uri "$base/ipipd/operations" -Headers $headers
    $operations=$response.Content | ConvertFrom-Json
    $row=@($operations.data.items | Where-Object { $_.host_id -eq 19 })
    if($row.Count -ne 1 -or $row[0].upstream_no -ne 'SO2026090909530000005' -or !$row[0].external_no) { throw 'Admin operations missing order linkage' }
    Write-Output 'PASS AW02 authenticated operations contains upstream and external order numbers'
    if($response.Headers['Cache-Control'] -notmatch 'no-store') { throw 'Admin linkage response must not be cached' }
    if($row[0].state -ne 'delivered' -or [int]$row[0].attempts -ne 1) { throw 'Existing operation state unexpectedly changed' }
    if(@($row[0].PSObject.Properties.Name | Where-Object { $_ -match 'password|secret|credentials|token' }).Count -ne 0) { throw 'Unexpected sensitive field' }
    Write-Output 'PASS AW03 no-store and safe fields; delivered state and single attempt preserved'
    $denied=$false
    try { $anonymous=Invoke-RestMethod -Method Get -Uri "$base/ipipd/operations"; $denied=$anonymous.status -in @(401,403) }
    catch { if($_.Exception.Response) { $denied=[int]$_.Exception.Response.StatusCode -in @(401,403) } }
    if(!$denied) { throw 'Anonymous access was not denied' }
    Write-Output 'PASS AW04 unauthenticated access denied'
    Write-Output ('Local detail: http://127.0.0.1:18731/gkctlrjs/host_detail.htm?client_id='+[int]$row[0].client_id+'&id=19')
    Write-Output 'RESULT passed=4 failed=0; local HTTP only; no procurement'
} finally { $headers.Clear(); $login=$null }
