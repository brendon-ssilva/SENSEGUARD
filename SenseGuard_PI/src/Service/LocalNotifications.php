<?php
declare(strict_types=1);

namespace SenseGuard\Service;

use RuntimeException;

/** Configuração local por instalação, fora do projeto e da raiz web. */
final class LocalNotifications
{
    public static function outbox(): string
    {
        $dir = realpath((string) getenv('SENSEGUARD_DEV_OUTBOX'));
        $project = realpath(dirname(__DIR__, 2));
        $documentRoot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $root = $documentRoot !== '' ? realpath($documentRoot) : false;
        $inside = static function (string $path, string $base): bool {
            $path = strtolower(str_replace('\\', '/', $path));
            $base = strtolower(rtrim(str_replace('\\', '/', $base), '/'));
            return $path === $base || str_starts_with($path, $base . '/');
        };
        if ($dir === false || $project === false || !is_dir($dir) || !is_writable($dir)
            || $inside($dir, $project) || ($root !== false && $inside($dir, $root))) {
            throw new RuntimeException('Configure uma caixa de teste privada fora da raiz web.');
        }
        return $dir;
    }

    public static function path(): string
    {
        $dir = self::outbox();
        $key = getenv('SENSEGUARD_SECURITY_KEY');
        if (!is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('Instalação local de segurança indisponível.');
        }
        // O arquivo fica na pasta privada do instalador, não na caixa de mensagens.
        if (basename($dir) !== 'mensagens' || basename(dirname($dir)) !== 'senseguard-local-test') {
            throw new RuntimeException('Execute o PREPARAR_TESTE.bat antes de configurar notificações.');
        }
        return dirname($dir) . DIRECTORY_SEPARATOR . 'notificacoes-' . hash('sha256', $key) . '.json';
    }

    public static function validate(array $data): array
    {
        $sender = $data['sender'] ?? null;
        $key = $data['key'] ?? null;
        if (!is_string($sender) || strlen($sender) > 100 || !filter_var($sender, FILTER_VALIDATE_EMAIL)
            || !is_string($key) || !preg_match('/^[\x21-\x7e]{20,512}$/D', $key)) {
            throw new RuntimeException('Remetente ou chave API inválidos.');
        }
        return ['sender' => $sender, 'key' => $key];
    }

    public static function read(): ?array
    {
        $path = self::path();
        if (is_link($path)) throw new RuntimeException('Arquivo de notificações inválido.');
        if (!file_exists($path)) return null;
        $raw = @file_get_contents($path, false, null, 0, 4097);
        if (!is_string($raw) || strlen($raw) > 4096) throw new RuntimeException('Configuração de notificações indisponível.');
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Configuração de notificações inválida.');
        return self::validate($data);
    }

    public static function save(array $data): void
    {
        $data = self::validate($data);
        $path = self::path();
        if (is_link($path)) throw new RuntimeException('Arquivo de notificações inválido.');
        $tmp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $old = umask(0077);
        try {
            $handle = @fopen($tmp, 'xb');
            if ($handle === false) throw new RuntimeException('Não foi possível criar arquivo privado.');
            try {
                $json = json_encode($data, JSON_THROW_ON_ERROR);
                if (fwrite($handle, $json) !== strlen($json)) throw new RuntimeException('Falha ao gravar configuração.');
                fflush($handle);
            } finally {
                fclose($handle);
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) throw new RuntimeException('Não foi possível substituir a configuração privada.');
        } finally {
            if (is_file($tmp)) @unlink($tmp);
            umask($old);
        }
    }

    public static function disable(): void
    {
        $path = self::path();
        if (is_link($path) || (file_exists($path) && !@unlink($path))) {
            throw new RuntimeException('Não foi possível remover a configuração local.');
        }
    }
}
