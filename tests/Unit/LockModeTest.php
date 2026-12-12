<?php
declare(strict_types=1);

namespace Tests\Unit;

use Maxiofs\LockMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LockModeTest extends TestCase
{
    public static function valid(): array { return [
        'empty' => ['', 'none', 0], 'zero' => ['0', 'none', 0], 'null' => [null, 'none', 0], 'int 0' => [0, 'none', 0],
        'nombre seul' => ['30', 'GOVERNANCE', 30], 'gov' => ['GOVERNANCE:90', 'GOVERNANCE', 90],
        'gov casse+espaces' => [' governance : 7 ', 'GOVERNANCE', 7], 'compliance' => ['COMPLIANCE:30', 'COMPLIANCE', 30],
        'app' => ['APP', 'APP', 0], 'app minuscule' => ['app', 'APP', 0], 'max' => ['36500', 'GOVERNANCE', 36500],
    ]; }

    public static function invalid(): array { return [['-1'], ['36501'], ['GOVERNANCE:0'], ['COMPLIANCE'], ['APP:5'], ['FOO:3'], ['1.5'], ['abc'], ['GOVERNANCE:'], ['COMPLIANCE:x']]; }

    #[DataProvider('valid')]
    public function testValid(string|int|null $raw, string $mode, int $days): void
    {
        $l = LockMode::parse($raw);
        self::assertSame($mode, $l->mode);
        self::assertSame($days, $l->days);
        self::assertSame($mode !== 'none', $l->enabled());
    }

    #[DataProvider('invalid')]
    public function testInvalid(string $raw): void
    {
        try {
            LockMode::parse($raw);
            self::fail('exception expected');
        } catch (\InvalidArgumentException $e) {
            // The message is fixed (it quotes the valid forms, never the entered value); this text is removed before searching for the input.
            $msg = str_replace(['Object Lock value must be 0, N, GOVERNANCE:N, COMPLIANCE:N or APP (N from 1 to 36500)', 'Object Lock duration must be from 1 to 36500 days'], '', $e->getMessage());
            self::assertStringNotContainsString($raw, $msg);
        }
    }

    public function testPayloads(): void
    {
        self::assertSame([], LockMode::parse('0')->bucketPayload());
        self::assertSame(['versioning' => ['Status' => 'Enabled'], 'objectLock' => ['enabled' => true, 'mode' => 'GOVERNANCE', 'days' => 3]],
            LockMode::parse('3')->bucketPayload());
        self::assertSame(['versioning' => ['Status' => 'Enabled'], 'objectLock' => ['enabled' => true, 'mode' => 'COMPLIANCE', 'days' => 30]],
            LockMode::parse('COMPLIANCE:30')->bucketPayload());
        self::assertSame(['versioning' => ['Status' => 'Enabled'], 'objectLock' => ['enabled' => true]], LockMode::parse('APP')->bucketPayload());
    }

    public function testLabels(): void
    {
        self::assertSame('GOVERNANCE 30 d', LockMode::parse('GOVERNANCE:30')->label());
        self::assertSame('APP', LockMode::parse('APP')->label());
        self::assertSame('disabled', LockMode::parse('')->label());
    }
}
