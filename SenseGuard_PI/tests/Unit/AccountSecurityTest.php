<?php
declare(strict_types=1);
namespace SenseGuard\Tests\Unit;
use SenseGuard\Auth\AccountSecurity;
use SenseGuard\Tests\TestCase;
final class AccountSecurityTest extends TestCase
{
    public function testEmail(): void
    {
        $this->assertSame('ana@example.com', AccountSecurity::email(' ana@example.com '));
        $this->assertApiError(fn () => AccountSecurity::email('invalid'), 422, 'email');
    }
    public function testPhone(): void
    {
        $this->assertSame('+5511999999999', AccountSecurity::phone('+55 (11) 99999-9999'));
        $this->assertApiError(fn () => AccountSecurity::phone('11999999999'), 422, 'phone');
    }
    public function testPassword(): void
    {
        $this->assertSame('senha-longa-123', AccountSecurity::password('senha-longa-123'));
        $this->assertApiError(fn () => AccountSecurity::password('curta'), 422, 'password');
        $this->assertApiError(fn () => AccountSecurity::password(str_repeat('x', 73)), 422, 'password');
    }
}
