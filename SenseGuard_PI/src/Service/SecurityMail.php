<?php
declare(strict_types=1);

namespace SenseGuard\Service;

/** HTML autocontido; texto simples permanece disponível para acessibilidade. */
final class SecurityMail
{
    public static function render(string $message): string
    {
        $escape = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = '<p style="margin:0 0 18px;color:#334155;line-height:1.6">' . $escape($message) . '</p>';
        $title = 'Segurança da conta';
        if (preg_match('/^SenseGuard: código de segurança ([0-9]{6})\. Válido por 10 minutos\. Não compartilhe este código\.$/uD', $message, $match)) {
            $title = 'Código de segurança';
            $body = '<p style="color:#334155;line-height:1.6">Use o código abaixo para concluir a solicitação no SenseGuard.</p>'
                . '<p style="background:#e8f1ff;border:1px solid #b8d2ff;border-radius:8px;padding:18px;text-align:center;font-size:30px;font-weight:bold;letter-spacing:6px;color:#153e80">'
                . $escape($match[1]) . '</p><p style="color:#334155">Válido por 10 minutos. Não compartilhe este código. Se não fez a solicitação, ignore esta mensagem.</p>';
        }
        return '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;background:#eef2f7;font-family:Arial,sans-serif;color:#172033">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden">'
            . '<tr><td style="background:#101b2e;padding:24px;color:#fff"><span style="font-size:24px;font-weight:bold;color:#fff">SenseGuard</span><br>'
            . '<span style="font-size:12px;color:#cbd5e1">GESTÃO DE MANUTENÇÃO INDUSTRIAL</span></td></tr>'
            . '<tr><td style="padding:28px"><h1 style="font-size:22px;margin:0 0 20px;color:#172033">' . $escape($title) . '</h1>' . $body
            . '</td></tr><tr><td style="border-top:1px solid #e2e8f0;padding:18px 28px;color:#64748b;font-size:12px">Mensagem automática de segurança do SenseGuard. Não responda a este e-mail.</td></tr>'
            . '</table></td></tr></table></body></html>';
    }
}
