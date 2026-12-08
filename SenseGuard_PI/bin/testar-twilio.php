<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';
use SenseGuard\Service\TwilioVerify;
use SenseGuard\Service\TwilioSettings;
use SenseGuard\Core\Config;

try {
    $mode = $argv[1] ?? '';
    $configure = $mode === 'activate' || $mode === 'disable';
    if ($configure) {
        $config = Config::load(dirname(__DIR__));
        if ($config->get('app.env') !== 'development' || getenv('SENSEGUARD_SECURITY_TRANSPORT') !== 'file' || (getenv('SENSEGUARD_SMS_TRANSPORT') ?: '') !== '') {
            throw new RuntimeException('Configurador exclusivo de instalação local gerenciada, sem transporte SMS explícito.');
        }
        $path = TwilioSettings::path();
        $lock = fopen(dirname($path) . '/notifications.lock','c');
        if ($lock === false || !flock($lock,LOCK_EX | LOCK_NB)) throw new RuntimeException('Outro configurador está em execução.');
        if ($mode === 'disable') {
            TwilioSettings::disable();
            echo "SMS simulado ativado. Brevo preservado.\n";
            exit;
        }
    }
    $account = $argv[2] ?? '';
    $service = $argv[3] ?? '';
    $key = $argv[4] ?? '';
    $phone = $argv[5] ?? '';
    $secret = fgets(STDIN, 512);
    if ($secret === false) throw new RuntimeException('Credencial não informada.');
    $verify = new TwilioVerify($account, $service, $key, trim($secret));
    if ($mode === 'start') {
        // Stdout contém apenas o SID para o controlador PowerShell.
        echo $verify->start($phone) . PHP_EOL;
    } elseif ($mode === 'check' || $mode === 'activate') {
        $code = fgets(STDIN, 32);
        if ($code === false || !$verify->check($phone, $argv[6] ?? '', trim($code))) {
            throw new RuntimeException('Código não aprovado.');
        }
        echo "Verificação aprovada pela API do Twilio.\n";
        if ($mode === 'activate') {
            TwilioSettings::save(['account'=>$account,'service'=>$service,'key'=>$key,'secret'=>trim($secret)]);
            echo "SMS Verify ativado. Brevo preservado. Guarde os códigos de recuperação.\n";
        }
    } else {
        throw new RuntimeException('Operação inválida.');
    }
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof RuntimeException ? $e->getMessage() : 'Falha inesperada no teste Verify.') . PHP_EOL);
    exit(1);
}
