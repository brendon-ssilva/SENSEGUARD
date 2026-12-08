<?php
declare(strict_types=1);
namespace SenseGuard\Service;

use RuntimeException;
use SenseGuard\Http\ApiException;

/** SMS independente do arquivo Brevo; somente development usa configuração local. */
final class TwilioSettings
{
    public static function validate(array $data): array
    {
        foreach (['account'=>'AC','service'=>'VA','key'=>'SK'] as $field=>$prefix) {
            if (!is_string($data[$field] ?? null) || !TwilioVerify::validSid($data[$field], $prefix)) {
                throw new RuntimeException('Identificador Twilio inválido.');
            }
        }
        if (!is_string($data['secret'] ?? null) || !preg_match('/^[A-Za-z0-9]{20,128}$/D', $data['secret'])) {
            throw new RuntimeException('Chave secreta Twilio inválida.');
        }
        return array_intersect_key($data, array_flip(['account','service','key','secret']));
    }

    public static function path(): string
    {
        $base = LocalNotifications::path();
        return dirname($base) . DIRECTORY_SEPARATOR . str_replace('notificacoes-', 'twilio-', basename($base));
    }

    public static function read(): ?array
    {
        $path = self::path();
        if (is_link($path)) throw new RuntimeException('Arquivo Twilio inválido.');
        if (!file_exists($path)) return null;
        $raw = @file_get_contents($path, false, null, 0, 4097);
        if (!is_string($raw) || strlen($raw)>4096) throw new RuntimeException('Configuração Twilio indisponível.');
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Configuração Twilio inválida.');
        return self::validate($data);
    }

    public static function save(array $data): void
    {
        $data = self::validate($data);
        $path = self::path();
        if (is_link($path)) throw new RuntimeException('Arquivo Twilio inválido.');
        $tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $old = umask(0077);
        try {
            $handle = @fopen($tmp, 'xb');
            if ($handle === false) throw new RuntimeException('Não foi possível criar arquivo privado.');
            try {
                $json = json_encode($data, JSON_THROW_ON_ERROR);
                if (fwrite($handle, $json) !== strlen($json)) throw new RuntimeException('Falha ao gravar configuração Twilio.');
                fflush($handle);
            } finally { fclose($handle); }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) throw new RuntimeException('Não foi possível salvar configuração Twilio.');
        } finally {
            if (is_file($tmp)) @unlink($tmp);
            umask($old);
        }
    }

    public static function disable(): void
    {
        $path = self::path();
        if (is_link($path) || (file_exists($path) && !@unlink($path))) {
            throw new RuntimeException('Não foi possível remover a configuração Twilio.');
        }
    }

    public static function client(bool $development): ?TwilioVerify
    {
        try {
            $mode = getenv('SENSEGUARD_SMS_TRANSPORT');
            if ($mode === 'verify') {
                $data = self::validate([
                    'account'=>getenv('SENSEGUARD_TWILIO_ACCOUNT_SID'),
                    'service'=>getenv('SENSEGUARD_TWILIO_VERIFY_SERVICE_SID'),
                    'key'=>getenv('SENSEGUARD_TWILIO_API_KEY'),
                    'secret'=>getenv('SENSEGUARD_TWILIO_API_SECRET'),
                ]);
            } elseif (($mode === false || $mode === '') && $development && getenv('SENSEGUARD_SECURITY_TRANSPORT') === 'file') {
                $outbox = LocalNotifications::outbox();
                if (basename($outbox) !== 'mensagens' || basename(dirname($outbox)) !== 'senseguard-local-test') return null;
                $data = self::read();
                if ($data === null) return null;
            } else {
                return null;
            }
            return new TwilioVerify($data['account'],$data['service'],$data['key'],$data['secret']);
        } catch (\Throwable $e) {
            // Falha fechada: nunca troca silenciosamente para SMS simulado.
            throw new ApiException(503, 'Serviço de confirmação SMS indisponível.');
        }
    }
}
