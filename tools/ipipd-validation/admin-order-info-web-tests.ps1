$ErrorActionPreference='Stop'
# Fixed loopback site only. Login and read-only GETs; no payment or upstream requests.
$base='http://127.0.0.1:18731/gkctlrjs/v1'
$login=Invoke-RestMethod -Method Post -Uri "$base/login" -ContentType 'application/json' -Body (@{name='local_admin';password='LocalOnly-Test-2026!';remember_password=0} | ConvertTo-Json)
if($login.status -ne 200 -or !$login.data.jwt) { throw 'Local admin login failed' }
$headers=@{Authorization="Bearer $($login.data.jwt)"}
try {
    $module=Invoke-RestMethod -Method Get -Uri "$base/host/30/module" -Headers $headers
    if($module.status -ne 200 -or $module.data.content -match 'SO2026112011503301151' -or $module.data.content -match '<input' -or $module.data.content -match 'ipipd-admin-order' -or $module.data.content -match 'IPIPD RESOURCE') { throw 'Delivered host still renders duplicate module information' }
    $detail=Invoke-RestMethod -Method Get -Uri "$base/host/30" -Headers $headers
    $hostData=if($detail.data.host) { $detail.data.host } else { $detail.data }
    if($detail.status -ne 200 -or $hostData.name -ne 'SO2026112011503301151' -or $hostData.status -ne 'Active') { throw 'Native identifier did not sync' }
    Write-Output 'PASS AW01 delivered host renders no duplicate module panel'
    $fieldResponse=Invoke-RestMethod -Method Get -Uri "$base/host/30/module/field" -Headers $headers
    $fieldGroup=@($fieldResponse.data)[0]
    $fieldItems=@($fieldGroup.field)
    $fieldKeys=@($fieldItems | ForEach-Object { $_.key }) -join ','
    if($fieldResponse.status -ne 200 -or [string]::IsNullOrWhiteSpace([string]$fieldGroup.name) -or $fieldKeys -ne 'ipipd_ip,ipipd_port,ipipd_username,ipipd_password') { throw 'Native connection fields are missing' }
    if(@($fieldItems | Where-Object { [string]::IsNullOrWhiteSpace([string]$_.value) -or $_.disable -eq $true }).Count -ne 0) { throw 'Native connection fields are incomplete or read-only' }
    Write-Output 'PASS AW02 native host field area exposes editable IP, port, account and password'
    $response=Invoke-WebRequest -UseBasicParsing -Method Get -Uri "$base/ipipd/operations" -Headers $headers
    $operations=$response.Content | ConvertFrom-Json
    $row=@($operations.data.items | Where-Object { $_.host_id -eq 30 })
    if($row.Count -ne 1 -or $row[0].upstream_no -ne 'SO2026112011503301151' -or !$row[0].external_no) { throw 'Admin operations missing order linkage' }
    Write-Output 'PASS AW03 authenticated operations contains upstream and external order numbers'
    if($response.Headers['Cache-Control'] -notmatch 'no-store') { throw 'Admin linkage response must not be cached' }
    if($row[0].state -ne 'delivered' -or [int]$row[0].attempts -ne 1) { throw 'Existing operation state unexpectedly changed' }
    if(@($row[0].PSObject.Properties.Name | Where-Object { $_ -match 'password|secret|credentials|token' }).Count -ne 0) { throw 'Unexpected sensitive field' }
    Write-Output 'PASS AW04 no-store and safe fields; delivered state and single attempt preserved'
    $denied=$false
    try { $anonymous=Invoke-RestMethod -Method Get -Uri "$base/ipipd/operations"; $denied=$anonymous.status -in @(401,403) }
    catch { if($_.Exception.Response) { $denied=[int]$_.Exception.Response.StatusCode -in @(401,403) } }
    if(!$denied) { throw 'Anonymous access was not denied' }
    Write-Output 'PASS AW05 unauthenticated access denied'
    Write-Output ('Local detail: http://127.0.0.1:18731/gkctlrjs/host_detail.htm?client_id='+[int]$row[0].client_id+'&id=30')
    Write-Output 'RESULT passed=5 failed=0; local HTTP only; no procurement'
} finally { $headers.Clear(); $login=$null }
