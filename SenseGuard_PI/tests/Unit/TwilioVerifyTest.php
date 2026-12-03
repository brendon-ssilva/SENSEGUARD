<?php
declare(strict_types=1);
namespace SenseGuard\Tests\Unit;
use SenseGuard\Service\TwilioVerify;
use SenseGuard\Tests\TestCase;
final class TwilioVerifyTest extends TestCase
{
    public function testSidValidation(): void
    {
        $this->assertTrue(TwilioVerify::validSid('VA' . str_repeat('a', 32), 'VA'));
        $this->assertTrue(!TwilioVerify::validSid('AC' . str_repeat('a', 32), 'VA'));
        $this->assertTrue(!TwilioVerify::validSid('VA' . str_repeat('a', 32) . '/x', 'VA'));
    }
    public function testPhoneAndCode(): void
    {
        $this->assertTrue(TwilioVerify::validPhone('+5511999999999'));
        $this->assertTrue(!TwilioVerify::validPhone('11999999999'));
        $this->assertTrue(TwilioVerify::validCode('012345'));
        $this->assertTrue(!TwilioVerify::validCode('12345'));
    }
}
