param([Parameter(Mandatory=$true)][string]$Xampp)
$ErrorActionPreference = 'Stop'
try {
    $php = Join-Path $Xampp 'php\php.exe'
    $script = Join-Path $PSScriptRoot 'configurar-notificacoes.php'
    Write-Host 'SenseGuard - configuracao local de notificacoes'
    Write-Host '1 - Configurar e-mail real (Brevo), preservar SMS'
    Write-Host '2 - Voltar e-mail e SMS ao modo simulado'
    Write-Host '3 - Configurar SMS real (Twilio Verify), preservar e-mail'
    Write-Host '4 - Voltar somente SMS ao modo simulado'
    Write-Host '5 - Voltar somente e-mail ao modo simulado'
    Write-Host 'Q - Cancelar'
    $option = Read-Host 'Escolha'
    if ($option -eq 'Q') { exit 0 }
    if ($option -eq '3') {
        & (Join-Path $PSScriptRoot 'testar-twilio.ps1') -Xampp $Xampp -Configure
        exit $LASTEXITCODE
    }
    if ($option -eq '4') {
        if ((Read-Host 'Digite SIM para desativar somente SMS real') -ne 'SIM') { exit 0 }
        & $php $script $Xampp 'sms-file'
        exit $LASTEXITCODE
    }
    if ($option -eq '5') {
        if ((Read-Host 'Digite SIM para desativar somente e-mail real') -ne 'SIM') { exit 0 }
        & $php $script $Xampp 'email-file'
        exit $LASTEXITCODE
    }
    if ($option -eq '2') {
        if ((Read-Host 'Digite SIM para desativar o envio real') -ne 'SIM') { exit 0 }
        & $php $script $Xampp 'file'
        exit $LASTEXITCODE
    }
    if ($option -ne '1') { throw 'Opcao invalida.' }
    $sender = Read-Host 'Remetente Brevo verificado [senseguard.notificacoes@gmail.com]'
    if ([string]::IsNullOrWhiteSpace($sender)) { $sender = 'senseguard.notificacoes@gmail.com' }
    $recipient = Read-Host 'E-mail REAL de teste (caixa que voce controla)'
    foreach ($address in @($sender,$recipient)) {
        if ($address.Length -gt 100 -or $address -notmatch '^[A-Za-z0-9._%+!-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$') {
            throw 'Endereco de e-mail invalido.'
        }
    }
    Write-Host 'Sera enviado um e-mail real de teste. O modo hibrido so sera salvo se a API aceitar o envio.'
    if ((Read-Host 'Digite SIM para confirmar') -ne 'SIM') { exit 0 }
    $secret = Read-Host 'Cole a chave API do Brevo (entrada oculta)' -AsSecureString
    $ptr = [IntPtr]::Zero
    try {
        $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
        $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
        # Pipeline fornece o segredo somente via stdin, jamais na linha de comando.
        $plain | & $php $script $Xampp 'brevo' $sender $recipient
        $code = $LASTEXITCODE
    } finally {
        $plain = $null
        if ($ptr -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
        $secret.Dispose()
    }
    exit $code
} catch {
    Write-Host 'Nao foi possivel concluir o configurador. Confira a instalacao e as permissoes locais.' -ForegroundColor Red
    exit 1
}
