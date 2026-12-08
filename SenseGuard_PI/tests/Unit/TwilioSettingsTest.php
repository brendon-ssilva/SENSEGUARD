<?php
declare(strict_types=1);
namespace SenseGuard\Tests\Unit;
use SenseGuard\Tests\TestCase;
use SenseGuard\Service\TwilioSettings;
use RuntimeException;
final class TwilioSettingsTest extends TestCase
{
    public function testValidation(): void
    {
        $data=['account'=>'AC'.str_repeat('a',32),'service'=>'VA'.str_repeat('b',32),'key'=>'SK'.str_repeat('c',32),'secret'=>str_repeat('d',32)];
        $this->assertSame($data,TwilioSettings::validate($data));
        foreach (['account','service','key','secret'] as $field) {
            $bad=$data; $bad[$field]='invalid';
            try { TwilioSettings::validate($bad); }
            catch (RuntimeException) { continue; }
            $this->assertTrue(false,'Deve rejeitar campo inválido');
        }
    }
}
