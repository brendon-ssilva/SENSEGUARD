param([Parameter(Mandatory=$true)][string]$Xampp)
$ErrorActionPreference = 'Stop'
$secret = $null
$otp = $null
$ptr = [IntPtr]::Zero
$otpPtr = [IntPtr]::Zero
try {
    $php = Join-Path $Xampp 'php\php.exe'
    $script = Join-Path $PSScriptRoot 'testar-twilio.php'
    Write-Host 'SenseGuard - teste isolado Twilio Verify'
    Write-Host 'Nao altera banco, Brevo, configuracao do SenseGuard nem 2FA existente.'
    $account = Read-Host 'Account SID (AC...)'
    $service = Read-Host 'Verify Service SID (VA...)'
    $key = Read-Host 'API Key SID (SK...)'
    $phone = Read-Host 'Telefone verificado no Twilio (+55...)'
    if ($account -cnotmatch '^AC[0-9a-fA-F]{32}$' -or $service -cnotmatch '^VA[0-9a-fA-F]{32}$' -or
        $key -cnotmatch '^SK[0-9a-fA-F]{32}$' -or $phone -notmatch '^\+[1-9][0-9]{7,14}$') {
        throw 'Identificadores ou telefone invalidos.'
    }
    Write-Host 'O teste usa uma unidade SMS e, se aprovado, uma verificacao da conta trial.'
    if ((Read-Host 'Digite SIM para enviar um codigo') -ne 'SIM') { exit 0 }
    $secret = Read-Host 'API Key Secret (entrada oculta)' -AsSecureString
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
    $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
    if ($plain -notmatch '^[A-Za-z0-9]{20,128}$') { throw 'API Key Secret invalida.' }
    $sid = $plain | & $php $script 'start' $account $service $key $phone
    if ($LASTEXITCODE -ne 0 -or $sid -isnot [string] -or $sid -cnotmatch '^VE[0-9a-fA-F]{32}$') {
        throw 'A API nao confirmou o envio. Consulte a mensagem anterior.'
    }
    Write-Host 'Envio aceito. Confira o SMS no celular.'
    $otp = Read-Host 'Codigo de seis digitos recebido (entrada oculta)' -AsSecureString
    $otpPtr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($otp)
    $code = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($otpPtr)
    if ($code -notmatch '^[0-9]{6}$') { throw 'Codigo invalido.' }
    @($plain,$code) | & $php $script 'check' $account $service $key $phone $sid
    if ($LASTEXITCODE -ne 0) { throw 'Verificacao nao aprovada.' }
    Write-Host 'TESTE TWILIO APROVADO. Nenhuma credencial foi gravada.' -ForegroundColor Green
    Write-Host 'O SenseGuard continua com SMS simulado; o 2FA nao foi alterado.'
    exit 0
} catch {
    Write-Host 'Teste interrompido. Confira as mensagens acima e as permissoes da chave.' -ForegroundColor Red
    exit 1
} finally {
    $plain = $null
    $code = $null
    if ($ptr -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
    if ($otpPtr -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($otpPtr) }
    if ($null -ne $secret) { $secret.Dispose() }
    if ($null -ne $otp) { $otp.Dispose() }
}
