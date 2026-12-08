<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';
use SenseGuard\Service\TwilioVerify;
use SenseGuard\Service\TwilioSettings;
use SenseGuard\Core\Config;

try {
    $mode = $argv[1] ?? '';
    $configure = in_array($mode, ['activate','disable','preflight'], true);
    if ($configure) {
        $config = Config::load(dirname(__DIR__));
        if ($config->get('app.env') !== 'development' || getenv('SENSEGUARD_SECURITY_TRANSPORT') !== 'file' || (getenv('SENSEGUARD_SMS_TRANSPORT') ?: '') !== '') {
            throw new RuntimeException('Configurador exclusivo de instalação local gerenciada, sem transporte SMS explícito.');
        }
        // Valida a migração antes de consumir unidades ou ativar o SMS real.
        $app = \SenseGuard\Core\App::boot();
        $pdo = $app->pdo();
        $stmt = $pdo->prepare('SELECT 1 FROM migracao WHERE versao = ?');
        $stmt->execute(['013_twilio_verify']);
        if (!$stmt->fetchColumn()) throw new RuntimeException('Execute PREPARAR_TESTE.bat para aplicar a migração 013.');
        $pdo->query('SELECT verify_service, verify_sid FROM seguranca_desafio LIMIT 0');
        $path = TwilioSettings::path();
        $lock = fopen(dirname($path) . '/notifications.lock','c');
        if ($lock === false || !flock($lock,LOCK_EX | LOCK_NB)) throw new RuntimeException('Outro configurador está em execução.');
        if ($mode === 'preflight') {
            echo "Banco preparado para Twilio Verify.\n";
            exit;
        }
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
