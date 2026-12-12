<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\Redactor;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    public function testMasksSensitiveKeysRecursively(): void
    {
        $in = [
            'username' => 'svc', 'password' => 'p@ss', 'newPassword' => 'x',
            'access_token' => 'jwt', 'refresh_token' => 'r', 'secretKey' => 's',
            'data' => ['accessKey' => 'AKIA1', 'secretKey' => 'S2', 'note' => 'ok'],
            'headers' => ['Authorization' => 'Bearer jwt'],
        ];
        $out = Redactor::redact($in);
        self::assertSame('svc', $out['username']);
        self::assertSame('***', $out['password']);
        self::assertSame('***', $out['newPassword']);
        self::assertSame('***', $out['access_token']);
        self::assertSame('***', $out['refresh_token']);
        self::assertSame('***', $out['secretKey']);
        self::assertSame('AKIA1', $out['data']['accessKey']);
        self::assertSame('***', $out['data']['secretKey']);
        self::assertSame('ok', $out['data']['note']);
        self::assertSame('***', $out['headers']['Authorization']);
    }

    public function testMasksBearerAndJsonSecretsInsideStrings(): void
    {
        $s = 'POST /x Authorization: Bearer abc.def {"password":"p1","secretKey":"k"}';
        $out = Redactor::redact($s);
        self::assertStringNotContainsString('abc.def', $out);
        self::assertStringNotContainsString('p1', $out);
        self::assertStringNotContainsString('"k"', $out);
    }
}
