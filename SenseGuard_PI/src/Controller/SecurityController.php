<?php

declare(strict_types=1);

namespace SenseGuard\Controller;

use SenseGuard\Auth\AccountSecurity;
use SenseGuard\Core\App;
use SenseGuard\Http\ApiException;
use SenseGuard\Http\Request;
use SenseGuard\Http\Response;
use SenseGuard\Service\AuditLog;
use Throwable;

/** Fluxos vinculados à sessão, à versão das credenciais e à finalidade do desafio. */
final class SecurityController
{
    private AccountSecurity $security;

    public function __construct(private App $app)
    {
        $this->security = new AccountSecurity($app->pdo(), $app->isDevelopment());
    }

    public function handle(Request $request): Response
    {
        $action = $request->query('action') ?? '';
        if ($action === 'status' && $request->method() === 'GET') {
            return Response::json($this->status($this->authenticated()));
        }
        if ($request->method() !== 'POST') throw new ApiException(405, 'Método não permitido.');
        $this->app->csrf()->assertValid($request);
        if ($action === 'login-confirm' || $action === 'login-resend') {
            return (new AuthController($this->app))->secondFactor($request, $action === 'login-resend');
        }
        $input = $request->json(4096, true);
        return Response::json(match ($action) {
            'reset-start' => $this->resetStart($input, $request),
            'reset-confirm' => $this->resetConfirm($input, $request),
            'reset-resend' => $this->resend('reset', $request),
            'reset-finish' => $this->resetFinish($input, $request),
            'settings-start' => $this->settingsStart($input, $request),
            'settings-confirm' => $this->settingsConfirm($input, $request),
            'settings-resend' => $this->resend('settings', $request),
            default => throw new ApiException(404, 'Operação indisponível.'),
        });
    }

    private function authenticated(): array
    {
        $user = $this->app->authenticator()->currentUser();
        if ($user === null) throw new ApiException(401, 'Sua sessão expirou.');
        return $this->security->account($user->id);
    }

    private function status(array $row): array
    {
        $phone = (string) ($row['mfa_telefone'] ?? '');
        return ['email' => (string) $row['email'], 'emailVerified' => $row['email_verificado_em'] !== null,
            'mfaEnabled' => $phone !== '', 'phoneMasked' => $phone === '' ? null : '••••' . substr($phone, -4)];
    }

    private function flow(array $row, string $operation): array
    {
        return ['id' => (int) $row['id_usuario'], 'version' => (int) $row['versao_sessao'],
            'operation' => $operation, 'expires' => time() + 900];
    }

    private function pending(string $kind): array
    {
        $flow = $this->app->session()->get('security_' . $kind);
        if (!is_array($flow) || (int) $flow['expires'] <= time()) {
            throw new ApiException(422, 'Confirmação inválida ou expirada. Reinicie o processo.');
        }
        return $flow;
    }

    private function flowAccount(array $flow, bool $authenticated = false): array
    {
        $row = $authenticated ? $this->authenticated() : $this->security->account((int) $flow['id']);
        if ((int) $row['id_usuario'] !== (int) $flow['id'] || (int) $row['versao_sessao'] !== (int) $flow['version']) {
            throw new ApiException(422, 'Confirmação inválida ou expirada.');
        }
        return $row;
    }

    private function challenge(string $kind, array $row, array $flow, string $stage, string $channel, string $target, Request $request): array
    {
        $flow['stage'] = $stage;
        $flow['channel'] = $channel;
        $flow['target'] = $target;
        $flow['purpose'] = $kind . '-' . $flow['operation'] . '-' . $stage;
        try {
            $flow['challenge'] = $this->security->issue($row, $flow['purpose'], $channel, $target, $request->ip());
        } catch (ApiException $e) {
            if ($e->status() !== 503 || !($stage === 'old' || ($kind === 'reset' && $stage === 'sms'))) throw $e;
            $flow['challenge'] = '';
        }
        $this->app->session()->set('security_' . $kind, $flow);
        return ['stage' => $stage, 'channel' => $channel];
    }

    private function resend(string $kind, Request $request): array
    {
        if ($kind === 'reset') {
            $this->security->rate('reset-resend-ip', $request->ip(), 10);
            $pending = $this->app->session()->get('security_reset');
            if (!is_array($pending) || ($pending['stage'] ?? '') === 'email') {
                try {
                    $flow = $this->pending('reset');
                    $row = $this->flowAccount($flow);
                    $this->challenge('reset', $row, $flow, 'email', 'email', (string) $row['email'], $request);
                } catch (Throwable) {
                    // Não revela existência, bloqueio ou falha de entrega.
                }
                return ['stage' => 'email', 'channel' => 'email'];
            }
        }
        $flow = $this->pending($kind);
        $row = $this->flowAccount($flow, $kind === 'settings');
        if (!isset($flow['challenge']) || $flow['stage'] === 'ready') throw new ApiException(422, 'Não há código pendente.');
        return $this->challenge($kind, $row, $flow, $flow['stage'], $flow['channel'], $flow['target'], $request);
    }

    private function resetStart(array $input, Request $request): array
    {
        $this->app->session()->remove('security_reset');
        $email = AccountSecurity::email($input['email'] ?? null);
        $this->security->rate('reset-ip', $request->ip(), 15);
        $reply = ['stage' => 'email', 'channel' => 'email', 'message' => 'Se a conta puder ser recuperada, você receberá um código no e-mail cadastrado.'];
        try {
            $this->security->rate('reset-email', strtolower($email), 5);
            $row = $this->security->byEmail($email);
            if ($row !== null && $row['email_verificado_em'] !== null) {
                $this->challenge('reset', $row, $this->flow($row, 'password'), 'email', 'email', (string) $row['email'], $request);
            }
        } catch (Throwable) {
            // Resposta externa uniforme, inclusive se a conta não existir ou a entrega falhar.
        }
        return $reply;
    }

    private function resetConfirm(array $input, Request $request): array
    {
        $this->security->rate('reset-confirm-ip', $request->ip(), 30);
        try {
            $flow = $this->pending('reset');
            $row = $this->flowAccount($flow);
            if (!in_array($flow['stage'], ['email', 'sms'], true)) throw new ApiException(422, 'Confirmação inválida.');
            $this->security->consume($row, $flow['challenge'], $flow['purpose'], $input['code'] ?? null, $request->ip(), $flow['stage'] === 'sms');
        } catch (Throwable) {
            throw new ApiException(422, 'Código inválido, expirado ou já utilizado.');
        }
        if ($flow['stage'] === 'email' && !empty($row['mfa_telefone'])) {
            return $this->challenge('reset', $row, $flow, 'sms', 'sms', (string) $row['mfa_telefone'], $request);
        }
        $flow['stage'] = 'ready';
        unset($flow['challenge'], $flow['target']);
        $this->app->session()->set('security_reset', $flow);
        return ['stage' => 'ready'];
    }

    private function resetFinish(array $input, Request $request): array
    {
        $flow = $this->pending('reset');
        if ($flow['stage'] !== 'ready') throw new ApiException(422, 'Confirme sua identidade primeiro.');
        $row = $this->flowAccount($flow);
        $password = AccountSecurity::password($input['newPassword'] ?? null);
        $this->apply($row, 'password', $password, $request);
        $this->app->session()->remove('security_reset');
        $this->security->notifyPassword($row);
        $this->app->authenticator()->logout();
        return ['success' => true, 'message' => 'Senha alterada. Entre com a nova senha.'];
    }

    private function settingsStart(array $input, Request $request): array
    {
        $row = $this->authenticated();
        $this->app->session()->remove('security_settings');
        $operation = $input['operation'] ?? '';
        if (!is_string($operation) || !in_array($operation, ['verify-email','change-email','enable','phone','disable','backup','password'], true)) {
            throw new ApiException(422, 'Operação inválida.');
        }
        $this->security->rate('reauth-user', (string) $row['id_usuario'], 10);
        $this->security->rate('reauth-ip', $request->ip(), 30);
        $password = $input['password'] ?? null;
        if (!is_string($password) || strlen($password) > 72 || !password_verify($password, (string) $row['senha'])) {
            throw new ApiException(422, 'Senha atual incorreta.');
        }
        $enabled = !empty($row['mfa_telefone']);
        if (($operation === 'enable' && ($enabled || $row['email_verificado_em'] === null)) ||
            (in_array($operation, ['phone','disable','backup'], true) && !$enabled)) {
            throw new ApiException(422, 'Confira o estado do 2FA. Para ativá-lo, confirme primeiro seu e-mail.');
        }
        $flow = $this->flow($row, $operation);
        if ($operation === 'change-email') {
            $flow['newTarget'] = AccountSecurity::email($input['newEmail'] ?? null);
            if (strcasecmp($flow['newTarget'], (string) $row['email']) === 0) throw new ApiException(422, 'Informe outro endereço.');
            $stmt = $this->app->pdo()->prepare('SELECT 1 FROM usuario WHERE email = ? AND id_usuario <> ?');
            $stmt->execute([$flow['newTarget'], $row['id_usuario']]);
            if ($stmt->fetchColumn()) throw new ApiException(409, 'Não foi possível utilizar este endereço.');
        } elseif (in_array($operation, ['enable','phone'], true)) {
            $flow['newTarget'] = AccountSecurity::phone($input['phone'] ?? null);
            if ($operation === 'phone' && $flow['newTarget'] === $row['mfa_telefone']) throw new ApiException(422, 'Informe outro número.');
        }
        if ($enabled && $operation !== 'verify-email') {
            return $this->challenge('settings', $row, $flow, 'old', 'sms', (string) $row['mfa_telefone'], $request);
        }
        return $this->nextSetting($row, $flow, $request);
    }

    private function nextSetting(array $row, array $flow, Request $request): array
    {
        return match ($flow['operation']) {
            'verify-email' => $this->challenge('settings', $row, $flow, 'target', 'email', (string) $row['email'], $request),
            'change-email' => $this->challenge('settings', $row, $flow, 'target', 'email', $flow['newTarget'], $request),
            'enable', 'phone' => $this->challenge('settings', $row, $flow, 'target', 'sms', $flow['newTarget'], $request),
            'password' => $this->readySetting($flow),
            default => throw new ApiException(422, 'Confirmação inválida.'),
        };
    }

    private function readySetting(array $flow): array
    {
        $flow['stage'] = 'ready';
        unset($flow['challenge'], $flow['target']);
        $this->app->session()->set('security_settings', $flow);
        return ['stage' => 'ready'];
    }

    private function settingsConfirm(array $input, Request $request): array
    {
        $flow = $this->pending('settings');
        $row = $this->flowAccount($flow, true);
        $op = $flow['operation'];
        if ($flow['stage'] === 'old') {
            $this->security->consume($row, $flow['challenge'], $flow['purpose'], $input['code'] ?? null, $request->ip(), true);
            if (!in_array($op, ['disable','backup'], true)) return $this->nextSetting($row, $flow, $request);
        } elseif ($flow['stage'] === 'target') {
            $this->security->consume($row, $flow['challenge'], $flow['purpose'], $input['code'] ?? null, $request->ip());
        } elseif ($flow['stage'] !== 'ready' || $op !== 'password') {
            throw new ApiException(422, 'Confirmação inválida.');
        }
        $value = $op === 'password' ? AccountSecurity::password($input['newPassword'] ?? null) : ($flow['newTarget'] ?? null);
        $codes = $this->apply($row, $op, $value, $request);
        $this->app->session()->remove('security_settings');
        if ($op === 'password') {
            $this->security->notifyPassword($row);
            $this->app->authenticator()->logout();
            return ['success' => true, 'logout' => true];
        }
        $this->app->session()->set('security_version', (int) $row['versao_sessao'] + 1);
        $this->app->session()->regenerate();
        return ['success' => true, 'status' => $this->status($this->security->account((int) $row['id_usuario'])), 'recoveryCodes' => $codes];
    }

    private function apply(array $row, string $op, ?string $value, Request $request): array
    {
        $pdo = $this->app->pdo();
        $pdo->beginTransaction();
        try {
            $uid = (int) $row['id_usuario'];
            $current = $this->security->account($uid, true);
            if ((int) $current['versao_sessao'] !== (int) $row['versao_sessao']) throw new ApiException(422, 'Confirmação expirada.');
            $now = date('Y-m-d H:i:s');
            [$set, $params] = match ($op) {
                'verify-email' => ['email_verificado_em = ?', [$now]],
                'change-email' => ['email = ?, email_verificado_em = ?', [$value, $now]],
                'enable','phone' => ['mfa_telefone = ?, mfa_verificado_em = ?', [$value, $now]],
                'disable' => ['mfa_telefone = NULL, mfa_verificado_em = NULL', []],
                'backup' => ['versao_sessao = versao_sessao', []],
                'password' => ['senha = ?', [password_hash((string) $value, PASSWORD_DEFAULT)]],
                default => throw new ApiException(422, 'Operação inválida.'),
            };
            // Backup apenas incrementa a versão; evita atribuir a mesma coluna duas vezes.
            if ($op === 'backup') $set = 'id_usuario = id_usuario';
            $stmt = $pdo->prepare('UPDATE usuario SET ' . $set . ', versao_sessao = versao_sessao + 1 WHERE id_usuario = ? AND versao_sessao = ?');
            $stmt->execute([...$params, $uid, (int) $row['versao_sessao']]);
            if ($stmt->rowCount() !== 1) throw new ApiException(422, 'Confirmação expirada.');
            $codes = in_array($op, ['enable','phone','backup','disable'], true)
                ? $this->security->replaceBackupCodes($uid, $op !== 'disable') : [];
            $stmt = $pdo->prepare('UPDATE seguranca_desafio SET usado_em = ? WHERE id_usuario = ? AND usado_em IS NULL');
            $stmt->execute([time(), $uid]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        (new AuditLog($pdo, (int) $row['id_corporacao'], (int) $row['id_usuario'], (string) $row['nome'], $request->ip()))
            ->record('security', (int) $row['id_usuario'], 'atualizar', ['evento' => $op]);
        return $codes;
    }
}
