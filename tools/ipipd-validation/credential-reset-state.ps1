$ErrorActionPreference='Stop'
$names=@('IPIPD_CREDENTIAL_RESET_STATE_TEST','IPIPD_CREDENTIAL_KEY')
$saved=@{}
try {
    foreach($name in $names) {
        $saved[$name]=[Environment]::GetEnvironmentVariable($name,'Process')
        [Environment]::SetEnvironmentVariable($name,$null,'Process')
    }
    $protected=Import-Clixml -LiteralPath 'D:/ipipd-local-validation-runtime/sandbox-delivery-key.dpapi.xml'
    $env:IPIPD_CREDENTIAL_KEY=[Net.NetworkCredential]::new('local',$protected).Password
    $env:IPIPD_CREDENTIAL_RESET_STATE_TEST='1'
    & 'D:/ipipd-local-validation-runtime/php73/php.exe' "$PSScriptRoot/credential-reset-state.php"
    if($LASTEXITCODE -ne 0) { throw 'Credential state check failed.' }
} finally {
    foreach($name in $names) { [Environment]::SetEnvironmentVariable($name,$saved[$name],'Process') }
}
