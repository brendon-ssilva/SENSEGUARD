<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';
use SenseGuard\Service\TwilioVerify;

try {
    $mode = $argv[1] ?? '';
    $account = $argv[2] ?? '';
    $service = $argv[3] ?? '';
    $key = $argv[4] ?? '';
    $phone = $argv[5] ?? '';
    $secret = fgets(STDIN, 512);
    if ($secret === false) throw new RuntimeException('Credencial não informada.');
    $verify = new TwilioVerify($account, $service, $key, trim($secret));
    unset($secret);
    if ($mode === 'start') {
        // Stdout contém apenas o SID para o controlador PowerShell.
        echo $verify->start($phone) . PHP_EOL;
    } elseif ($mode === 'check') {
        $code = fgets(STDIN, 32);
        if ($code === false || !$verify->check($phone, $argv[6] ?? '', trim($code))) {
            throw new RuntimeException('Código não aprovado.');
        }
        echo "Verificação aprovada pela API do Twilio.\n";
    } else {
        throw new RuntimeException('Operação inválida.');
    }
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof RuntimeException ? $e->getMessage() : 'Falha inesperada no teste Verify.') . PHP_EOL);
    exit(1);
}
