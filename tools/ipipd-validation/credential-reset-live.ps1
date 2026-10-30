$ErrorActionPreference='Stop'
$names=@('IPIPD_SANDBOX_CREDENTIAL_RESET_TEST')
$saved=@{}
try {
    foreach($name in $names) {
        $saved[$name]=[Environment]::GetEnvironmentVariable($name,'Process')
        [Environment]::SetEnvironmentVariable($name,$null,'Process')
    }
    $env:IPIPD_SANDBOX_CREDENTIAL_RESET_TEST='1'
    & 'D:/ipipd-local-validation-runtime/php73/php.exe' "$PSScriptRoot/credential-reset-live.php"
    if($LASTEXITCODE -ne 0) { throw 'Live credential reset acceptance failed. Inspect the durable delivery record before any retry.' }
} finally {
    foreach($name in $names) { [Environment]::SetEnvironmentVariable($name,$saved[$name],'Process') }
}
