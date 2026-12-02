<?php

declare(strict_types=1);

namespace SenseGuard\Service;

use SenseGuard\Http\ApiException;

/** Adaptadores HTTP transacionais. O transporte de teste nunca é habilitado em produção. */
final class SecurityDelivery
{
    public function __construct(private bool $development)
    {
    }

    public function send(string $channel, string $target, string $message): void
    {
        if (getenv('SENSEGUARD_SECURITY_TRANSPORT') === 'file') {
            if (!$this->development) {
                throw new ApiException(503, 'Serviço de confirmação indisponível.');
            }
            $dir = realpath((string) getenv('SENSEGUARD_DEV_OUTBOX'));
            $project = realpath(dirname(__DIR__, 2));
            $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
            $inside = static fn (string $path, string $root): bool => $path === $root ||
                str_starts_with(strtolower(str_replace('\\', '/', $path)), strtolower(rtrim(str_replace('\\', '/', $root), '/') . '/'));
            if ($dir === false || $project === false || !is_dir($dir) || !is_writable($dir)
                || $inside($dir, $project) || ($documentRoot !== false && $inside($dir, $documentRoot))) {
                throw new ApiException(503, 'Configure uma caixa de teste privada fora da raiz web.');
            }
            $file = $dir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.txt';
            $old = umask(0077);
            try {
                $handle = @fopen($file, 'xb');
                if ($handle === false) {
                    throw new ApiException(503, 'Serviço de confirmação indisponível.');
                }
                try {
                    if (fwrite($handle, $channel . "\n" . $target . "\n" . $message . "\n") === false) {
                        throw new ApiException(503, 'Serviço de confirmação indisponível.');
                    }
                } finally {
                    fclose($handle);
                }
            } finally {
                umask($old);
            }
            return;
        }

        if (!function_exists('curl_init')) {
            throw new ApiException(503, 'Serviço de confirmação indisponível.');
        }
        if ($channel === 'email') {
            $key = self::env('SENSEGUARD_BREVO_API_KEY');
            $sender = self::env('SENSEGUARD_MAIL_FROM');
            $url = 'https://api.brevo.com/v3/smtp/email';
            $body = json_encode(['sender' => ['email' => $sender, 'name' => 'SenseGuard'],
                'to' => [['email' => $target]], 'subject' => 'SenseGuard — Segurança da conta',
                'textContent' => $message], JSON_THROW_ON_ERROR);
            $headers = ['api-key: ' . $key, 'Content-Type: application/json', 'Accept: application/json'];
            $auth = null;
        } else {
            $account = self::env('SENSEGUARD_TWILIO_ACCOUNT_SID');
            $apiKey = self::env('SENSEGUARD_TWILIO_API_KEY');
            $secret = self::env('SENSEGUARD_TWILIO_API_SECRET');
            if (!preg_match('/^AC[0-9a-fA-F]{32}$/D', $account)) {
                throw new ApiException(503, 'Serviço de confirmação indisponível.');
            }
            $url = 'https://api.twilio.com/2010-04-01/Accounts/' . $account . '/Messages.json';
            $body = http_build_query(['From' => self::env('SENSEGUARD_SMS_FROM'), 'To' => $target, 'Body' => $message]);
            $headers = ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'];
            $auth = $apiKey . ':' . $secret;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new ApiException(503, 'Serviço de confirmação indisponível.');
        }
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
            ]);
            if ($auth !== null) {
                curl_setopt($curl, CURLOPT_USERPWD, $auth);
                curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            }
            $result = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($result === false || $status < 200 || $status >= 300) {
                throw new ApiException(503, 'Não foi possível enviar a confirmação. Tente novamente.');
            }
        } finally {
            curl_close($curl);
        }
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            throw new ApiException(503, 'Serviço de confirmação indisponível.');
        }
        return $value;
    }
}
