<?php

declare(strict_types=1);

namespace SenseGuard\Auth;

use PDO;
use SenseGuard\Http\ApiException;

/** Login, logout e validação contínua da sessão. */
final class Authenticator
{
    /**
     * Hash bcrypt fictício: garante que o tempo de resposta seja parecido quando
     * o e-mail não existe, evitando enumeração de usuários por tempo.
     */
    private const DUMMY_HASH = '$2y$12$FW0S.cQJWIYa.fixYV54T.KsNw2zLeDPX7at7IhNyZjfdl6hZMaOu';

    public function __construct(
        private PDO $pdo,
        private SessionStore $session,
        private Csrf $csrf,
        private LoginThrottle $throttle,
        private int $sessionTtl,
        private bool $isProduction,
    ) {
    }

    /** Usuário da sessão atual, revalidado no banco a cada requisição (ou null). */
    public function currentUser(bool $touch = true): ?CurrentUser
    {
        $sessionId = $this->session->get('user_id');
        if (!is_string($sessionId) || !ctype_digit($sessionId) || (int) $sessionId < 1) {
            return null;
        }

        $lastActivity = (int) ($this->session->get('last_activity') ?? $this->session->get('authenticated_at') ?? time());
        if (time() - $lastActivity > $this->sessionTtl) {
            $this->session->destroy();

            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT id_usuario, nome, email, role, status, id_corporacao, versao_sessao FROM usuario WHERE id_usuario = ? LIMIT 1'
        );
        $stmt->execute([(int) $sessionId]);
        $row = $stmt->fetch();

        if (!is_array($row) || ($row['status'] ?? '') !== 'ativo' || (int) ($row['versao_sessao'] ?? 0) !== (int) $this->session->get('security_version', 0) || ($this->isProduction && str_ends_with(strtolower((string) $row['email']), '@senseguard.local'))) {
            $this->session->destroy();

            return null;
        }

        $user = CurrentUser::fromRow($row);
        if ($user === null) {
            $this->session->destroy();

            return null;
        }

        $this->session->set('user_role', $user->role->value);
        $this->session->set('corporation_id', (string) $user->corporationId);
        if ($touch) $this->session->set('last_activity', time());

        return $user;
    }

    public function login(string $email, string $password, string $ip): ?CurrentUser
    {
        $this->session->remove('pending_login');
        $this->throttle->assertAllowed($email, $ip);

        $stmt = $this->pdo->prepare(
            'SELECT id_usuario, nome, email, senha, role, status, id_corporacao, mfa_telefone, versao_sessao FROM usuario WHERE email = ? LIMIT 1'
        );
        $stmt->execute([$email]);
        $row = $stmt->fetch();

        $hash = is_array($row) && is_string($row['senha'] ?? null) ? $row['senha'] : self::DUMMY_HASH;
        $passwordOk = password_verify($password, $hash);
        $active = is_array($row) && ($row['status'] ?? '') === 'ativo';

        if (!is_array($row) || !$active || !$passwordOk) {
            $this->throttle->recordFailure($email, $ip);
            throw new ApiException(401, 'E-mail ou senha incorretos.');
        }

        $user = CurrentUser::fromRow($row);
        if ($user === null) {
            error_log('SenseGuard login: usuário com perfil inválido. ID=' . (string) $row['id_usuario']);
            throw new ApiException(403, 'A conta não possui um perfil autorizado.');
        }

        if ($this->isProduction && str_ends_with(strtolower($user->email), '@senseguard.local')) {
            throw new ApiException(403, 'Contas de demonstração (@senseguard.local) estão desativadas em produção. Crie um administrador com bin/criar-admin.php.');
        }

        if (password_needs_rehash((string) $row['senha'], PASSWORD_DEFAULT)) {
            $update = $this->pdo->prepare('UPDATE usuario SET senha = ? WHERE id_usuario = ? AND senha = ? AND versao_sessao = ?');
            $update->execute([password_hash($password, PASSWORD_DEFAULT), $user->id, $row['senha'], (int) $row['versao_sessao']]);
        }

        if (!empty($row['mfa_telefone'])) {
            // A sessão ainda não é autenticada: somente estado temporário após a senha.
            $this->session->remove('user_id');
            $this->session->regenerate();
            $service = new AccountSecurity($this->pdo, !$this->isProduction);
            try {
                $challenge = $service->issue($row, 'login', 'sms', (string) $row['mfa_telefone'], $ip);
            } catch (ApiException $e) {
                if ($e->status() !== 503) throw $e;
                // Falha de entrega não autoriza login; somente um backup válido pode concluir.
                $challenge = '';
            }
            $this->session->set('pending_login', [
                'id' => $user->id, 'version' => (int) $row['versao_sessao'],
                'challenge' => $challenge, 'expires' => time() + AccountSecurity::TTL,
            ]);
            return null;
        }

        return $this->establish($row);
    }

    private function establish(array $row): CurrentUser
    {
        $user = CurrentUser::fromRow($row);
        if ($user === null) throw new ApiException(403, 'Conta indisponível.');
        $this->session->remove('pending_login');
        $this->session->remove('security_reset');
        $this->session->remove('security_settings');
        $this->session->regenerate();
        $this->session->set('security_version', (int) $row['versao_sessao']);
        $now = time();
        $this->session->set('user_id', (string) $user->id);
        $this->session->set('user_name', $user->name);
        $this->session->set('user_email', $user->email);
        $this->session->set('user_role', $user->role->value);
        $this->session->set('corporation_id', (string) $user->corporationId);
        $this->session->set('authenticated_at', $now);
        $this->session->set('last_activity', $now);
        $this->csrf->rotate();
        $this->throttle->clear($user->email);
        return $user;
    }

    public function confirmMfa(mixed $code, string $ip, bool $resend = false): ?CurrentUser
    {
        $pending = $this->session->get('pending_login');
        if (!is_array($pending) || (int) $pending['expires'] <= time()) {
            throw new ApiException(422, 'Confirmação expirada. Entre novamente.');
        }
        $service = new AccountSecurity($this->pdo, !$this->isProduction);
        $row = $service->account((int) $pending['id']);
        if (empty($row['mfa_telefone']) || (int) $row['versao_sessao'] !== (int) $pending['version']) {
            throw new ApiException(422, 'Confirmação expirada. Entre novamente.');
        }
        if ($resend) {
            $pending['challenge'] = $service->issue($row, 'login', 'sms', (string) $row['mfa_telefone'], $ip);
            $this->session->set('pending_login', $pending);
            return null;
        }
        $service->consume($row, (string) $pending['challenge'], 'login', $code, $ip, true);
        return $this->establish($row);
    }

    public function logout(): void
    {
        $this->session->destroy();
    }
}
