<?php
declare(strict_types=1);
namespace SenseGuard\Service;

use RuntimeException;

/** Cliente Verify v2. Não persiste credenciais nem emite códigos locais. */
final class TwilioVerify
{
    public function __construct(
        private string $account,
        private string $service,
        private string $apiKey,
        #[\SensitiveParameter] private string $secret
    ) {
        foreach ([[$account, 'AC'], [$service, 'VA'], [$apiKey, 'SK']] as [$sid, $prefix]) {
            if (!self::validSid($sid, $prefix)) throw new RuntimeException('SID inválido.');
        }
        if (!preg_match('/^[A-Za-z0-9]{20,128}$/D', $secret)) {
            throw new RuntimeException('API Key Secret inválida.');
        }
    }

    public function service(): string { return $this->service; }

    public static function validSid(string $sid, string $prefix): bool
    {
        return in_array($prefix, ['AC', 'VA', 'SK', 'VE'], true)
            && preg_match('/^' . $prefix . '[0-9a-fA-F]{32}$/D', $sid) === 1;
    }

    public static function validPhone(string $phone): bool
    {
        return preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone) === 1;
    }

    public static function validCode(#[\SensitiveParameter] string $code): bool
    {
        return preg_match('/^[0-9]{6}$/D', $code) === 1;
    }

    public function start(string $phone): string
    {
        if (!self::validPhone($phone)) throw new RuntimeException('Telefone inválido.');
        $data = $this->post('Verifications', ['To' => $phone, 'Channel' => 'sms']);
        $this->validateResponse($data, $phone);
        if (($data['status'] ?? null) !== 'pending') {
            throw new RuntimeException('Twilio não retornou uma verificação pendente.');
        }
        return $data['sid'];
    }

    public function check(string $phone, string $verification, #[\SensitiveParameter] string $code): bool
    {
        if (!self::validPhone($phone) || !self::validSid($verification, 'VE') || !self::validCode($code)) {
            throw new RuntimeException('Dados de verificação inválidos.');
        }
        // Verifica o SID exato, nunca apenas o número compartilhado entre desafios.
        $data = $this->post('VerificationCheck', ['VerificationSid' => $verification, 'Code' => $code], true);
        if ($data === []) return false;
        $this->validateResponse($data, $phone);
        if (!hash_equals($verification, $data['sid'])) {
            throw new RuntimeException('Resposta não corresponde à verificação solicitada.');
        }
        return ($data['status'] ?? null) === 'approved' && ($data['valid'] ?? false) === true;
    }

    private function validateResponse(array $data, string $phone): void
    {
        if (($data['account_sid'] ?? null) !== $this->account ||
            ($data['service_sid'] ?? null) !== $this->service ||
            ($data['to'] ?? null) !== $phone ||
            ($data['channel'] ?? null) !== 'sms' ||
            !is_string($data['sid'] ?? null) || !self::validSid($data['sid'], 'VE')) {
            throw new RuntimeException('Resposta inesperada do Verify; nenhuma aprovação será aceita.');
        }
    }

    private function post(string $resource, #[\SensitiveParameter] array $fields, bool $check = false): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('cURL indisponível no PHP.');
        $curl = curl_init('https://verify.twilio.com/v2/Services/' . $this->service . '/' . $resource);
        if ($curl === false) throw new RuntimeException('Não foi possível iniciar cURL.');
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields),
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
                CURLOPT_USERPWD => $this->apiKey . ':' . $this->secret,
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $raw = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $errno = curl_errno($curl);
        } finally {
            curl_close($curl);
        }
        if (!is_string($raw)) throw new RuntimeException('Falha de conexão TLS/rede (cURL ' . $errno . ').');
        $data = json_decode($raw, true);
        if ($check && $status === 404) return [];
        if ($status < 200 || $status >= 300) {
            // Não imprime resposta bruta: pode conter telefone, código ou outros dados.
            $error = is_array($data) && is_int($data['code'] ?? null) ? ' / código Twilio ' . $data['code'] : '';
            throw new RuntimeException('Twilio recusou a operação: HTTP ' . $status . $error . '.');
        }
        if (!is_array($data)) throw new RuntimeException('Resposta inválida do Twilio.');
        return $data;
    }
}
