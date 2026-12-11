<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\Profile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileTest extends TestCase
{
    /** @return iterable<string,array{?string}> */
    public static function consoleInputs(): iterable
    {
        foreach ([null, '', 'console', 'CONSOLE', '  Console '] as $v) {
            yield var_export($v, true) => [$v];
        }
    }

    #[DataProvider('consoleInputs')]
    public function testConsole(?string $raw): void
    {
        $p = Profile::parse($raw);
        self::assertSame(Profile::CONSOLE, $p->value);
        self::assertFalse($p->isCredentials());
    }

    /** @return iterable<string,array{string}> */
    public static function keyInputs(): iterable
    {
        foreach (['credentials', ' Credentials ', 'CREDENTIALS'] as $v) {
            yield $v => [$v];
        }
    }

    #[DataProvider('keyInputs')]
    public function testKey(string $raw): void
    {
        $p = Profile::parse($raw);
        self::assertSame(Profile::CREDENTIALS, $p->value);
        self::assertTrue($p->isCredentials());
    }

    public function testFrenchValueCleIsNoLongerAccepted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Profile::parse('cle');
    }

    public function testUnknownRefusedWithoutEchoingInput(): void
    {
        try {
            Profile::parse('veeam-secret-xyz');
            self::fail('profile accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString('veeam-secret-xyz', $e->getMessage());
            self::assertStringContainsString('console', $e->getMessage());
        }
    }
}
