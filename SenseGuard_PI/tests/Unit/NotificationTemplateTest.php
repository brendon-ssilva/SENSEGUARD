<?php
declare(strict_types=1);
namespace SenseGuard\Tests\Unit;

use SenseGuard\Tests\TestCase;
use SenseGuard\Service\SecurityMail;
use SenseGuard\Service\LocalNotifications;
use RuntimeException;

final class NotificationTemplateTest extends TestCase
{
    public function testCodeTemplate(): void
    {
        $html = SecurityMail::render('SenseGuard: código de segurança 012345. Válido por 10 minutos. Não compartilhe este código.');
        $this->assertTrue(str_contains($html, '012345'));
        $this->assertTrue(str_contains($html, '10 minutos'));
        $this->assertTrue(str_contains($html, 'Não compartilhe'));
    }
    public function testEscape(): void
    {
        $html = SecurityMail::render('<script>alert(1)</script>');
        $this->assertTrue(!str_contains($html, '<script>'));
        $this->assertTrue(str_contains($html, '&lt;script&gt;'));
    }
    public function testLocalCredentials(): void
    {
        $data = ['sender'=>'sender@example.test','key'=>str_repeat('x',32)];
        $this->assertSame($data, LocalNotifications::validate($data));
        try {
            LocalNotifications::validate(['sender'=>'sender@example.test','key'=>str_repeat('x',32)."\n"]);
        } catch (RuntimeException $e) { return; }
        $this->assertTrue(false, 'Chave com quebra de linha deve ser rejeitada.');
    }
}
