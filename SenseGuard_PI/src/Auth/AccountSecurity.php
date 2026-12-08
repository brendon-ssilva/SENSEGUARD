<?php

declare(strict_types=1);

namespace SenseGuard\Auth;

use PDO;
use SenseGuard\Http\ApiException;
use SenseGuard\Service\SecurityDelivery;
use SenseGuard\Service\TwilioSettings;
use SenseGuard\Service\TwilioVerify;
use Throwable;

/** Desafios de uso único e limites persistentes; nunca armazena OTP em texto claro. */
final class AccountSecurity
{
    public const TTL = 600;

    public function __construct(private PDO $pdo, private bool $development)
    {
    }

    public static function email(mixed $value): string
    {
        if (!is_string($value) || strlen(trim($value)) > 100 || !filter_var(trim($value), FILTER_VALIDATE_EMAIL)) {
            throw new ApiException(422, 'Informe um e-mail válido (até 100 caracteres).', 'email');
        }
        return trim($value);
    }

    public static function phone(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 32 || !preg_match('/^\+[0-9 ()-]+$/D', trim($value))) {
            throw new ApiException(422, 'Informe o celular com código internacional, por exemplo +5511999999999.', 'phone');
        }
        $normalized = preg_replace('/[ ()-]/', '', trim($value));
        if (!is_string($normalized) || !preg_match('/^\+[1-9][0-9]{7,14}$/D', $normalized)) {
            throw new ApiException(422, 'Número de telefone inválido.', 'phone');
        }
        return $normalized;
    }

    public static function password(mixed $value): string
    {
        if (!is_string($value) || strlen($value) < 12 || strlen($value) > 72 || str_contains($value, "\0")) {
            throw new ApiException(422, 'Use uma senha de 12 a 72 bytes, sem caractere nulo.', 'password');
        }
        return $value;
    }

    private function digest(string $value): string
    {
        $key = getenv('SENSEGUARD_SECURITY_KEY');
        if (!is_string($key) || strlen($key) < 32) {
            throw new ApiException(503, 'Serviço de segurança indisponível.');
        }
        return hash_hmac('sha256', $value, $key);
    }

    public function rate(string $kind, string $value, int $limit): void
    {
        $key = $this->digest('rate:' . $kind . ':' . $value);
        $bucket = intdiv(time(), 900);
        $stmt = $this->pdo->prepare('INSERT INTO seguranca_limite (chave, janela, contador) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE contador = contador + 1');
        $stmt->execute([$key, $bucket]);
        $stmt = $this->pdo->prepare('SELECT contador FROM seguranca_limite WHERE chave = ? AND janela = ?');
        $stmt->execute([$key, $bucket]);
        if ((int) $stmt->fetchColumn() > $limit) {
            throw new ApiException(429, 'Muitas solicitações. Tente novamente mais tarde.', null, ['Retry-After' => '900']);
        }
    }

    public function account(int $id, bool $lock = false): array
    {
        $stmt = $this->pdo->prepare('SELECT id_usuario, id_corporacao, nome, email, senha, role, status, email_verificado_em, mfa_telefone, versao_sessao FROM usuario WHERE id_usuario = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!is_array($row) || $row['status'] !== 'ativo' ||
            (!$this->development && str_ends_with(strtolower((string) $row['email']), '@senseguard.local'))) {
            throw new ApiException(422, 'Confirmação indisponível ou expirada.');
        }
        return $row;
    }

    public function byEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id_usuario FROM usuario WHERE email = ? AND status = ?');
        $stmt->execute([$email, 'ativo']);
        $id = $stmt->fetchColumn();
        return $id === false ? null : $this->account((int) $id);
    }

    public function issue(array $row, string $purpose, string $channel, string $target, string $ip): string
    {
        $uid = (int) $row['id_usuario'];
        $this->rate('send-ip', $ip, 30);
        $this->rate('send-user', (string) $uid, 8);
        $this->rate('send-target', strtolower($target), 8);
        $verify = $channel === 'sms' ? TwilioSettings::client($this->development) : null;
        if ($verify !== null) return $this->issueVerify($row, $purpose, $target, $verify);
        $now = time();
        $id = bin2hex(random_bytes(16));
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = $this->digest('otp:' . $id . ':' . $code);
        $this->pdo->beginTransaction();
        try {
            $current = $this->account($uid, true);
            if ((int) $current['versao_sessao'] !== (int) $row['versao_sessao']) {
                throw new ApiException(422, 'Confirmação expirada. Reinicie o processo.');
            }
            $stmt = $this->pdo->prepare('SELECT id, destino, criado_em, versao_sessao, tentativas, verify_service FROM seguranca_desafio WHERE id_usuario = ? AND finalidade = ? AND usado_em IS NULL AND expira_em > ? ORDER BY criado_em DESC LIMIT 1 FOR UPDATE');
            $stmt->execute([$uid, $purpose, $now]);
            $previous = $stmt->fetch();
            if (is_array($previous) && $previous['verify_service'] === null && (int) $previous['criado_em'] > $now - 60) {
                if ($previous['destino'] !== $target || (int) $previous['versao_sessao'] !== (int) $row['versao_sessao'] || (int) $previous['tentativas'] >= 5) {
                    throw new ApiException(429, 'Aguarde um minuto antes de solicitar outro código.');
                }
                $this->pdo->commit();
                return (string) $previous['id'];
            }
            $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET usado_em = ? WHERE id_usuario = ? AND finalidade = ? AND usado_em IS NULL');
            $stmt->execute([$now, $uid, $purpose]);
            $stmt = $this->pdo->prepare('INSERT INTO seguranca_desafio (id, id_usuario, finalidade, destino, versao_sessao, codigo_hash, criado_em, expira_em) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$id, $uid, $purpose, $target, (int) $row['versao_sessao'], $hash, $now, $now + self::TTL]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        try {
            (new SecurityDelivery($this->development))->send($channel, $target, 'SenseGuard: código de segurança ' . $code . '. Válido por 10 minutos. Não compartilhe este código.');
        } catch (Throwable $e) {
            $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET usado_em = ? WHERE id = ?');
            $stmt->execute([time(), $id]);
            throw $e;
        }
        if (random_int(1, 20) === 1) {
            $stmt = $this->pdo->prepare('DELETE FROM seguranca_desafio WHERE expira_em < ?');
            $stmt->execute([$now - 86400]);
            $stmt = $this->pdo->prepare('DELETE FROM seguranca_limite WHERE janela < ?');
            $stmt->execute([intdiv($now, 900) - 96]);
        }
        return $id;
    }

    /**
     * Verify pode reutilizar código/SID para o mesmo telefone durante a validade.
     * Serializa emissão por serviço/destino e não permite compartilhar um SID
     * entre usuários/finalidades, inclusive se uma emissão anterior foi incerta.
     */
    private function issueVerify(array $row, string $purpose, string $target, TwilioVerify $verify): string
    {
        $uid = (int) $row['id_usuario'];
        $now = time();
        $service = $verify->service();
        $lock = hash('sha256', 'sg-verify:' . $service . ':' . $target);
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(?, 3)');
        $stmt->execute([$lock]);
        if ((int) $stmt->fetchColumn() !== 1) throw new ApiException(503, 'Serviço de confirmação SMS ocupado.');
        try {
            $id = bin2hex(random_bytes(16));
            $this->pdo->beginTransaction();
            try {
                $current = $this->account($uid, true);
                if ((int) $current['versao_sessao'] !== (int) $row['versao_sessao']) {
                    throw new ApiException(422, 'Confirmação expirada. Reinicie o processo.');
                }
                // Inclui reservas sem SID, até expirar, para não transferir uma
                // verificação cujo envio teve resultado de rede incerto.
                $stmt = $this->pdo->prepare('SELECT id, id_usuario, finalidade, versao_sessao, criado_em, expira_em, tentativas, usado_em, verify_sid FROM seguranca_desafio WHERE verify_service = ? AND destino = ? AND expira_em > ? AND (usado_em IS NULL OR verify_sid IS NULL) ORDER BY criado_em DESC LIMIT 1 FOR UPDATE');
                $stmt->execute([$service,$target,$now]);
                $previous = $stmt->fetch();
                if (is_array($previous)) {
                    if ((int)$previous['id_usuario'] !== $uid || $previous['finalidade'] !== $purpose ||
                        (int)$previous['versao_sessao'] !== (int)$row['versao_sessao'] ||
                        (int)$previous['tentativas'] >= 5 || $previous['usado_em'] !== null || $previous['verify_sid'] === null) {
                        throw new ApiException(503, 'Há uma confirmação SMS pendente ou expirada em processamento. Aguarde a validade terminar.');
                    }
                    $id = (string)$previous['id'];
                    if ((int)$previous['criado_em'] > $now - 60) {
                        $this->pdo->commit();
                        return $id;
                    }
                    // Reenvio conserva SID, tentativas e validade original.
                    // Mantém o bloqueio da linha enquanto a API responde.
                    try {
                        $sid = $verify->start($target);
                        if (!hash_equals((string)$previous['verify_sid'], $sid)) {
                            throw new \RuntimeException('SID alterado no reenvio.');
                        }
                    } catch (Throwable $e) {
                        error_log('SenseGuard: falha no reenvio Verify.');
                        throw new ApiException(503, 'Não foi possível reenviar o SMS.');
                    }
                    $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET criado_em = ? WHERE id = ?');
                    $stmt->execute([$now,$id]);
                    $this->pdo->commit();
                    return $id;
                }
                $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET usado_em = ? WHERE id_usuario = ? AND finalidade = ? AND usado_em IS NULL');
                $stmt->execute([$now,$uid,$purpose]);
                // Reserva persistida antes de contatar o provedor.
                $stmt = $this->pdo->prepare('INSERT INTO seguranca_desafio (id,id_usuario,finalidade,destino,versao_sessao,codigo_hash,criado_em,expira_em,verify_service) VALUES (?,?,?,?,?,?,?,?,?)');
                $stmt->execute([$id,$uid,$purpose,$target,(int)$row['versao_sessao'],$this->digest('verify-reservation:' . $id),$now,$now+self::TTL,$service]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
            try {
                $sid = $verify->start($target);
                // Índice UNIQUE rejeita SID já vinculado, mesmo se o desafio foi consumido.
                $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET verify_sid = ? WHERE id = ? AND usado_em IS NULL AND expira_em > ?');
                $stmt->execute([$sid,$id,time()]);
                if ($stmt->rowCount() !== 1) throw new \RuntimeException('Reserva indisponível.');
            } catch (Throwable $e) {
                $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET usado_em = ? WHERE id = ?');
                $stmt->execute([time(),$id]);
                error_log('SenseGuard: falha de emissão Verify.');
                throw new ApiException(503, 'Não foi possível enviar a confirmação SMS.');
            }
            return $id;
        } finally {
            $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lock]);
        }
    }

    public function consume(array $row, string $id, string $purpose, mixed $code, string $ip, bool $allowBackup = false): void
    {
        $uid = (int) $row['id_usuario'];
        $this->rate('verify-user', (string) $uid, 15);
        $this->rate('verify-ip', $ip, 50);
        $invalid = new ApiException(422, 'Código inválido, expirado ou já utilizado.');
        if (!is_string($code)) throw $invalid;
        $code = trim($code);
        if ($allowBackup && preg_match('/^[a-fA-F0-9]{32}$/D', $code)) {
            $this->pdo->beginTransaction();
            try {
                $current = $this->account($uid, true);
                if (empty($current['mfa_telefone']) || (int) $current['versao_sessao'] !== (int) $row['versao_sessao']) throw $invalid;
                $stmt = $this->pdo->prepare('DELETE FROM seguranca_recuperacao WHERE id_usuario = ? AND codigo_hash = ?');
                $stmt->execute([$uid, $this->digest('backup:' . $uid . ':' . strtolower($code))]);
                if ($stmt->rowCount() !== 1) throw $invalid;
                $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET usado_em = ? WHERE id = ? AND id_usuario = ? AND finalidade = ? AND usado_em IS NULL');
                $stmt->execute([time(),$id,$uid,$purpose]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
            return;
        }
        if (!preg_match('/^[0-9]{6}$/D', $code)) throw $invalid;
        $now = time();
        $ok = false;
        $unavailable = false;
        $this->pdo->beginTransaction();
        try {
            $current = $this->account($uid, true);
            $stmt = $this->pdo->prepare('SELECT codigo_hash, expira_em, usado_em, tentativas, versao_sessao, destino, verify_service, verify_sid FROM seguranca_desafio WHERE id = ? AND id_usuario = ? AND finalidade = ? FOR UPDATE');
            $stmt->execute([$id, $uid, $purpose]);
            $challenge = $stmt->fetch();
            if (is_array($challenge) && $challenge['usado_em'] === null && (int) $challenge['expira_em'] > $now &&
                (int) $challenge['tentativas'] < 5 && (int) $challenge['versao_sessao'] === (int) $row['versao_sessao'] &&
                (int) $current['versao_sessao'] === (int) $row['versao_sessao']) {
                if ($challenge['verify_service'] !== null) {
                    try {
                        $verify = TwilioSettings::client($this->development);
                        if ($verify === null || !hash_equals((string)$challenge['verify_service'],$verify->service()) ||
                            !is_string($challenge['verify_sid'])) {
                            throw new \RuntimeException('Desafio Verify indisponível.');
                        }
                        $ok = $verify->check((string)$challenge['destino'],$challenge['verify_sid'],$code);
                    } catch (Throwable $e) {
                        error_log('SenseGuard: falha de validação Verify.');
                        $unavailable = true;
                    }
                } else {
                    // Não aceite OTP local de SMS anterior depois de ativar Verify.
                    if (str_starts_with((string)$challenge['destino'], '+') && TwilioSettings::client($this->development) !== null) {
                        throw $invalid;
                    }
                    $ok = hash_equals((string) $challenge['codigo_hash'], $this->digest('otp:' . $id . ':' . $code));
                }
                $stmt = $this->pdo->prepare('UPDATE seguranca_desafio SET tentativas = tentativas + 1, usado_em = ? WHERE id = ?');
                $stmt->execute([$ok ? $now : null, $id]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        if ($unavailable) throw new ApiException(503, 'Serviço de confirmação SMS indisponível.');
        if (!$ok) throw $invalid;
    }

    /** Gera dentro da transação que ativa ou atualiza o segundo fator. */
    public function replaceBackupCodes(int $uid, bool $enabled): array
    {
        $stmt = $this->pdo->prepare('DELETE FROM seguranca_recuperacao WHERE id_usuario = ?');
        $stmt->execute([$uid]);
        if (!$enabled) return [];
        $codes = [];
        $stmt = $this->pdo->prepare('INSERT INTO seguranca_recuperacao (id_usuario, codigo_hash) VALUES (?, ?)');
        for ($i = 0; $i < 10; $i++) {
            $code = bin2hex(random_bytes(16));
            $stmt->execute([$uid, $this->digest('backup:' . $uid . ':' . $code)]);
            $codes[] = $code;
        }
        return $codes;
    }

    public function notifyPassword(array $row): void
    {
        if ($row['email_verificado_em'] === null) return;
        try {
            (new SecurityDelivery($this->development))->send('email', (string) $row['email'],
                'A senha da sua conta SenseGuard foi alterada. Se não reconhece esta operação, contate o responsável pela organização.');
        } catch (Throwable) {
            error_log('SenseGuard: falha no envio de aviso de alteração de senha.');
        }
    }
}
