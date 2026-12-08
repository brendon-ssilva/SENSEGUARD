<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';

use SenseGuard\Core\Config;
use SenseGuard\Service\LocalNotifications;
use SenseGuard\Service\SecurityDelivery;
use SenseGuard\Service\TwilioSettings;

try {
    $project = dirname(__DIR__);
    $config = Config::load($project);
    if ($config->get('app.env') !== 'development' || getenv('SENSEGUARD_SECURITY_TRANSPORT') !== 'file') {
        throw new RuntimeException('Execute PREPARAR_TESTE.bat primeiro. Configurador exclusivo de teste local.');
    }
    if ((getenv('SENSEGUARD_EMAIL_TRANSPORT') ?: '') !== '' || (getenv('SENSEGUARD_SMS_TRANSPORT') ?: '') !== '') {
        throw new RuntimeException('Remova variáveis de transporte explícitas para utilizar o configurador local.');
    }
    $path = LocalNotifications::path();
    $xampp = realpath($argv[1] ?? '');
    $expected = $xampp === false ? false : realpath($xampp . '/senseguard-local-test/mensagens');
    if ($expected === false || strcasecmp(LocalNotifications::outbox(), $expected) !== 0) {
        throw new RuntimeException('Pasta privada não pertence ao XAMPP selecionado.');
    }
    // Serializa a configuração local com outras execuções do configurador.
    $lock = @fopen(dirname($path) . '/notifications.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Outro configurador está em execução.');
    }
    $mode = $argv[2] ?? '';
    if (in_array($mode, ['file','sms-file','email-file'], true)) {
        if ($mode !== 'sms-file') LocalNotifications::disable();
        if ($mode !== 'email-file') TwilioSettings::disable();
        echo "Transporte selecionado voltou ao modo simulado. Nenhum banco foi alterado.\n";
        exit;
    }
    if (($argv[2] ?? '') !== 'brevo') throw new RuntimeException('Modo inválido.');
    $sender = $argv[3] ?? '';
    $recipient = $argv[4] ?? '';
    $line = fgets(STDIN, 1024);
    $data = LocalNotifications::validate(['sender' => $sender, 'key' => trim((string) $line)]);
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || strlen($recipient) > 100) {
        throw new RuntimeException('Destinatário inválido.');
    }
    if (!function_exists('curl_init')) throw new RuntimeException('Ative a extensão cURL do PHP do XAMPP.');
    // A chave não entra em argumentos de processo, logs ou arquivo de projeto.
    putenv('SENSEGUARD_EMAIL_TRANSPORT=brevo');
    putenv('SENSEGUARD_BREVO_API_KEY=' . $data['key']);
    putenv('SENSEGUARD_MAIL_FROM=' . $data['sender']);
    (new SecurityDelivery(true))->send('email', $recipient,
        'Teste de integração do SenseGuard. Esta mensagem não contém código de segurança. Se você a recebeu, o envio real foi entregue.');
    LocalNotifications::save($data);
    echo "\nBrevo aceitou o envio de teste. Confira a caixa de entrada e o spam.\n";
    echo "E-mail Brevo ativado. Configuração SMS preservada.\n";
    echo "O envio efetivo depende do provedor; confira os logs transacionais do Brevo.\n";
} catch (Throwable $e) {
    // Não imprime exceções de terceiros nem segredos.
    $message = $e instanceof RuntimeException || $e instanceof \SenseGuard\Http\ApiException
        ? $e->getMessage() : 'Falha na configuração local.';
    fwrite(STDERR, "Configuração interrompida: " . $message . "\n");
    exit(1);
}
